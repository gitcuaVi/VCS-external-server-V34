<?php

namespace App\Services\Sla;

use App\Models\FreshdeskGroup;
use App\Models\FreshdeskOutboundOperation;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketSlaStage;
use App\Models\TicketSlaStageMetric;
use App\Services\Queue\FreshdeskOutboundService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Release 2 – Reopen Lifecycle (BRD BR-REO-01/02, CAL-REOPEN-ELAPSED, V.7, V.8).
 *
 * A requester reply on a Resolved/Closed ticket is classified by the time
 * since the ticket ended:
 *  - within the threshold (7 days): reopen the same ticket (Processing, L1
 *    default group, tag "Reopened (n)", new SLA stage "reopen");
 *  - beyond the threshold: keep the old ticket ended and create a new ticket
 *    in L1 with a private note linking the old one.
 *
 * Works whether or not Freshdesk itself moves the ticket back to Open on the
 * reply. End time, End -> Run accounting and Due Date shifting stay in
 * StatusChangedHandler, which runs on the resulting status_changed webhook.
 */
class ReopenLifecycleService
{
    public const ACTION_NONE = 'none';

    public const ACTION_REOPEN = 'reopen';

    public const ACTION_FOLLOWUP = 'followup';

    public const OPERATION_REOPEN = 'reopen_ticket';

    public const OPERATION_FOLLOWUP = 'create_followup_ticket';

    /** BRD V.7 value; also the only one the tickets_creation_reason_check allows. */
    public const CREATION_REASON = 'requester_reply_after_7_days';

    /** A Freshdesk auto-reopen (End -> Open) this close to the reply belongs to it. */
    private const AUTO_REOPEN_TOLERANCE_SECONDS = 300;

    public function __construct(
        private readonly TimerService $timerService,
        private readonly SlaStageService $stageService,
        private readonly TimelineService $timelineService,
        private readonly FreshdeskOutboundService $outboundService
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('freshdesk.reopen_lifecycle_enabled');
    }

    public function handleRequesterReply(Ticket $ticket, TicketEvent $replyEvent): string
    {
        if (! self::enabled()) {
            return self::ACTION_NONE;
        }

        $decision = $this->decide($ticket, $replyEvent);
        if ($decision['action'] === self::ACTION_NONE) {
            return self::ACTION_NONE;
        }

        if ($this->alreadyHandled($ticket, $replyEvent, $decision)) {
            return self::ACTION_NONE;
        }

        if ($decision['action'] === self::ACTION_REOPEN) {
            $this->reopen($ticket, $replyEvent, $decision);
        } else {
            $this->createFollowup($ticket, $replyEvent, $decision);
        }

        return $decision['action'];
    }

    /**
     * BR-REO-01 / CAL-REOPEN-ELAPSED: elapsed = reply - resolved_at (Resolved)
     * or reply - closed_at (Closed), measured on the End cycle the reply hit.
     *
     * @return array{action: string, ended_status: ?string, ended_at: ?Carbon,
     *     elapsed_seconds: ?int, freshdesk_reopened: bool, reply_at: Carbon}
     */
    public function decide(Ticket $ticket, TicketEvent $replyEvent): array
    {
        $replyAt = $replyEvent->occurredAt()->utc();
        $none = [
            'action' => self::ACTION_NONE,
            'ended_status' => null,
            'ended_at' => null,
            'elapsed_seconds' => null,
            'freshdesk_reopened' => false,
            'reply_at' => $replyAt,
        ];

        $transitions = $this->statusTransitions($ticket, $replyAt->copy()->addSeconds(self::AUTO_REOPEN_TOLERANCE_SECONDS));
        $before = $transitions->filter(fn (array $t): bool => $t['at']->lessThanOrEqualTo($replyAt))->values();
        $after = $transitions->filter(fn (array $t): bool => $t['at']->greaterThan($replyAt))->values();

        $last = $before->last();
        $statusAtReply = $last['new']
            ?? ($after->first()['old'] ?? $this->timerService->canonicalizeStatus($ticket->status));

        $freshdeskReopened = false;
        $cycleTransitions = $before;
        $endedStatus = null;

        if ($last
            && $this->timerService->isRunStatus($last['new'])
            && $this->timerService->isEndStatus($last['old'])
            && $last['at']->greaterThanOrEqualTo($replyAt->copy()->subSeconds(self::AUTO_REOPEN_TOLERANCE_SECONDS))) {
            // Freshdesk reopened the ticket because of this reply, just before it.
            $endedStatus = $last['old'];
            $freshdeskReopened = true;
            $cycleTransitions = $before->slice(0, -1)->values();
        } elseif ($this->timerService->isEndStatus($statusAtReply)) {
            $endedStatus = $statusAtReply;
            $freshdeskReopened = $after->contains(fn (array $t): bool => $this->timerService->isEndStatus($t['old'])
                && $this->timerService->isRunStatus($t['new']));
        }

        if (! $endedStatus) {
            return $none;
        }

        $endedAt = $this->endedAt($ticket, $endedStatus, $cycleTransitions);
        if (! $endedAt) {
            Log::warning('ReopenLifecycleService: end time of the ticket is unknown, reply not classified', [
                'ticket_id' => $ticket->ticket_id,
                'event_id' => $replyEvent->id,
                'ended_status' => $endedStatus,
            ]);

            return $none;
        }

        $elapsed = max(0, $replyAt->timestamp - $endedAt->timestamp);
        $threshold = max(1, (int) config('freshdesk.reopen_threshold_minutes', 10080)) * 60;

        return [
            'action' => $elapsed <= $threshold ? self::ACTION_REOPEN : self::ACTION_FOLLOWUP,
            'ended_status' => $endedStatus,
            'ended_at' => $endedAt,
            'elapsed_seconds' => $elapsed,
            'freshdesk_reopened' => $freshdeskReopened,
            'reply_at' => $replyAt,
        ];
    }

    /**
     * BRD V.8: reopen the same ticket.
     */
    private function reopen(Ticket $ticket, TicketEvent $replyEvent, array $decision): void
    {
        $replyAt = $decision['reply_at'];
        $reopenNumber = $this->reopenCount($ticket) + 1;  // CAL-REOPEN-COUNT

        // Step 5: checkpoint the previous stage, open the reopen stage.
        $previousStage = $this->stageService->checkpointOpenStage($ticket, $replyEvent, $replyAt, 'ticket_reopened');
        $this->openReopenStage($ticket, $replyEvent, $decision, $previousStage);

        // Step 1: reopen marker. Status, End time and Due Date are applied when
        // the End -> Run status_changed webhook is processed.
        $ticket->reopened_at = $replyAt;
        $ticket->save();

        $this->timelineService->appendTicketEventLog(
            $ticket,
            'ro',
            $reopenNumber,
            $replyAt->format('Y-m-d\TH:i:s\Z'),
            null,
            $replyEvent
        );

        // Steps 1, 2, 7 on Freshdesk: Processing, L1 default group, tag.
        $this->outboundService->enqueueCommand(
            $ticket->ticket_id,
            self::OPERATION_REOPEN,
            "reopen:{$replyEvent->id}",
            [
                'status' => $this->processingStatusId(),
                'group_id' => $this->reopenGroupId(),
                'reopen_number' => $reopenNumber,
                'ended_at' => $decision['ended_at']->toIso8601ZuluString(),
                'elapsed_seconds' => $decision['elapsed_seconds'],
            ]
        );

        Log::info('ReopenLifecycleService: ticket reopened by requester reply', [
            'ticket_id' => $ticket->ticket_id,
            'event_id' => $replyEvent->id,
            'reopen_number' => $reopenNumber,
            'ended_status' => $decision['ended_status'],
            'elapsed_seconds' => $decision['elapsed_seconds'],
            'freshdesk_reopened' => $decision['freshdesk_reopened'],
        ]);
    }

    /**
     * The configured threshold as text ("7 ngày"), not the real elapsed time:
     * the note says which rule applied, even if the reply came on day 8 or 9.
     */
    private function thresholdLabel(): string
    {
        $minutes = max(1, (int) config('freshdesk.reopen_threshold_minutes', 10080));

        return match (true) {
            $minutes % 1440 === 0 => intdiv($minutes, 1440).' ngày',
            $minutes % 60 === 0 => intdiv($minutes, 60).' giờ',
            default => $minutes.' phút',
        };
    }

    /**
     * BRD V.7 case 3: keep the old ticket ended and create a new ticket.
     */
    private function createFollowup(Ticket $ticket, TicketEvent $replyEvent, array $decision): void
    {
        $threshold = $this->thresholdLabel();
        $oldLink = $this->ticketUrl($ticket->ticket_id);
        $subject = trim((string) $ticket->subject) !== ''
            ? (string) $ticket->subject
            : "Phản hồi ticket #{$ticket->ticket_id}";

        // Status and priority are left out on purpose: Freshdesk applies its own defaults to a new ticket.
        $createPayload = array_filter([
            'subject' => $subject,
            'requester_id' => $ticket->requester_id ? (int) $ticket->requester_id : null,
            'group_id' => $this->reopenGroupId(),
        ], static fn (mixed $value): bool => $value !== null);

        $this->outboundService->enqueueCommand(
            $ticket->ticket_id,
            self::OPERATION_FOLLOWUP,
            "followup:{$replyEvent->id}",
            [
                'source_ticket_id' => $ticket->ticket_id,
                'creation_reason' => self::CREATION_REASON,
                'ended_at' => $decision['ended_at']->toIso8601ZuluString(),
                'elapsed_seconds' => $decision['elapsed_seconds'],
                'create_payload' => $createPayload,
                'note_body' => "<div>Ticket tạo tự động do khách hàng phản hồi ticket cũ sau {$threshold}."
                    ." Ticket gốc: <a href=\"{$oldLink}\">#{$ticket->ticket_id}</a></div>",
                // Freshdesk reopened the old ticket on the reply: put it back.
                'restore_status' => $decision['freshdesk_reopened']
                    ? $this->statusId($decision['ended_status'])
                    : null,
            ]
        );

        $this->timelineService->appendTicketEventLog(
            $ticket,
            'fu',
            'requested',
            $decision['reply_at']->format('Y-m-d\TH:i:s\Z'),
            null,
            $replyEvent
        );

        Log::info('ReopenLifecycleService: follow-up ticket requested for requester reply after threshold', [
            'ticket_id' => $ticket->ticket_id,
            'event_id' => $replyEvent->id,
            'ended_status' => $decision['ended_status'],
            'elapsed_seconds' => $decision['elapsed_seconds'],
            'freshdesk_reopened' => $decision['freshdesk_reopened'],
        ]);
    }

    /**
     * One action per reply. Reopen: also one per End cycle, so several replies
     * sent before the first one took effect do not reopen twice. Follow-up: one
     * new ticket per reply.
     */
    private function alreadyHandled(Ticket $ticket, TicketEvent $replyEvent, array $decision): bool
    {
        $endedAt = $decision['ended_at'];

        $reopenedThisCycle = TicketSlaStage::query()
            ->where('ticket_id', $ticket->ticket_id)
            ->where('trigger_type', 'reopen')
            ->where(fn ($query) => $query
                ->where('opened_by_event_id', $replyEvent->id)
                ->orWhere('opened_at', '>=', $endedAt))
            ->exists();
        if ($reopenedThisCycle) {
            return true;
        }

        // After the threshold the old ticket stays ended, so every reply is its own
        // event and gets its own new ticket. Only a repeat of the same reply
        // (duplicate webhook, retry) is skipped.
        return FreshdeskOutboundOperation::query()
            ->where('ticket_id', $ticket->ticket_id)
            ->where('operation_type', self::OPERATION_FOLLOWUP)
            ->where('idempotency_key', "followup:{$replyEvent->id}")
            ->whereNotIn('state', ['failed', 'superseded'])
            ->exists();
    }

    private function openReopenStage(
        Ticket $ticket,
        TicketEvent $replyEvent,
        array $decision,
        ?TicketSlaStage $previousStage
    ): void {
        $ttr = $ticket->getOrCreateTtrMetric();
        $rt = $ticket->getOrCreateFirstResponseMetric();
        $replyAt = $decision['reply_at'];

        $policyId = $previousStage?->sla_policy_id
            ?? SlaPolicy::getPolicy((string) $ticket->ticket_type, (string) $ticket->priority)?->id;
        if (! $policyId) {
            // The reopen itself still goes ahead; only the stage record is skipped.
            Log::warning('ReopenLifecycleService: no SLA policy for the reopen stage', [
                'ticket_id' => $ticket->ticket_id,
                'event_id' => $replyEvent->id,
            ]);

            return;
        }

        $stage = TicketSlaStage::create([
            'ticket_id' => $ticket->ticket_id,
            'sla_policy_id' => $policyId,
            'sequence_number' => ((int) $ticket->slaStages()->max('sequence_number')) + 1,
            'priority_stage_number' => null,
            'trigger_type' => 'reopen',
            'priority' => $ticket->priority,
            'processing_mode' => $ttr->processing_mode === 'due-driven' ? 'due-driven' : 'priority-driven',
            'opened_at' => $replyAt,
            'opened_by_event_id' => $replyEvent->id,
        ]);

        // Priority-driven: the Due Date moves by the closed time once the ticket
        // runs again (CAL-PRIORITY-DEADLINE-ADJUSTMENT). Due-driven keeps it.
        $due = $ttr->latest_due_date_ttr ? Carbon::parse($ttr->latest_due_date_ttr) : null;
        $ticketStillEnded = $this->timerService->isEndStatus($ticket->status);
        if ($due && $ttr->processing_mode !== 'due-driven' && $ticketStillEnded) {
            $due = $due->copy()->addSeconds(max(0, $replyAt->timestamp - $decision['ended_at']->timestamp));
        }

        TicketSlaStageMetric::create([
            'ticket_sla_stage_id' => $stage->id,
            'metric_type' => 'ttr',
            'sla_goal_seconds' => (int) $ttr->total_seconds,
            'used_before_seconds' => (int) $ttr->used_seconds,
            'effective_sla_seconds' => (int) $ttr->total_seconds,
            'extra_time_granted_seconds' => 0,
            'eligibility_status' => 'not_applicable',
            'old_due_at' => $ttr->latest_due_date_ttr,
            'standard_due_at' => $due,
            'adjusted_due_at' => $due,
            'metric_result' => 'pending',
            'result_reason' => 'reopen',
        ]);

        // Step 6 / BR-STA-03: the first response counter never runs again.
        TicketSlaStageMetric::create([
            'ticket_sla_stage_id' => $stage->id,
            'metric_type' => 'rt',
            'sla_goal_seconds' => (int) $rt->total_seconds,
            'used_before_seconds' => (int) $rt->used_seconds,
            'effective_sla_seconds' => 0,
            'extra_time_granted_seconds' => 0,
            'eligibility_status' => 'not_applicable',
            'old_due_at' => $rt->latest_due_date_rt,
            'standard_due_at' => $rt->latest_due_date_rt,
            'adjusted_due_at' => $rt->latest_due_date_rt,
            'metric_result' => 'not_applicable',
            'result_reason' => 'first_response_not_recounted_on_reopen',
        ]);
    }

    /**
     * @return Collection<int, array{at: Carbon, old: ?string, new: ?string}>
     */
    private function statusTransitions(Ticket $ticket, Carbon $until): Collection
    {
        return TicketEvent::query()
            ->where('ticket_id', $ticket->ticket_id)
            ->where('event_type', TicketEvent::EVENT_STATUS_CHANGED)
            ->where('event_timestamp', '<=', $until)
            ->orderBy('event_timestamp')
            ->orderBy('id')
            ->get(['id', 'field_changes', 'event_timestamp'])
            ->map(function (TicketEvent $event): ?array {
                $change = collect($event->getFieldChanges())->firstWhere('field', 'status');
                if (! $change) {
                    return null;
                }

                return [
                    'at' => Carbon::parse($event->event_timestamp)->utc(),
                    'old' => $this->timerService->canonicalizeStatus($change['old_value'] ?? null),
                    'new' => $this->timerService->canonicalizeStatus($change['new_value'] ?? null),
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * End time of the End cycle that was open when the requester replied:
     * when it entered Resolved, or when it first became Closed (BR-REO-01).
     */
    private function endedAt(Ticket $ticket, string $endedStatus, Collection $cycleTransitions): ?Carbon
    {
        $cycleStartedAt = null;
        $firstClosedAt = null;

        foreach ($cycleTransitions->reverse() as $transition) {
            if ($transition['new'] === 'Closed') {
                $firstClosedAt = $transition['at'];
            }
            if (! $this->timerService->isEndStatus($transition['old'])
                && $this->timerService->isEndStatus($transition['new'])) {
                $cycleStartedAt = $transition['at'];
                break;
            }
        }

        if ($endedStatus === 'Closed') {
            $endedAt = $firstClosedAt ?? $cycleStartedAt ?? $ticket->closed_at;
        } else {
            $endedAt = $cycleStartedAt ?? $ticket->resolved_at;
        }

        return $endedAt ? Carbon::parse($endedAt)->utc() : null;
    }

    private function reopenCount(Ticket $ticket): int
    {
        return TicketSlaStage::query()
            ->where('ticket_id', $ticket->ticket_id)
            ->where('trigger_type', 'reopen')
            ->count();
    }

    private function reopenGroupId(): ?int
    {
        $configured = config('freshdesk.reopen_group_id');
        if (is_numeric($configured)) {
            return (int) $configured;
        }

        $groupId = FreshdeskGroup::query()
            ->where('is_default_assignment', true)
            ->where('is_active', true)
            ->value('group_id');

        if (! $groupId) {
            Log::warning('ReopenLifecycleService: no L1 default group configured; group is left unchanged');
        }

        return $groupId ? (int) $groupId : null;
    }

    private function processingStatusId(): int
    {
        return $this->statusId('Processing') ?? 7;
    }

    private function statusId(?string $statusName): ?int
    {
        $id = array_search($statusName, config('freshdesk.status_map', []), true);

        return $id === false ? null : (int) $id;
    }

    private function ticketUrl(int $ticketId): string
    {
        return 'https://'.config('freshdesk.domain').'/a/tickets/'.$ticketId;
    }
}
