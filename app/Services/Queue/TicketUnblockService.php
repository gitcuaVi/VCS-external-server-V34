<?php

namespace App\Services\Queue;

use App\Models\TicketEvent;
use App\Models\TicketLogicOutbox;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Manual recovery for tickets whose events ended in 'failed'.
 *
 * ProcessTicketEventJob marks every waiting event of a ticket 'failed' and
 * blocks its logic outbox after the last retry, and then skips the ticket
 * until someone intervenes. Each event runs in one transaction, so a failed
 * event left nothing behind and can simply run again. Fix the cause first,
 * otherwise the ticket is blocked again after four more tries.
 */
class TicketUnblockService
{
    /**
     * Tickets that currently have failed events, oldest first.
     */
    public function blockedTickets(?int $ticketId = null, int $perPage = 50): LengthAwarePaginator
    {
        $page = TicketEvent::query()
            ->select('ticket_id', DB::raw('COUNT(*) AS failed_count'), DB::raw('MIN(event_timestamp) AS first_event_at'))
            ->where('status', TicketEvent::STATUS_FAILED)
            ->when($ticketId, fn ($query, $id) => $query->where('ticket_id', $id))
            ->groupBy('ticket_id')
            ->orderBy('first_event_at')
            ->paginate($perPage)
            ->withQueryString();

        $ids = $page->getCollection()->pluck('ticket_id');
        $outboxes = TicketLogicOutbox::query()->whereIn('ticket_id', $ids)->get()->keyBy('ticket_id');
        $firstFailed = TicketEvent::query()
            ->whereIn('ticket_id', $ids)
            ->where('status', TicketEvent::STATUS_FAILED)
            ->orderBy('event_timestamp')
            ->orderBy('id')
            ->get(['id', 'ticket_id', 'event_type', 'last_error'])
            ->unique('ticket_id')
            ->keyBy('ticket_id');

        return $page->setCollection($page->getCollection()->map(function (TicketEvent $row) use ($outboxes, $firstFailed): object {
            $outbox = $outboxes->get($row->ticket_id);
            $first = $firstFailed->get($row->ticket_id);

            return (object) [
                'ticket_id' => (int) $row->ticket_id,
                'failed_count' => (int) $row->failed_count,
                'first_event_at' => $row->first_event_at,
                'first_event_type' => $first?->event_type,
                'last_error' => $first?->last_error,
                'outbox_state' => $outbox?->state,
                'replay_locked' => $outbox !== null && $this->isReplay($outbox),
            ];
        }));
    }

    /**
     * Put the failed events of a ticket back to pending and let the logic
     * outbox dispatch the ticket again.
     *
     * @return int number of events put back to pending
     *
     * @throws InvalidArgumentException when the ticket cannot be unblocked now
     */
    public function unblock(int $ticketId): int
    {
        // Same lock ProcessTicketEventJob holds while it works on the ticket.
        $lock = Cache::lock("ticket_processing:{$ticketId}", 30);
        if (! $lock->get()) {
            throw new InvalidArgumentException("Ticket {$ticketId} đang được xử lý, thử lại sau ít giây.");
        }

        try {
            return DB::transaction(fn (): int => $this->resetTicket($ticketId));
        } finally {
            $lock->release();
        }
    }

    private function resetTicket(int $ticketId): int
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(?)', [$ticketId]);
        }

        $outbox = TicketLogicOutbox::query()->where('ticket_id', $ticketId)->lockForUpdate()->first();
        if ($outbox && $this->isReplay($outbox)) {
            throw new InvalidArgumentException(
                "Ticket {$ticketId} đang ở chế độ replay, không gỡ chặn nhanh được. Liên hệ đội phát triển."
            );
        }

        $reset = TicketEvent::query()
            ->where('ticket_id', $ticketId)
            ->where('status', TicketEvent::STATUS_FAILED)
            ->update([
                'status' => TicketEvent::STATUS_PENDING,
                'attempt_count' => 0,
                'last_error' => null,
                'locked_at' => null,
                'processing_token' => null,
            ]);

        if ($reset === 0) {
            throw new InvalidArgumentException("Ticket {$ticketId} không có sự kiện lỗi để gỡ chặn.");
        }

        $latestGeneration = (int) TicketEvent::query()->where('ticket_id', $ticketId)->max('logic_generation');

        if (! $outbox) {
            TicketLogicOutbox::query()->create([
                'ticket_id' => $ticketId,
                'state' => 'ready',
                'dispatch_kind' => 'normal',
                'requested_generation' => $latestGeneration,
                'acked_generation' => 0,
                'sync_epoch' => 0,
                'available_at' => now(),
            ]);

            return $reset;
        }

        $outbox->forceFill([
            'state' => 'ready',
            'dispatch_kind' => 'normal',
            'requested_generation' => max((int) $outbox->requested_generation, $latestGeneration),
            'lease_token' => null,
            'visibility_at' => null,
            'available_at' => now(),
            'last_error' => null,
            'redispatch_count' => 0,
        ])->save();

        return $reset;
    }

    private function isReplay(TicketLogicOutbox $outbox): bool
    {
        return $outbox->dispatch_kind === 'replay'
            || str_starts_with((string) $outbox->state, 'replay_')
            || $outbox->state === 'replaying';
    }
}
