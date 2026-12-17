<?php

namespace App\Services\Queue;

use App\Models\Ticket;
use App\Models\TicketSyncSuspension;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * A suspended ticket is no longer sent to Freshdesk: its outbound operations end
 * as 'superseded' without an API call. Used for tickets Freshdesk refuses for
 * good (404 / 405, for example a spam or deleted ticket) and for manual stops.
 */
class TicketSyncSuspensionService
{
    public const SYSTEM = 'hệ thống';

    /** Freshdesk answers that mean the ticket itself cannot be updated. */
    public const SUSPENDING_STATUSES = [404, 405];

    /** Operations that act on the ticket itself; others (a new follow-up ticket) say nothing about it. */
    private const TICKET_OPERATIONS = [
        FreshdeskOutboundService::SYNC_SLA,
        FreshdeskOutboundService::SYNC_PRIORITY_DUE,
        FreshdeskOutboundService::ADD_TAG,
        'change_due_date',
        'change_group',
        'reopen_ticket',
    ];

    public function __construct(private readonly OutboundRetryService $retry) {}

    public function isSuspended(int $ticketId): bool
    {
        return TicketSyncSuspension::query()->whereKey($ticketId)->exists();
    }

    /** True when a permanent failure of this kind should stop the whole ticket. */
    public function shouldSuspendAfter(string $operationType, ?int $httpStatus): bool
    {
        return $httpStatus !== null
            && in_array($httpStatus, self::SUSPENDING_STATUSES, true)
            && in_array($operationType, self::TICKET_OPERATIONS, true);
    }

    public function suspend(int $ticketId, string $reason, ?int $httpStatus, string $by): TicketSyncSuspension
    {
        $suspension = TicketSyncSuspension::query()->firstOrCreate(
            ['ticket_id' => $ticketId],
            [
                'reason' => mb_substr($reason, 0, 255),
                'http_status' => $httpStatus,
                'suspended_by' => mb_substr($by, 0, 100),
                'suspended_at' => now(),
            ]
        );

        if ($suspension->wasRecentlyCreated) {
            Log::warning('Ticket sync suspended', [
                'ticket_id' => $ticketId,
                'http_status' => $httpStatus,
                'suspended_by' => $by,
                'reason' => $reason,
            ]);
        }

        return $suspension;
    }

    /**
     * Manual stop from the admin page.
     *
     * @throws InvalidArgumentException when the ticket is unknown or already suspended
     */
    public function suspendManually(int $ticketId, ?string $reason, string $by): TicketSyncSuspension
    {
        if (! Ticket::query()->where('ticket_id', $ticketId)->exists()) {
            throw new InvalidArgumentException("Ticket {$ticketId} không có trong hệ thống.");
        }
        if ($this->isSuspended($ticketId)) {
            throw new InvalidArgumentException("Ticket {$ticketId} đã ngừng đồng bộ.");
        }

        return $this->suspend($ticketId, trim((string) $reason) ?: 'Dừng thủ công', null, $by);
    }

    /**
     * Allow the ticket to sync again and queue one sync_sla, so Freshdesk catches
     * up with everything that changed while it was suspended.
     *
     * @throws InvalidArgumentException when the ticket is not suspended
     */
    public function resume(int $ticketId): void
    {
        $deleted = TicketSyncSuspension::query()->whereKey($ticketId)->delete();
        if ($deleted !== 1) {
            throw new InvalidArgumentException("Ticket {$ticketId} không ở trạng thái ngừng đồng bộ.");
        }

        $this->retry->resyncTicket($ticketId);
    }

    public function count(): int
    {
        return TicketSyncSuspension::query()->count();
    }

    public function paginate(int $perPage = 50, ?int $ticketId = null): LengthAwarePaginator
    {
        return TicketSyncSuspension::query()
            ->when($ticketId !== null, fn ($query) => $query->where('ticket_id', $ticketId))
            ->orderByDesc('suspended_at')
            ->paginate($perPage)
            ->withQueryString();
    }
}
