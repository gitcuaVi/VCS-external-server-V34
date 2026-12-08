<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FreshdeskOutboundOperation;
use App\Models\TicketEvent;
use App\Models\TicketSyncSuspension;
use App\Services\Admin\PipelineRowPresenter;
use App\Services\Queue\OutboundMonitorService;
use App\Services\Queue\OutboundRetryService;
use App\Services\Queue\TicketUnblockService;
use Illuminate\Http\JsonResponse;

/**
 * Rows behind the dashboard's "Tính toán SLA" and "Cập nhật lên Freshdesk" popups.
 * Answers JSON; the actions listed on each row post to the existing admin routes.
 */
class PipelineController extends Controller
{
    private const LIMIT = 50;

    public function __construct(
        private readonly TicketUnblockService $unblocker,
        private readonly OutboundRetryService $retry,
        private readonly PipelineRowPresenter $presenter,
    ) {}

    public function rows(string $step, string $tab): JsonResponse
    {
        [$items, $total, $moreUrl] = $step === 'logic' ? $this->logicRows($tab) : $this->outboundRows($tab);

        return response()->json([
            'items' => $items,
            'shown' => count($items),
            'total' => $total,
            'more_url' => $moreUrl,
            'tab_actions' => $step === 'outbound' && $tab === 'failed' && $total > 0 ? [[
                'label' => 'Chạy lại tất cả',
                'icon' => 'fa-play',
                'tone' => 'amber',
                'url' => route('admin.outbound.retry_all'),
                'confirm' => 'Chạy lại mọi lệnh failed (tối đa '.OutboundMonitorService::BULK_RETRY_LIMIT.' ticket mỗi lần)? '
                    .'Lỗi vĩnh viễn như 400 sẽ lại failed nếu chưa sửa nguyên nhân. Ticket ngừng đồng bộ bị bỏ qua.',
            ]] : [],
        ]);
    }

    /** @return array{0: list<array<string, mixed>>, 1: int, 2: string} */
    private function logicRows(string $tab): array
    {
        if ($tab === 'blocked') {
            $blocked = $this->unblocker->blockedTickets(null, self::LIMIT);

            return [
                array_map(fn (object $row): array => $this->presenter->blockedTicket($row), $blocked->items()),
                $blocked->total(),
                route('admin.blocked.index'),
            ];
        }

        $query = TicketEvent::query()->where('status', $tab);

        return [
            $query->clone()->orderBy('received_at')->limit(self::LIMIT)->get()
                ->map(fn (TicketEvent $event): array => $this->presenter->event($event))->all(),
            $query->count(),
            route('admin.blocked.index'),
        ];
    }

    /** @return array{0: list<array<string, mixed>>, 1: int, 2: string} */
    private function outboundRows(string $tab): array
    {
        if ($tab === 'suspended') {
            $query = TicketSyncSuspension::query()->orderByDesc('suspended_at');

            return [
                $query->clone()->limit(self::LIMIT)->get()
                    ->map(fn (TicketSyncSuspension $row): array => $this->presenter->suspension($row))->all(),
                $query->count(),
                route('admin.suspended.index'),
            ];
        }

        $query = FreshdeskOutboundOperation::query();
        $query = match ($tab) {
            'waiting' => $query->where('state', 'ready')->whereNull('last_error')->orderBy('available_at'),
            'retrying' => $query->where('state', 'ready')->whereNotNull('last_error')->orderBy('available_at'),
            'running' => $query->whereIn('state', ['dispatched', 'processing'])->orderByDesc('updated_at'),
            'completed' => $query->where('state', 'completed')
                ->where('completed_at', '>=', now()->subDay())
                ->orderByDesc('completed_at'),
            default => $query->where('state', 'failed')->orderByDesc('updated_at'),
        };

        $operations = $query->clone()->limit(self::LIMIT)->get();
        $retryableIds = $this->retry->retryableCommandIds($operations);
        $suspendedTickets = TicketSyncSuspension::query()
            ->whereIn('ticket_id', $operations->pluck('ticket_id')->unique()->all())
            ->pluck('ticket_id')
            ->mapWithKeys(fn ($ticketId): array => [(int) $ticketId => true])
            ->all();
        $state = ['waiting' => 'ready', 'retrying' => 'retrying', 'running' => 'processing', 'completed' => 'completed'][$tab] ?? 'failed';

        return [
            $operations->map(fn (FreshdeskOutboundOperation $operation): array => $this->presenter->operation($operation, $retryableIds, $suspendedTickets))->all(),
            $query->clone()->reorder()->count(),
            route('admin.outbound.index', ['state' => $state]),
        ];
    }
}
