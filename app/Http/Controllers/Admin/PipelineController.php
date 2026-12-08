<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\FreshdeskOutboundOperation;
use App\Models\TicketEvent;
use App\Models\TicketSyncSuspension;
use App\Services\Admin\PipelineRowPresenter;
use App\Services\Queue\OutboundMonitorService;
use App\Services\Queue\OutboundRetryService;
use App\Services\Queue\TicketUnblockService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Rows behind the dashboard's "Tính toán SLA" and "Cập nhật lên Freshdesk" popups.
 *
 * Every signed-in admin may watch. Only super_admin and sla_manager get the action
 * buttons, the payload and the links to the management pages; the routes the
 * buttons post to are guarded by the role middleware as well.
 */
class PipelineController extends Controller
{
    private const LIMIT = 50;

    private const ACTION_ROLES = [AdminUser::ROLE_SUPER_ADMIN, AdminUser::ROLE_SLA_MANAGER];

    public function __construct(
        private readonly TicketUnblockService $unblocker,
        private readonly OutboundRetryService $retry,
        private readonly PipelineRowPresenter $presenter,
    ) {}

    public function rows(Request $request, string $step, string $tab): JsonResponse
    {
        $admin = $request->attributes->get('admin_user');
        $canAct = $admin instanceof AdminUser && $admin->hasAnyRole(self::ACTION_ROLES);

        // Every list pages with ?page=N (the paginators read it from this request).
        [$items, $page, $moreUrl] = $step === 'logic'
            ? $this->logicRows($tab, $canAct)
            : $this->outboundRows($tab, $canAct);

        return response()->json([
            'items' => $items,
            'shown' => count($items),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'more_url' => $canAct ? $moreUrl : null,
            'can_act' => $canAct,
            'tab_actions' => $canAct && $step === 'outbound' && $tab === 'failed' && $page->total() > 0 ? [[
                'label' => 'Chạy lại tất cả',
                'icon' => 'fa-play',
                'tone' => 'amber',
                'url' => route('admin.outbound.retry_all'),
                'confirm' => 'Chạy lại mọi lệnh thất bại (tối đa '.OutboundMonitorService::BULK_RETRY_LIMIT.' ticket mỗi lần)? '
                    .'Lỗi cố định như 400 sẽ lại thất bại nếu chưa sửa nguyên nhân. Ticket ngừng đồng bộ bị bỏ qua.',
            ]] : [],
        ]);
    }

    /** @return array{0: list<array<string, mixed>>, 1: LengthAwarePaginator, 2: string} */
    private function logicRows(string $tab, bool $canAct): array
    {
        if ($tab === 'blocked') {
            $blocked = $this->unblocker->blockedTickets(null, self::LIMIT);

            return [
                array_map(fn (object $row): array => $this->presenter->blockedTicket($row, $canAct), $blocked->items()),
                $blocked,
                route('admin.blocked.index'),
            ];
        }

        $events = TicketEvent::query()->where('status', $tab)->orderBy('received_at')->paginate(self::LIMIT);

        return [
            collect($events->items())->map(fn (TicketEvent $event): array => $this->presenter->event($event))->all(),
            $events,
            route('admin.blocked.index'),
        ];
    }

    /** @return array{0: list<array<string, mixed>>, 1: LengthAwarePaginator, 2: string} */
    private function outboundRows(string $tab, bool $canAct): array
    {
        if ($tab === 'suspended') {
            $suspensions = TicketSyncSuspension::query()->orderByDesc('suspended_at')->paginate(self::LIMIT);

            return [
                collect($suspensions->items())
                    ->map(fn (TicketSyncSuspension $row): array => $this->presenter->suspension($row, $canAct))->all(),
                $suspensions,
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
            default => $query->openFailed()->orderByDesc('updated_at'),
        };

        $page = $query->paginate(self::LIMIT);
        $operations = collect($page->items());
        $retryableIds = $canAct ? $this->retry->retryableCommandIds($operations) : [];
        $suspendedTickets = TicketSyncSuspension::query()
            ->whereIn('ticket_id', $operations->pluck('ticket_id')->unique()->all())
            ->pluck('ticket_id')
            ->mapWithKeys(fn ($ticketId): array => [(int) $ticketId => true])
            ->all();
        $state = ['waiting' => 'ready', 'retrying' => 'retrying', 'running' => 'processing', 'completed' => 'completed'][$tab] ?? 'failed';

        return [
            $operations->map(fn (FreshdeskOutboundOperation $operation): array => $this->presenter->operation($operation, $retryableIds, $suspendedTickets, $canAct))->all(),
            $page,
            route('admin.outbound.index', ['state' => $state]),
        ];
    }
}