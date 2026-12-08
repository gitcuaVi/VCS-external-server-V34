<?php

namespace App\Jobs;

use App\Exceptions\FreshdeskApiRateLimitExceededException;
use App\Exceptions\FreshdeskOutboundConflictException;
use App\Exceptions\FreshdeskPermanentApiException;
use App\Exceptions\UncertainFreshdeskOutcomeException;
use App\Models\FreshdeskOutboundOperation;
use App\Models\Ticket;
use App\Models\TicketLogicOutbox;
use App\Models\TicketSyncSuspension;
use App\Services\FreshdeskApiService;
use App\Services\Queue\FreshdeskOutboundService;
use App\Services\Queue\TicketSyncSuspensionService;
use App\Services\RocketChatService;
use App\Services\Sla\AppTimerSyncService;
use App\Services\Sla\TimerService;
use App\Support\AdminLabels;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ExecuteFreshdeskOutboundOperationJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 105;

    public int $tries = 1;

    /** First wait after a transient failure; doubles each attempt up to the configured maximum. */
    private const RETRY_BASE_DELAY_SECONDS = 15;

    /** Safety stop when created_at is unexpectedly missing. */
    private const FALLBACK_MAX_ATTEMPTS = 60;

    /** Internal tag that lets an unconfirmed follow-up POST be found again. */
    private const MARKER_PREFIX = 'v34op-';

    public function __construct(
        public readonly string $operationId,
        public readonly string $leaseToken,
        public readonly int $generation,
        public readonly int $syncEpoch,
        public readonly int $operationVersion
    ) {}

    public function handle(AppTimerSyncService $syncService, FreshdeskApiService $freshdesk): void
    {
        $claimed = FreshdeskOutboundOperation::query()
            ->whereKey($this->operationId)
            ->where('state', 'dispatched')
            ->where('lease_token', $this->leaseToken)
            ->where('generation', $this->generation)
            ->where('sync_epoch', $this->syncEpoch)
            ->where('operation_version', $this->operationVersion)
            ->update([
                'state' => 'processing',
                'visibility_at' => now()->addSeconds(120),
            ]);
        if ($claimed !== 1) {
            return;
        }

        $operation = FreshdeskOutboundOperation::query()->findOrFail($this->operationId);
        $lock = Cache::lock("ticket_processing:{$operation->ticket_id}", 120);
        if (! $lock->get()) {
            $this->deferClaim('Ticket processing lock is busy.', 15);

            return;
        }

        try {
            $replayActive = TicketLogicOutbox::query()
                ->where('ticket_id', $operation->ticket_id)
                ->whereIn('state', [
                    'replay_requested', 'replay_start_dispatched',
                    'replay_initializing', 'replaying', 'replay_continue_dispatched',
                ])
                ->exists();
            if ($replayActive) {
                $this->deferClaim('Outbound operation blocked by replay.', 30);

                return;
            }

            // Freshdesk refuses this ticket for good (or an admin stopped it): no API call at all.
            if (TicketSyncSuspension::query()->whereKey($operation->ticket_id)->exists()) {
                $this->updateClaimed([
                    'state' => 'superseded',
                    'completed_at' => now(),
                    'lease_token' => null,
                    'visibility_at' => null,
                    'last_error' => 'Ticket đang ngừng đồng bộ.',
                ]);

                return;
            }

            $ticket = Ticket::query()->where('ticket_id', $operation->ticket_id)->first();
            if (! $ticket) {
                throw new FreshdeskPermanentApiException(
                    "Ticket {$operation->ticket_id} is not tracked by this server."
                );
            }
            $remoteId = match ($operation->operation_type) {
                'sync_sla' => $this->syncSla($syncService, $ticket),
                FreshdeskOutboundService::SYNC_PRIORITY_DUE => $this->syncPriorityDue($freshdesk, $ticket),
                'reopen_ticket' => $this->reopenTicket($freshdesk, $operation),
                'create_followup_ticket' => $this->createFollowupTicket($freshdesk, $operation),
                'change_due_date' => $this->changeDueDate($freshdesk, $operation),
                'change_group' => $this->changeGroup($freshdesk, $operation),
                FreshdeskOutboundService::ADD_TAG => $this->addTag($freshdesk, $operation),
                default => throw new FreshdeskPermanentApiException(
                    "Unsupported outbound operation: {$operation->operation_type}"
                ),
            };

            $this->updateClaimed([
                'state' => 'completed',
                'completed_at' => now(),
                'lease_token' => null,
                'visibility_at' => null,
                'last_error' => $operation->payload['link_note_error'] ?? null,
                'remote_id' => $remoteId,
            ]);
            Log::info('Freshdesk outbound operation completed', array_merge(
                $this->outboundContext($operation),
                ['remote_id' => $remoteId]
            ));
        } catch (FreshdeskApiRateLimitExceededException $exception) {
            FreshdeskOutboundOperation::query()
                ->whereKey($this->operationId)
                ->where('state', 'processing')
                ->where('lease_token', $this->leaseToken)
                ->where('generation', $this->generation)
                ->where('sync_epoch', $this->syncEpoch)
                ->where('operation_version', $this->operationVersion)
                ->update([
                    'state' => 'ready',
                    'lease_token' => null,
                    'visibility_at' => null,
                    'available_at' => now()->addSeconds(max(1, $exception->retryAfterSeconds)),
                    'last_error' => $exception->getMessage(),
                ]);
            Log::info('Freshdesk outbound operation deferred by global API rate limit', [
                ...$this->outboundContext($operation),
                'action' => $exception->action,
                'limit' => $exception->limit,
                'window_seconds' => $exception->windowSeconds,
                'retry_after_seconds' => $exception->retryAfterSeconds,
            ]);
        } catch (FreshdeskOutboundConflictException $exception) {
            FreshdeskOutboundOperation::query()
                ->whereKey($this->operationId)
                ->where('state', 'processing')
                ->where('lease_token', $this->leaseToken)
                ->where('generation', $this->generation)
                ->where('sync_epoch', $this->syncEpoch)
                ->where('operation_version', $this->operationVersion)
                ->update([
                    'state' => 'failed',
                    'completed_at' => now(),
                    'lease_token' => null,
                    'visibility_at' => null,
                    'last_error' => $exception->getMessage(),
                ]);
            Log::warning('Freshdesk outbound operation stopped by a state conflict', [
                ...$this->outboundContext($operation),
                'reason' => $exception->getMessage(),
            ]);
        } catch (UncertainFreshdeskOutcomeException $exception) {
            FreshdeskOutboundOperation::query()
                ->whereKey($this->operationId)
                ->where('state', 'processing')
                ->where('lease_token', $this->leaseToken)
                ->where('generation', $this->generation)
                ->where('sync_epoch', $this->syncEpoch)
                ->where('operation_version', $this->operationVersion)
                ->update([
                    'state' => 'ready',
                    'reconcile_only' => true,
                    'lease_token' => null,
                    'visibility_at' => null,
                    'available_at' => now()->addMinutes(2),
                    'last_error' => $exception->getMessage(),
                ]);
            Log::warning('Freshdesk outbound operation outcome uncertain, reconcile scheduled', [
                ...$this->outboundContext($operation),
                'reason' => $exception->getMessage(),
            ]);
        } catch (FreshdeskPermanentApiException $exception) {
            $this->markFailed($exception->getMessage());
            $this->alertFailedPriorityDue($operation, $exception);
            $this->suspendTicketIfRefused($operation, $exception);
            Log::warning('Freshdesk outbound operation failed permanently', [
                ...$this->outboundContext($operation),
                'status' => $exception->status,
                'reason' => $exception->getMessage(),
            ]);
        } catch (\Throwable $exception) {
            $this->handleTransientFailure($operation, $exception);
        } finally {
            $lock->release();
        }
    }

    private function syncSla(AppTimerSyncService $syncService, Ticket $ticket): string
    {
        $syncService->syncTicket($ticket);

        return (string) $ticket->ticket_id;
    }

    /**
     * Release 2 (BR-PRI-03): push the server-computed Due Date to Freshdesk.
     * Always sends the latest DB value, so a superseded or late run is harmless.
     */
    private function syncPriorityDue(FreshdeskApiService $freshdesk, Ticket $ticket): string
    {
        $ttr = $ticket->getOrCreateTtrMetric();
        if ($ttr->processing_mode !== 'priority-driven' || ! $ttr->latest_due_date_ttr) {
            return 'skipped:not_priority_driven';
        }

        // Freshdesk rejects due_by while its SLA timer is off (Waiting, Pending,
        // Resolved, Closed). The push is enqueued again when the ticket runs.
        if (! app(TimerService::class)->isRunStatus($ticket->status)) {
            return 'skipped:sla_timer_off';
        }

        $dueBy = Carbon::parse($ttr->latest_due_date_ttr)->utc();
        $payload = ['due_by' => $dueBy->toIso8601ZuluString()];

        $rt = $ticket->getOrCreateFirstResponseMetric();
        $rtRunning = ! $rt->hasFirstResponse()
            && ! in_array($rt->status, ['ended_replied', 'ended_closed_no_reply'], true);
        if ($rtRunning && $rt->latest_due_date_rt) {
            $frDueBy = Carbon::parse($rt->latest_due_date_rt)->utc();
            // Freshdesk requires fr_due_by to be on or before due_by.
            if ($frDueBy->lessThanOrEqualTo($dueBy)) {
                $payload['fr_due_by'] = $frDueBy->toIso8601ZuluString();
            }
        }

        if (! $freshdesk->updateTicket($ticket->ticket_id, $payload)) {
            $this->throwForFailedCall($freshdesk, 'Freshdesk priority Due Date PUT failed.');
        }

        return 'due_by:'.$payload['due_by'];
    }

    /**
     * Add one tag, keeping the tags already on the ticket. Safe to repeat:
     * a tag that is already there is not sent again.
     */
    private function addTag(
        FreshdeskApiService $freshdesk,
        FreshdeskOutboundOperation $operation
    ): string {
        $tag = trim((string) ($operation->payload['tag'] ?? ''));
        if ($tag === '') {
            throw new FreshdeskPermanentApiException('Add-tag outbound operation is missing the tag.');
        }

        $remote = $freshdesk->getTicket($operation->ticket_id);
        if (! is_array($remote)) {
            throw new \RuntimeException('Unable to read Freshdesk ticket before adding a tag.');
        }

        $tags = is_array($remote['tags'] ?? null) ? $remote['tags'] : [];
        foreach ($tags as $existingTag) {
            if (strcasecmp(trim((string) $existingTag), $tag) === 0) {
                return "tag:{$tag}:present";
            }
        }

        if (! $freshdesk->updateTicket($operation->ticket_id, [
            'tags' => array_values([...$tags, $tag]),
        ])) {
            $this->throwForFailedCall($freshdesk, 'Freshdesk add-tag PUT failed.');
        }

        return "tag:{$tag}";
    }

    /**
     * No operation tag is written here: status, group and the "Reopened (n)"
     * tag go out in one PUT, so finding "Reopened (n)" on the ticket means
     * the reopen was already applied and a retry has nothing to do.
     */
    private function reopenTicket(
        FreshdeskApiService $freshdesk,
        FreshdeskOutboundOperation $operation
    ): string {
        $remote = $freshdesk->getTicket($operation->ticket_id);
        if (! is_array($remote)) {
            throw new \RuntimeException('Unable to reconcile Freshdesk ticket before reopen.');
        }

        $tags = is_array($remote['tags'] ?? null) ? $remote['tags'] : [];
        // BRD BR-REO-02: number from the server reopen count (CAL-REOPEN-COUNT).
        $payloadNumber = (int) ($operation->payload['reopen_number'] ?? 0);
        $reopenTag = "Reopened ({$payloadNumber})";

        $maxReopen = 0;
        $filtered = [];
        foreach ($this->withoutOperationMarkers($tags) as $tag) {
            if ($payloadNumber > 0 && strcasecmp(trim((string) $tag), $reopenTag) === 0) {
                return (string) $operation->ticket_id;
            }
            if (preg_match('/^Reopened(?:[\s_]*\(?(\d+)\)?)?$/i', trim((string) $tag), $matches)) {
                $maxReopen = max($maxReopen, isset($matches[1]) ? (int) $matches[1] : 1);
            } else {
                $filtered[] = $tag;
            }
        }
        $reopenNumber = $payloadNumber ?: $maxReopen + 1;
        $filtered[] = "Reopened ({$reopenNumber})";
        // BRD V.8 step 1: Processing (status id from freshdesk.status_map).
        $status = (int) ($operation->payload['status']
            ?? array_search('Processing', config('freshdesk.status_map', []), true)
            ?: 7);
        $payload = ['status' => $status, 'tags' => array_values(array_unique($filtered))];
        if (! empty($operation->payload['group_id'])) {
            $payload['group_id'] = $operation->payload['group_id'];
        }
        if (! $freshdesk->updateTicket($operation->ticket_id, $payload)) {
            $this->throwForFailedCall($freshdesk, 'Freshdesk reopen PUT failed.');
        }

        return (string) $operation->ticket_id;
    }

    /**
     * The new ticket is created with the operation tag so an unconfirmed POST
     * can be found again instead of being sent twice. Once the new ticket ID
     * is saved on the operation, retries use that ID, and the tag is removed
     * from the ticket as the last step.
     */
    private function createFollowupTicket(
        FreshdeskApiService $freshdesk,
        FreshdeskOutboundOperation $operation
    ): string {
        $marker = $this->marker();
        $savedId = (int) ($operation->remote_id ?? 0);
        $remoteId = $savedId;

        // When the ID is saved the ticket exists. The finishing steps are done
        // too, unless the run that saved the ID was interrupted before they
        // completed (finish_pending), e.g. by the API rate limit.
        if ($savedId === 0) {
            [$remoteId, $foundByMarker] = $this->findOrCreateFollowupTicket($freshdesk, $operation, $marker);

            // A ticket found by marker on a normal retry was finished by the run
            // that created it; only an unconfirmed POST still needs finishing.
            $needsFinish = ! $foundByMarker || $operation->reconcile_only;

            // Save the ID before the tag can be removed, so a retry never
            // depends on the tag to find this ticket. The pending flag is
            // saved with it, so an interrupted finish is picked up again.
            $saved = $needsFinish
                ? $this->savePayloadFlags($operation, ['finish_pending' => true], ['remote_id' => (string) $remoteId])
                : $this->updateClaimed(['remote_id' => (string) $remoteId]);
            if ($saved === 1) {
                $savedId = $remoteId;
            }

            if ($needsFinish) {
                $this->finishFollowupTicket($freshdesk, $operation, $remoteId);
            }
        } elseif ($operation->payload['finish_pending'] ?? false) {
            $this->finishFollowupTicket($freshdesk, $operation, $remoteId);
        }

        if (($operation->payload['set_due_driven'] ?? false)
            && ! empty($operation->payload['processing_mode_key'])
            && ! $freshdesk->updateTicket((int) $operation->payload['source_ticket_id'], [
                'custom_fields' => [$operation->payload['processing_mode_key'] => 'due-driven'],
            ])
        ) {
            throw new \RuntimeException(
                'Freshdesk source ticket update failed after follow-up creation.'
            );
        }

        if ($savedId > 0) {
            $this->removeOperationMarkers($freshdesk, $savedId);
        }

        return (string) $remoteId;
    }

    /**
     * @return array{0: int, 1: bool} the new ticket ID and whether it was
     *                                 found by the operation tag
     */
    private function findOrCreateFollowupTicket(
        FreshdeskApiService $freshdesk,
        FreshdeskOutboundOperation $operation,
        string $marker
    ): array {
        $existing = $freshdesk->findTicketByOperationMarker($marker);
        if (! empty($existing['id'])) {
            return [(int) $existing['id'], true];
        }

        if ($operation->reconcile_only) {
            throw new UncertainFreshdeskOutcomeException(
                'Freshdesk marker is not visible yet; POST will not be repeated blindly.'
            );
        }

        $payload = $operation->payload['create_payload'] ?? [];
        $payload['tags'] = array_values(array_unique(array_merge($payload['tags'] ?? [], [$marker])));
        $created = $freshdesk->createTicket($payload);
        if (! empty($created['id'])) {
            return [(int) $created['id'], false];
        }

        $context = $freshdesk->getLastErrorContext() ?? [];
        if (($context['outcome_unknown'] ?? false) === true) {
            throw new UncertainFreshdeskOutcomeException(
                'Freshdesk follow-up POST outcome requires reconciliation.'
            );
        }
        $this->throwForFailedCall($freshdesk, 'Freshdesk follow-up POST failed.');
    }

    /**
     * Remove the internal operation tag from a ticket. Safe to repeat: no PUT
     * is sent when the tag is already gone.
     */
    private function removeOperationMarkers(FreshdeskApiService $freshdesk, int $ticketId): void
    {
        $remote = $freshdesk->getTicket($ticketId);
        if (! is_array($remote)) {
            throw new \RuntimeException('Unable to read Freshdesk ticket before removing the operation tag.');
        }

        $tags = is_array($remote['tags'] ?? null) ? $remote['tags'] : [];
        $kept = $this->withoutOperationMarkers($tags);
        if (count($kept) === count($tags)) {
            return;
        }

        if (! $freshdesk->updateTicket($ticketId, ['tags' => $kept])) {
            $this->throwForFailedCall($freshdesk, 'Freshdesk operation tag removal PUT failed.');
        }
    }

    /** Drop every internal operation tag (v34op-...), keeping all other tags. */
    private function withoutOperationMarkers(array $tags): array
    {
        return array_values(array_filter(
            $tags,
            static fn (mixed $tag): bool => ! str_starts_with(strtolower(trim((string) $tag)), self::MARKER_PREFIX)
        ));
    }

    /**
     * BRD V.7 case 3, after the new ticket exists: private note linking the old
     * ticket, put the old ticket back to its End status if Freshdesk reopened
     * it, and record the link on the new ticket. A failed call is logged, not
     * retried. A rate limit stops the job instead; the retry runs the steps
     * again, skipping the note once it was added (a retry would add it twice).
     */
    private function finishFollowupTicket(
        FreshdeskApiService $freshdesk,
        FreshdeskOutboundOperation $operation,
        int $newTicketId
    ): void {
        $payload = $operation->payload ?? [];
        $sourceTicketId = (int) ($payload['source_ticket_id'] ?? $operation->ticket_id);

        if (! empty($payload['note_body']) && ! ($payload['link_note_added'] ?? false)) {
            $flags = ['link_note_added' => true];
            if (! $freshdesk->addTicketNote($newTicketId, (string) $payload['note_body'], true)) {
                Log::warning('Freshdesk follow-up ticket created but the link note could not be added', [
                    ...$this->outboundContext($operation),
                    'new_ticket_id' => $newTicketId,
                ]);
                // Shown on the Freshdesk sync page, where an operator can add the note again.
                $flags['link_note_error'] = "Ticket {$newTicketId} đã tạo nhưng chưa thêm được ghi chú liên kết.";
            }
            $this->savePayloadFlags($operation, $flags);
        }

        if (! empty($payload['restore_status'])
            && ! $freshdesk->updateTicket($sourceTicketId, ['status' => (int) $payload['restore_status']])) {
            Log::warning('Freshdesk follow-up ticket created but the old ticket could not be ended again', [
                ...$this->outboundContext($operation),
                'new_ticket_id' => $newTicketId,
                'restore_status' => $payload['restore_status'],
            ]);
        }

        Ticket::query()->where('ticket_id', $newTicketId)->whereNull('source_ticket_id')->update([
            'source_ticket_id' => $sourceTicketId,
            'creation_reason' => $payload['creation_reason'] ?? null,
        ]);

        $this->savePayloadFlags($operation, ['finish_pending' => false]);
    }

    private function changeDueDate(
        FreshdeskApiService $freshdesk,
        FreshdeskOutboundOperation $operation
    ): string {
        $remote = $freshdesk->getTicket($operation->ticket_id);
        if (! is_array($remote)) {
            throw new \RuntimeException('Unable to reconcile Freshdesk ticket before Due Date update.');
        }

        $tags = is_array($remote['tags'] ?? null) ? $remote['tags'] : [];
        $customFields = is_array($remote['custom_fields'] ?? null)
            ? $remote['custom_fields']
            : [];
        $countKey = $this->customFieldKey(
            $customFields,
            ['cf_number_of_due_date_changes'],
            'cf_number_of_due_date_changes'
        );
        $processingModeKey = $this->customFieldKey(
            $customFields,
            ['cf_processing_mode', 'cf_sla_mode'],
            'cf_processing_mode'
        );
        $phaseKey = $this->customFieldKey(
            $customFields,
            ['cf_processing_phase'],
            'cf_processing_phase'
        );
        $reasonKey = $this->customFieldKey(
            $customFields,
            ['cf_change_due_reason'],
            'cf_change_due_reason'
        );
        $nextCount = max(0, (int) ($customFields[$countKey] ?? 0)) + 1;
        $dueDate = (string) ($operation->payload['new_due_date'] ?? '');
        if ($dueDate === '') {
            throw new FreshdeskPermanentApiException('Due Date outbound operation is missing new_due_date.');
        }

        $alreadyApplied = $this->sameInstant($remote['due_by'] ?? null, $dueDate)
            && ($customFields[$processingModeKey] ?? null) === 'due-driven';
        if ($alreadyApplied) {
            return (string) $operation->ticket_id;
        }

        $updatedFields = [
            $countKey => $nextCount,
            $processingModeKey => 'due-driven',
        ];
        if (! empty($operation->payload['processing_phase'])) {
            $updatedFields[$phaseKey] = $operation->payload['processing_phase'];
        }
        if (! empty($operation->payload['reason'])) {
            $updatedFields[$reasonKey] = $operation->payload['reason'];
        }

        $tagPattern = '/^due_date_change(?:\s*\((\d+)\))?$/i';
        $filteredTags = array_values(array_filter(
            $tags,
            static fn (mixed $tag): bool => ! preg_match($tagPattern, trim((string) $tag))
        ));
        $dueDateTag = "due_date_change ({$nextCount})";
        $filteredTags[] = $dueDateTag;

        if (! $freshdesk->updateTicket($operation->ticket_id, [
            'due_by' => $dueDate,
            'custom_fields' => $updatedFields,
            'tags' => array_values(array_unique($filteredTags)),
        ])) {
            $this->throwForFailedCall($freshdesk, 'Freshdesk Due Date PUT failed.');
        }

        $displayDueDate = rescue(
            static fn () => Carbon::parse($dueDate)
                ->setTimezone('Asia/Ho_Chi_Minh')
                ->format('H:i d/m/Y'),
            $dueDate,
            false
        );

        $noteLines = [
            "Thay đổi Due Date lần {$nextCount}",
            "- Due Date mới: {$displayDueDate}",
            '- Processing Mode: due-driven',
            "- Tag: {$dueDateTag}",
        ];
        if (! empty($operation->payload['processing_phase'])) {
            $noteLines[] = '- Processing Phase: '.$operation->payload['processing_phase'];
        }
        if (! empty($operation->payload['reason'])) {
            $noteLines[] = '- Lý do: '.$operation->payload['reason'];
        }
        if (! empty($operation->payload['agent_name'])) {
            $noteLines[] = '- Người thực hiện: '.$operation->payload['agent_name'];
        }

        try {
            $noteAdded = $freshdesk->addTicketNote(
                $operation->ticket_id,
                implode("\n", $noteLines),
                true
            );
        } catch (FreshdeskApiRateLimitExceededException $exception) {
            $noteAdded = false;
            Log::info('Freshdesk Due Date audit note skipped because the API limit is full', [
                'operation_id' => $operation->operation_id,
                'ticket_id' => $operation->ticket_id,
                'retry_after_seconds' => $exception->retryAfterSeconds,
            ]);
        }

        if (! $noteAdded) {
            Log::warning('Freshdesk Due Date updated but audit note could not be added', [
                'operation_id' => $operation->operation_id,
                'ticket_id' => $operation->ticket_id,
            ]);
        }

        return (string) $operation->ticket_id;
    }

    private function sameInstant(mixed $first, mixed $second): bool
    {
        if (! is_string($first) || trim($first) === '' || ! is_string($second) || trim($second) === '') {
            return false;
        }

        try {
            return Carbon::parse($first)->utc()->equalTo(Carbon::parse($second)->utc());
        } catch (\Throwable) {
            return false;
        }
    }

    private function changeGroup(
        FreshdeskApiService $freshdesk,
        FreshdeskOutboundOperation $operation
    ): string {
        $remote = $freshdesk->getTicket($operation->ticket_id);
        if (! is_array($remote)) {
            throw new \RuntimeException('Unable to reconcile Freshdesk ticket before Group update.');
        }

        $oldGroupId = (string) ($operation->payload['old_group_id'] ?? '');
        $newGroupId = (string) ($operation->payload['new_group_id'] ?? '');
        if ($oldGroupId === '' || $newGroupId === '') {
            throw new FreshdeskPermanentApiException('Group outbound operation is missing Group IDs.');
        }

        $remoteGroupId = (string) ($remote['group_id'] ?? '');
        if ($remoteGroupId !== $newGroupId) {
            if ($remoteGroupId !== '' && $remoteGroupId !== $oldGroupId) {
                throw new FreshdeskOutboundConflictException(
                    "Freshdesk Group conflict: expected {$oldGroupId}, found {$remoteGroupId}."
                );
            }

            if (! $freshdesk->updateTicket($operation->ticket_id, [
                'group_id' => (int) $newGroupId,
            ])) {
                $this->throwForFailedCall($freshdesk, 'Freshdesk Group PUT failed.');
            }
        }

        $changedAt = Carbon::parse((string) ($operation->payload['changed_at'] ?? now()))
            ->setTimezone('Asia/Bangkok')
            ->format('H:i:s d-m-Y');
        $oldGroupName = $this->escapeNoteValue($operation->payload['old_group_name'] ?? $oldGroupId);
        $newGroupName = $this->escapeNoteValue($operation->payload['new_group_name'] ?? $newGroupId);
        $agentName = $this->escapeNoteValue($operation->payload['agent_name'] ?? 'System');
        $noteBody = implode('<br>', [
            '<strong>Nhóm đã được thay đổi</strong>',
            "<strong>Thời gian:</strong> {$changedAt}",
            "<strong>Từ:</strong> {$oldGroupName} <strong>Sang:</strong> {$newGroupName}",
            "<strong>Người thay đổi:</strong> {$agentName}",
        ]);

        if (! $freshdesk->addTicketNote($operation->ticket_id, $noteBody, true)) {
            // addTicketNote does not record an error context, so treat it as transient.
            throw new \RuntimeException('Freshdesk Group audit note POST failed.');
        }

        return (string) $operation->ticket_id;
    }

    private function escapeNoteValue(mixed $value): string
    {
        return htmlspecialchars(
            trim((string) $value),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }

    private function customFieldKey(array $customFields, array $prefixes, string $fallback): string
    {
        foreach (array_keys($customFields) as $key) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with((string) $key, $prefix)) {
                    return (string) $key;
                }
            }
        }

        return $fallback;
    }

    private function marker(): string
    {
        return self::MARKER_PREFIX.substr(str_replace('-', '', $this->operationId), 0, 20);
    }

    /** A 404 / 405 on the ticket itself means every later update would fail the same way. */
    private function suspendTicketIfRefused(
        FreshdeskOutboundOperation $operation,
        FreshdeskPermanentApiException $exception
    ): void {
        $suspensions = app(TicketSyncSuspensionService::class);
        if (! $suspensions->shouldSuspendAfter($operation->operation_type, $exception->status)) {
            return;
        }

        $suspensions->suspend(
            (int) $operation->ticket_id,
            'Freshdesk trả '.$exception->status.' khi thực hiện lệnh "'.AdminLabels::operation($operation->operation_type).'"',
            $exception->status,
            TicketSyncSuspensionService::SYSTEM
        );
    }

    /**
     * 30s, 60s, 120s... doubling from the first attempt, capped by the
     * configured maximum. The exponent is bounded only to avoid overflow.
     */
    private function transientRetryDelaySeconds(int $attemptCount): int
    {
        $maxDelay = max(1, (int) config('freshdesk.outbound_retry.max_delay_seconds', 300));

        return min($maxDelay, self::RETRY_BASE_DELAY_SECONDS * (2 ** min(10, max(0, $attemptCount))));
    }

    /**
     * Network errors, 5xx, timeouts: retry with backoff, but only inside the
     * retry window. Rate-limit and lock deferrals never reach this branch.
     */
    private function handleTransientFailure(
        FreshdeskOutboundOperation $operation,
        \Throwable $exception
    ): void {
        $current = FreshdeskOutboundOperation::query()
            ->whereKey($this->operationId)
            ->first(['operation_id', 'created_at', 'attempt_count']);
        $attemptCount = (int) ($current?->attempt_count ?? 0);
        $createdAt = $current?->created_at;

        $windowExpired = $createdAt
            ? $createdAt->lte(now()->subHours(max(1, (int) config('freshdesk.outbound_retry.window_hours', 4))))
            : $attemptCount >= self::FALLBACK_MAX_ATTEMPTS;

        if ($windowExpired) {
            $this->markFailed($exception->getMessage());
            $this->alertFailedPriorityDue($operation, $exception);
            Log::warning('Freshdesk outbound operation failed after retry window', [
                ...$this->outboundContext($operation),
                'attempt_count' => $attemptCount,
                'created_at' => $createdAt?->toIso8601String(),
                'reason' => $exception->getMessage(),
            ]);

            return;
        }

        $this->updateClaimed([
            'state' => 'ready',
            'lease_token' => null,
            'visibility_at' => null,
            'available_at' => now()->addSeconds($this->transientRetryDelaySeconds($attemptCount)),
            'last_error' => $exception->getMessage(),
        ]);
        Log::warning('Freshdesk outbound operation deferred', [
            ...$this->outboundContext($operation),
            'attempt_count' => $attemptCount,
            'reason' => $exception->getMessage(),
        ]);
    }

    /**
     * Fields shared by every outbound log line, so one ticket can be traced
     * end to end by searching its ID in the system log viewer.
     */
    private function outboundContext(FreshdeskOutboundOperation $operation): array
    {
        return [
            'operation_id' => $this->operationId,
            'ticket_id' => $operation->ticket_id,
            'operation_type' => $operation->operation_type,
        ];
    }

    /**
     * Turn a failed Freshdesk call into the right exception type, using the
     * retryable flag that FreshdeskApiService recorded for the last call.
     */
    private function throwForFailedCall(FreshdeskApiService $freshdesk, string $message): never
    {
        $context = $freshdesk->getLastErrorContext() ?? [];
        $status = isset($context['status']) ? (int) $context['status'] : null;
        $hint = $context['error_hint'] ?? null;
        $detail = ' (status='.($status ?? 'n/a').')'.($hint ? ": {$hint}" : '');

        if (($context['retryable'] ?? true) === false) {
            throw new FreshdeskPermanentApiException($message.$detail, $status);
        }

        throw new \RuntimeException($message.$detail);
    }

    /**
     * A priority Due Date push that fails for good leaves Freshdesk with a
     * different due_by than the server (which already dropped Freshdesk's own
     * recalculation), so it is reported instead of only logged.
     */
    private function alertFailedPriorityDue(FreshdeskOutboundOperation $operation, \Throwable $exception): void
    {
        if ($operation->operation_type !== FreshdeskOutboundService::SYNC_PRIORITY_DUE) {
            return;
        }

        try {
            app(RocketChatService::class)->sendSystemErrorAlert(
                $exception,
                (int) $operation->ticket_id,
                FreshdeskOutboundService::SYNC_PRIORITY_DUE
            );
        } catch (\Throwable $alertException) {
            Log::warning('Failed to alert on a failed priority Due Date push', [
                ...$this->outboundContext($operation),
                'error' => $alertException->getMessage(),
            ]);
        }
    }

    private function markFailed(string $reason): void
    {
        $this->updateClaimed([
            'state' => 'failed',
            'completed_at' => now(),
            'lease_token' => null,
            'visibility_at' => null,
            'last_error' => mb_substr($reason, 0, 1000),
        ]);
    }

    /**
     * Merge flags into the operation payload while this job holds its lease,
     * optionally in the same update as other columns. The model is updated
     * too, so later steps of this run see the flags.
     *
     * @param  array<string, mixed>  $flags
     * @param  array<string, mixed>  $columns
     */
    private function savePayloadFlags(FreshdeskOutboundOperation $operation, array $flags, array $columns = []): int
    {
        $payload = array_merge($operation->payload ?? [], $flags);
        $updated = $this->updateClaimed([...$columns, 'payload' => json_encode($payload)]);
        if ($updated === 1) {
            $operation->payload = $payload;
        }

        return $updated;
    }

    /** Update the operation only while this job still holds its lease. */
    private function updateClaimed(array $values): int
    {
        return FreshdeskOutboundOperation::query()
            ->whereKey($this->operationId)
            ->where('state', 'processing')
            ->where('lease_token', $this->leaseToken)
            ->where('generation', $this->generation)
            ->where('sync_epoch', $this->syncEpoch)
            ->where('operation_version', $this->operationVersion)
            ->update($values);
    }

    private function deferClaim(string $reason, int $seconds): void
    {
        FreshdeskOutboundOperation::query()
            ->whereKey($this->operationId)
            ->where('state', 'processing')
            ->where('lease_token', $this->leaseToken)
            ->where('generation', $this->generation)
            ->where('sync_epoch', $this->syncEpoch)
            ->where('operation_version', $this->operationVersion)
            ->update([
                'state' => 'ready',
                'lease_token' => null,
                'visibility_at' => null,
                'available_at' => now()->addSeconds($seconds),
                'last_error' => $reason,
            ]);
    }
}
