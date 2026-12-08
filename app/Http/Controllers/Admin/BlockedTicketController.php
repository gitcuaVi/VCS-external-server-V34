<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminAuditService;
use App\Services\Queue\TicketUnblockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class BlockedTicketController extends Controller
{
    public function __construct(
        private readonly TicketUnblockService $unblocker,
        private readonly AdminAuditService $audit,
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'ticket_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return view('admin.blocked_tickets', [
            'tickets' => $this->unblocker->blockedTickets($filters['ticket_id'] ?? null),
            'ticketId' => $filters['ticket_id'] ?? null,
        ]);
    }

    public function unblock(Request $request, int $ticketId): RedirectResponse
    {
        try {
            $resetEvents = $this->unblocker->unblock($ticketId);
        } catch (InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $this->audit->record(
            $request,
            'blocked_ticket.unblock',
            'ticket',
            $ticketId,
            null,
            ['events_reset' => $resetEvents]
        );

        return back()->with('success', "Đã gỡ chặn ticket {$ticketId}: {$resetEvents} event sẽ được xử lý lại trong vòng một phút.");
    }
}
