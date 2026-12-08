<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FreshdeskOutboundOperation;
use App\Models\TicketSyncSuspension;
use App\Services\AdminAuditService;
use App\Services\Queue\OutboundBulkService;
use App\Services\Queue\OutboundMonitorService;
use App\Services\Queue\OutboundRetryService;
use App\Support\AdminLabels;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class OutboundOperationController extends Controller
{
    use RespondsToAdminActions;

    /**
     * 'retrying' is not a stored state: a 'ready' operation that already failed once.
     * 'acknowledged' is a failed operation an operator marked as handled.
     */
    public const STATES = ['failed', 'retrying', 'ready', 'dispatched', 'processing', 'completed', 'superseded', 'acknowledged'];

    public const OPERATION_TYPES = [
        'sync_sla', 'sync_priority_due', 'change_due_date', 'change_group',
        'add_tag', 'reopen_ticket', 'create_followup_ticket',
    ];

    public const BULK_ACTIONS = ['retry', 'ack', 'unack', 'stop'];

    private const GROUPS_PER_PAGE = 20;

    public function __construct(
        private readonly OutboundRetryService $retry,
        private readonly OutboundMonitorService $monitor,
        private readonly OutboundBulkService $bulk,
        private readonly AdminAuditService $audit,
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'state' => ['nullable', 'in:'.implode(',', self::STATES)],
            'ticket_id' => ['nullable', 'integer', 'min:1'],
            'type' => ['nullable', 'in:'.implode(',', self::OPERATION_TYPES)],
            'kind' => ['nullable', 'in:permanent,transient,unknown'],
        ]);
        $state = $filters['state'] ?? 'failed';

        $operations = FreshdeskOutboundOperation::query()
            ->when(
                $state === 'retrying',
                fn ($query) => $query->where('state', 'ready')->whereNotNull('last_error'),
                fn ($query) => match ($state) {
                    'failed' => $query->openFailed(),
                    'acknowledged' => $query->where('state', 'failed')->whereNotNull('acknowledged_at'),
                    default => $query->where('state', $state),
                }
            )
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('operation_type', $type))
            ->when($filters['kind'] ?? null, fn ($query, $kind) => $query->ofErrorKind($kind))
            ->when($filters['ticket_id'] ?? null, fn ($query, $ticketId) => $query->where('ticket_id', $ticketId))
            ->orderByDesc('updated_at')
            ->paginate(50)
            ->withQueryString();

        return view('admin.outbound_operations', [
            'operations' => $operations,
            'state' => $state,
            'ticketId' => $filters['ticket_id'] ?? null,
            'type' => $filters['type'] ?? null,
            'kind' => $filters['kind'] ?? null,
            'types' => self::OPERATION_TYPES,
            'states' => self::STATES,
            'bulkLimit' => OutboundBulkService::MAX_SELECTION,
            'retryableCommands' => OutboundRetryService::RETRYABLE_COMMANDS,
            'retryableIds' => $this->retry->retryableCommandIds($operations->items()),
            'suspendedTickets' => TicketSyncSuspension::query()
                ->whereIn('ticket_id', collect($operations->items())->pluck('ticket_id')->unique()->all())
                ->pluck('ticket_id')
                ->mapWithKeys(fn ($ticketId): array => [(int) $ticketId => true])
                ->all(),
        ]);
    }

    public function errorGroups(Request $request): View
    {
        $groups = $this->monitor->errorGroups();
        $page = max(1, (int) $request->query('page', 1));

        return view('admin.outbound_error_groups', [
            'groups' => new LengthAwarePaginator(
                $groups->forPage($page, self::GROUPS_PER_PAGE)->values(),
                $groups->count(),
                self::GROUPS_PER_PAGE,
                $page,
                ['path' => $request->url(), 'query' => $request->query()]
            ),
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

    public function acknowledge(Request $request, string $operationId): RedirectResponse|JsonResponse
    {
        $request->validate(['note' => ['nullable', 'string', 'max:255']]);
        $changed = $this->bulk->acknowledge([$operationId], $request->input('note'), $this->actor($request));
        if ($changed !== 1) {
            return $this->actionResult($request, false, 'Chỉ đánh dấu được lệnh đang thất bại và chưa xử lý.');
        }

        $this->audit->record($request, 'outbound.acknowledge', 'outbound_operation', null, null, [
            'operation_id' => $operationId,
            'note' => $request->input('note'),
        ]);

        return $this->actionResult($request, true, 'Đã đánh dấu đã xử lý. Dòng này được ẩn khỏi danh sách thất bại.');
    }

    public function unacknowledge(Request $request, string $operationId): RedirectResponse|JsonResponse
    {
        if ($this->bulk->unacknowledge([$operationId]) !== 1) {
            return $this->actionResult($request, false, 'Lệnh này không ở trạng thái đã xử lý.');
        }

        $this->audit->record($request, 'outbound.unacknowledge', 'outbound_operation', null, null, ['operation_id' => $operationId]);

        return $this->actionResult($request, true, 'Đã đưa lệnh trở lại danh sách thất bại.');
    }

    public function bulkAction(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'action' => ['required', 'in:'.implode(',', self::BULK_ACTIONS)],
            'ids' => ['required', 'array', 'min:1', 'max:'.OutboundBulkService::MAX_SELECTION],
            'ids.*' => ['required', 'uuid'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $ids = array_values($input['ids']);
        $actor = $this->actor($request);

        [$summary, $message] = match ($input['action']) {
            'ack' => $this->summarise(['changed' => $this->bulk->acknowledge($ids, $input['note'] ?? null, $actor)], 'Đã đánh dấu đã xử lý %d dòng.'),
            'unack' => $this->summarise(['changed' => $this->bulk->unacknowledge($ids)], 'Đã đưa %d dòng trở lại danh sách thất bại.'),
            'stop' => $this->summarise($this->bulk->stop($ids, $actor), 'Đã dừng %d lệnh đang chờ gửi.', 'stopped'),
            default => $this->summarise($this->bulk->retry($ids), 'Đã xếp lịch chạy lại %d ticket.', 'queued'),
        };

        $this->audit->record($request, 'outbound.bulk_'.$input['action'], 'outbound_operations', null, null, $summary + ['selected' => count($ids)]);

        return back()->with('success', $message);
    }

    public function hideSuperseded(Request $request): RedirectResponse
    {
        $changed = $this->bulk->acknowledgeSuperseded($this->actor($request));

        $this->audit->record($request, 'outbound.hide_superseded', 'outbound_operations', null, null, ['changed' => $changed]);

        return back()->with('success', $changed === 0
            ? 'Không có lệnh cũ nào cần ẩn.'
            : "Đã ẩn {$changed} lệnh cũ đã có lệnh mới hơn cùng loại.");
    }

    /**
     * @param  array<string, int|bool>  $result
     * @return array{0: array<string, int|bool>, 1: string}
     */
    private function summarise(array $result, string $template, string $countKey = 'changed'): array
    {
        $message = sprintf($template, $result[$countKey]);
        if (isset($result['skipped']) && $result['skipped'] > 0) {
            $message .= " Bỏ qua {$result['skipped']} dòng không còn phù hợp.";
        }
        if (! empty($result['capped'])) {
            $message .= ' Còn lại chưa chạy do giới hạn mỗi lần.';
        }

        return [$result, $message];
    }

    private function actor(Request $request): string
    {
        return (string) $request->session()->get('admin_username', 'unknown');
    }

    public function stopOperation(
Request $request, string $operationId): RedirectResponse|JsonResponse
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

        return $this->actionResult($request, true, 'Đã dừng lệnh "'.AdminLabels::operation($operation->operation_type).'" của ticket '.$operation->ticket_id.'. Lệnh nằm trong danh sách thất bại, có thể chạy lại.');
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

        return $this->actionResult($request, true, "Đã xếp lịch đồng bộ lại ticket {$ticketId}.");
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

        return $this->actionResult($request, true, 'Đã xếp lịch chạy lại lệnh "'.AdminLabels::operation($operation->operation_type).'" cho ticket '.$operation->ticket_id.'.');
    }
}
