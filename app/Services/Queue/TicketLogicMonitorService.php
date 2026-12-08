<?php

namespace App\Services\Queue;

use App\Models\TicketEvent;

/**
 * Dashboard numbers for the SLA calculation step (ticket-logic worker).
 * Reads only the unfinished statuses, so the large 'processed' set is never scanned.
 */
class TicketLogicMonitorService
{
    /**
     * @return array{pending: int, queued: int, processing: int, failed: int, blocked_tickets: int}
     */
    public function counts(): array
    {
        $byStatus = TicketEvent::query()
            ->whereIn('status', [
                TicketEvent::STATUS_PENDING,
                TicketEvent::STATUS_QUEUED,
                TicketEvent::STATUS_PROCESSING,
                TicketEvent::STATUS_FAILED,
            ])
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'pending' => (int) ($byStatus[TicketEvent::STATUS_PENDING] ?? 0),
            'queued' => (int) ($byStatus[TicketEvent::STATUS_QUEUED] ?? 0),
            'processing' => (int) ($byStatus[TicketEvent::STATUS_PROCESSING] ?? 0),
            'failed' => (int) ($byStatus[TicketEvent::STATUS_FAILED] ?? 0),
            'blocked_tickets' => TicketEvent::query()
                ->where('status', TicketEvent::STATUS_FAILED)
                ->distinct()
                ->count('ticket_id'),
        ];
    }
}
