<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FreshdeskOutboundOperation;
use App\Services\AdminAuditService;
use App\Services\Queue\OutboundMonitorService;
use App\Services\Queue\OutboundRetryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class OutboundOperationController extends Controller
{
    use RespondsToAdminActions;

    /** 'retrying' is not a stored state: a 'ready' operation that already failed once. */
    public const STATES = ['failed', 'retrying', 'ready', 'dispatched', 'processing', 'completed', 'superseded'];

    public function __construct(
        private readonly OutboundRetryService $retry,
        private readonly OutboundMonitorService $monitor,
        private readonly AdminAuditService $audit,
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'state' => ['nullable', 'in:'.implode(',', self::STATES)],
            'ticket_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $state = $filters['state'] ?? 'failed';

        $operations = FreshdeskOutboundOperation::query()
            ->when(
                $state === 'retrying',
                fn ($query) => $query->where('state', 'ready')->whereNotNull('last_error'),
                fn ($query) => $query->where('state', $state)
            )
            ->when($filters['ticket_id'] ?? null, fn ($query, $ticketId) => $query->where('ticket_id', $ticketId))
            ->orderByDesc('updated_at')
            ->paginate(50)
            ->withQueryString();

        return view('admin.outbound_operations', [
            'operations' => $operations,
            'state' => $state,
            'ticketId' => $filters['ticket_id'] ?? null,
            'states' => self::STATES,
            'counts' => $this->monitor->stateCounts(),
            'retryableCommands' => OutboundRetryService::RETRYABLE_COMMANDS,
            'retryableIds' => $this->retry->retryableCommandIds($operations->items()),
        ]);
    }

    public function errorGroups(): View
    {
        return view('admin.outbound_error_groups', [
            'groups' => $this->monitor->errorGroups(),
            'scanLimit' => OutboundMonitorService::GROUP_SCAN_LIMIT,
            'bulkLimit' => OutboundMonitorService::BULK_RETRY_LIMIT,
        ]);
    }

    public function retryAllFailed(Request $request): RedirectResponse|JsonResponse
    {
        $result = $this->monitor->retryAllFailed();

        $this->audit->record($request, 'outbound.retry_all_failed', 'outbound_operations', null, null, $result);

        return $this->actionResult($request, true, $this->bulkMessage($result));
    }

    /** @param array{queued: int, skipped: int, capped: bool} $result */
    private function bulkMessage(array $result): string
    {
        $message = "Đã xếp lịch chạy lại {$result['queued']} ticket, bỏ qua {$result['skipped']}.";

        return $result['capped']
            ? $message.' Còn lại chưa chạy do giới hạn mỗi lần, bấm lại sau ít phút.'
            : $message;
    }

    public function retryErrorGroup(Request $request, string $groupId): RedirectResponse
    {
        try {
            $result = $this->monitor->retryGroup($groupId);
        } catch (InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $this->audit->record(
            $request,
            'outbound.retry_error_group',
            'outbound_error_group',
            null,
            null,
            ['group_id' => $groupId] + $result
        );

        return back()->with('success', $this->bulkMessage($result));
    }

    public function stopOperation(Request $request, string $operationId): RedirectResponse|JsonResponse
    {
        try {
            $operation = $this->retry->stopOperation(
                $operationId,
                (string) $request->session()->get('admin_username', 'unknown')
            );
        } catch (InvalidArgumentException $exception) {
            return $this->actionResult($request, false, $exception->getMessage());
        }

        $this->audit->record(
            $request,
            'outbound.stop',
            'ticket',
            (int) $operation->ticket_id,
            ['operation_id' => $operationId],
            ['operation_type' => $operation->operation_type]
        );

        return $this->actionResult($request, true, "Đã dừng {$operation->operation_type} của ticket {$operation->ticket_id}. Lệnh nằm trong danh sách Failed, có thể chạy lại.");
    }

    public function resyncTicket(Request $request, int $ticketId): RedirectResponse|JsonResponse
    {
        try {
            $operation = $this->retry->resyncTicket($ticketId);
        } catch (InvalidArgumentException $exception) {
            return $this->actionResult($request, false, $exception->getMessage());
        }

        $this->audit->record(
            $request,
            'outbound.resync_ticket',
            'ticket',
            $ticketId,
            null,
            ['operation_id' => $operation->operation_id]
        );

        return $this->actionResult($request, true, "Đã xếp lịch sync lại ticket {$ticketId}.");
    }

    public function retryFollowupNote(Request $request, string $operationId): RedirectResponse
    {
        try {
            $operation = $this->retry->retryFollowupNote($operationId);
        } catch (InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $this->audit->record(
            $request,
            'outbound.retry_followup_note',
            'ticket',
            (int) $operation->ticket_id,
            ['operation_id' => $operationId],
            ['new_ticket_id' => $operation->remote_id]
        );

        return back()->with('success', "Đã thêm lại ghi chú liên kết vào ticket {$operation->remote_id}.");
    }

    public function retryOperation(Request $request, string $operationId): RedirectResponse|JsonResponse
    {
        try {
            $operation = $this->retry->retryCommand($operationId);
        } catch (InvalidArgumentException $exception) {
            return $this->actionResult($request, false, $exception->getMessage());
        }

        $this->audit->record(
            $request,
            'outbound.retry_command',
            'ticket',
            (int) $operation->ticket_id,
            ['operation_id' => $operationId],
            ['operation_id' => $operation->operation_id, 'operation_type' => $operation->operation_type]
        );

        return $this->actionResult($request, true, "Đã xếp lịch chạy lại {$operation->operation_type} cho ticket {$operation->ticket_id}.");
    }
}
