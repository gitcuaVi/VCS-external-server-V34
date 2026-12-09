<?php

namespace App\Services\Queue;

use App\Jobs\ProcessTicketEventJob;
use App\Jobs\StartTicketReplayJob;
use App\Models\TicketEvent;
use App\Models\TicketLogicOutbox;
use App\Services\RocketChatService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TicketLogicOutboxDispatcher
{
    /** Most Rocket.Chat alerts one dispatcher run may send for blocked tickets. */
    private const MAX_ALERTS_PER_RUN = 3;

    public function dispatch(int $limit): DispatchResult
    {
        $ids = TicketLogicOutbox::query()
            ->where(function ($query): void {
                $query->where(function ($ready): void {
                    $ready->whereIn('state', ['ready', 'replay_requested'])
                        ->where('available_at', '<=', now());
                })->orWhere(function ($expired): void {
                    $expired->whereIn('state', ['dispatched', 'processing', 'replay_start_dispatched', 'replay_initializing', 'replaying', 'replay_continue_dispatched'])
                        ->where('visibility_at', '<=', now());
                });
            })
            ->orderBy('available_at')
            ->limit(max(1, $limit))
            ->pluck('id');

        $dispatched = 0;
        $failures = 0;
        $blocked = [];

        foreach ($ids as $id) {
            $claim = DB::transaction(function () use ($id, &$blocked): ?array {
                $outbox = TicketLogicOutbox::query()->whereKey($id)->lockForUpdate()->first();
                if (! $outbox) {
                    return null;
                }

                $expired = $outbox->visibility_at && $outbox->visibility_at->lte(now());
                $replay = $outbox->dispatch_kind === 'replay'
                    || str_starts_with($outbox->state, 'replay_')
                    || $outbox->state === 'replaying';
                $continueReplay = in_array($outbox->state, ['replaying', 'replay_continue_dispatched'], true);

                if (! $expired && ! in_array($outbox->state, ['ready', 'replay_requested'], true)) {
                    return null;
                }

                // A ticket handed out again and again without finishing (worker
                // died, Redis down) is blocked once it passes the limit. Replay
                // works in many steps on purpose, so it is not counted.
                $redispatches = (int) $outbox->redispatch_count + (! $replay && $expired ? 1 : 0);
                if (! $replay && $redispatches > $this->maxRedispatch()) {
                    $this->blockTicket($outbox);
                    $blocked[] = (int) $outbox->ticket_id;

                    return null;
                }

                $token = (string) Str::uuid();
                $generation = $outbox->requested_generation;
                $state = $replay
                    ? ($continueReplay ? 'replay_continue_dispatched' : 'replay_start_dispatched')
                    : 'dispatched';

                $outbox->forceFill([
                    'state' => $state,
                    'dispatch_kind' => $replay ? 'replay' : 'normal',
                    'lease_token' => $token,
                    'visibility_at' => now()->addSeconds($replay ? 360 : 150),
                    'heartbeat_at' => now(),
                    'last_error' => null,
                    'redispatch_count' => $replay ? (int) $outbox->redispatch_count : $redispatches,
                ])->save();

                return [
                    'id' => $outbox->id,
                    'ticket_id' => $outbox->ticket_id,
                    'token' => $token,
                    'generation' => $generation,
                    'sync_epoch' => $outbox->sync_epoch,
                    'replay' => $replay,
                    'continue_replay' => $continueReplay,
                ];
            });

            if (! $claim) {
                continue;
            }

            try {
                if ($claim['replay'] && ! $claim['continue_replay']) {
                    StartTicketReplayJob::dispatch(
                        $claim['ticket_id'],
                        $claim['token'],
                        $claim['generation'],
                        $claim['sync_epoch']
                    )->onQueue('ticket-logic');
                } else {
                    ProcessTicketEventJob::dispatch(
                        $claim['ticket_id'],
                        $claim['continue_replay'],
                        $claim['continue_replay'],
                        $claim['token'],
                        $claim['generation'],
                        $claim['sync_epoch']
                    )->onQueue('ticket-logic');
                }
                $dispatched++;
            } catch (\Throwable $exception) {
                $failures++;
                TicketLogicOutbox::query()
                    ->whereKey($claim['id'])
                    ->where('lease_token', $claim['token'])
                    ->where('requested_generation', $claim['generation'])
                    ->update([
                        'state' => $claim['replay']
                            ? ($claim['continue_replay'] ? 'replaying' : 'replay_requested')
                            : 'ready',
                        'lease_token' => null,
                        'visibility_at' => $claim['continue_replay'] ? now()->addSeconds(5) : null,
                        'available_at' => now()->addSeconds(5),
                        'last_error' => $exception->getMessage(),
                        // The claim above counted nothing yet: this failed hand-out is one more.
                        'redispatch_count' => $claim['replay']
                            ? DB::raw('redispatch_count')
                            : DB::raw('redispatch_count + 1'),
                    ]);
                Log::warning('Logic outbox Redis dispatch failed', $claim + [
                    'reason' => $exception->getMessage(),
                ]);
                break;
            }
        }

        $this->alertBlocked($blocked);

        return new DispatchResult($dispatched, $failures);
    }

    private function maxRedispatch(): int
    {
        return max(1, (int) config('freshdesk.ticket_logic.max_redispatch', 5));
    }

    /**
     * Same end state as a failed job: the waiting events are marked failed and
     * the outbox is blocked, so the ticket shows in "Ticket bị chặn" and an
     * operator can unblock it once the cause is fixed.
     */
    private function blockTicket(TicketLogicOutbox $outbox): void
    {
        $reason = 'Ticket được giao xử lý lại quá '.$this->maxRedispatch()
            .' lần mà chưa xong (worker dừng hoặc Redis lỗi). Hệ thống chặn ticket để không lặp mãi.';

        TicketEvent::query()
            ->where('ticket_id', $outbox->ticket_id)
            ->whereIn('status', [
                TicketEvent::STATUS_PENDING,
                TicketEvent::STATUS_QUEUED,
                TicketEvent::STATUS_PROCESSING,
            ])
            ->where('logic_generation', '<=', $outbox->requested_generation)
            ->update([
                'status' => TicketEvent::STATUS_FAILED,
                'locked_at' => null,
                'processing_token' => null,
                'last_error' => $reason,
            ]);

        $outbox->forceFill([
            'state' => 'blocked',
            'lease_token' => null,
            'visibility_at' => null,
            'last_error' => $reason,
        ])->save();

        Log::error('Ticket logic outbox blocked after too many hand-outs', [
            'ticket_id' => $outbox->ticket_id,
            'redispatch_count' => $outbox->redispatch_count,
            'max' => $this->maxRedispatch(),
            'manual_required' => true,
        ]);
    }

    /**
     * Sending an alert waits for Rocket.Chat (up to a few seconds when it is
     * down), and this runs inside the dispatcher loop. A mass outage could block
     * many tickets at once, so only the first few are alerted per run; every
     * blocked ticket is still logged and listed in "Ticket bị chặn".
     *
     * @param  list<int>  $ticketIds
     */
    private function alertBlocked(array $ticketIds): void
    {
        if (count($ticketIds) > self::MAX_ALERTS_PER_RUN) {
            Log::warning('Blocked-ticket alerts limited for this run', [
                'blocked' => count($ticketIds),
                'alerted' => self::MAX_ALERTS_PER_RUN,
            ]);
        }

        foreach (array_slice($ticketIds, 0, self::MAX_ALERTS_PER_RUN) as $ticketId) {
            try {
                app(RocketChatService::class)->sendSystemErrorAlert(
                    new \RuntimeException('Ticket bị chặn: giao xử lý lại quá '.$this->maxRedispatch().' lần.'),
                    $ticketId,
                    'Xử lý SLA ticket Freshdesk'
                );
            } catch (\Throwable $exception) {
                Log::warning('Failed to send the blocked-ticket alert', ['error' => $exception->getMessage()]);
            }
        }
    }
}
