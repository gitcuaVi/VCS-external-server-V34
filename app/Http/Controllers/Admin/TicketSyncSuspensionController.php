<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminAuditService;
use App\Services\Queue\TicketSyncSuspensionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class TicketSyncSuspensionController extends Controller
{
    use RespondsToAdminActions;

    public function __construct(
        private readonly TicketSyncSuspensionService $suspensions,
        private readonly AdminAuditService $audit,
    ) {}

    public function index(): View
    {
        return view('admin.ticket_sync_suspensions', [
            'suspensions' => $this->suspensions->paginate(),
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $input = $request->validate([
            'ticket_id' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);
        $ticketId = (int) $input['ticket_id'];
        $actor = (string) $request->session()->get('admin_username', 'unknown');

        try {
            $this->suspensions->suspendManually($ticketId, $input['reason'] ?? null, $actor);
        } catch (InvalidArgumentException $exception) {
            return $this->actionResult($request, false, $exception->getMessage());
        }

        $this->audit->record($request, 'ticket_sync.suspend', 'ticket', $ticketId, null, ['reason' => $input['reason'] ?? null]);

        return $this->actionResult($request, true, "Đã ngừng đồng bộ ticket {$ticketId}. Các lệnh gửi Freshdesk của ticket này sẽ bị bỏ qua.");
    }

    public function resume(Request $request, int $ticketId): RedirectResponse|JsonResponse
    {
        try {
            $this->suspensions->resume($ticketId);
        } catch (InvalidArgumentException $exception) {
            return $this->actionResult($request, false, $exception->getMessage());
        }

        $this->audit->record($request, 'ticket_sync.resume', 'ticket', $ticketId);

        return $this->actionResult($request, true, "Đã bật lại đồng bộ ticket {$ticketId} và xếp một lần sync SLA.");
    }
}
