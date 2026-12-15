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

        $rawTicketId = trim((string) $request->query('ticket_id', ''));
        $ticketId = preg_match('/^\d{1,18}$/', $rawTicketId) === 1 ? (int) $rawTicketId : null;

        // Every list pages with ?page=N (the paginators read it from this request).
        [$items, $page, $moreUrl] = $step === 'logic'
            ? $this->logicRows($tab, $canAct, $ticketId)
            : $this->outboundRows($tab, $canAct, $ticketId);

        $ticketCounts = $ticketId !== null
            ? ($step === 'logic' ? $this->logicTicketCounts($ticketId) : $this->outboundTicketCounts($ticketId))
            : null;

        return response()->json([
            'items' => $items,
            'shown' => count($items),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'more_url' => $canAct ? $moreUrl : null,
            'can_act' => $canAct,
            'ticket_id' => $ticketId !== null ? (string) $ticketId : null,
            'ticket_counts' => $ticketCounts,
            'tab_actions' => $ticketId === null && $canAct && $step === 'outbound' && $tab === 'failed' && $page->total() > 0 ? [[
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
    private function logicRows(string $tab, bool $canAct, ?int $ticketId): array
    {
        $moreUrl = route('admin.blocked.index', array_filter(['ticket_id' => $ticketId]));

        if ($tab === 'blocked') {
            $blocked = $this->unblocker->blockedTickets($ticketId, self::LIMIT);

            return [
                array_map(fn (object $row): array => $this->presenter->blockedTicket($row, $canAct), $blocked->items()),
                $blocked,
                $moreUrl,
            ];
        }

        $events = TicketEvent::query()
            ->where('status', $tab)
            ->when($ticketId !== null, fn ($query) => $query->where('ticket_id', $ticketId))
            ->orderBy('received_at')
            ->paginate(self::LIMIT);

        return [
            collect($events->items())->map(fn (TicketEvent $event): array => $this->presenter->event($event))->all(),
            $events,
            $moreUrl,
        ];
    }

    /** @return array{0: list<array<string, mixed>>, 1: LengthAwarePaginator, 2: string} */
    private function outboundRows(string $tab, bool $canAct, ?int $ticketId): array
    {
        if ($tab === 'suspended') {
            $suspensions = TicketSyncSuspension::query()
                ->when($ticketId !== null, fn ($query) => $query->where('ticket_id', $ticketId))
                ->orderByDesc('suspended_at')
                ->paginate(self::LIMIT);

            return [
                collect($suspensions->items())
                    ->map(fn (TicketSyncSuspension $row): array => $this->presenter->suspension($row, $canAct))->all(),
                $suspensions,
                route('admin.suspended.index', array_filter(['ticket_id' => $ticketId])),
            ];
        }

        $query = FreshdeskOutboundOperation::query()
            ->when($ticketId !== null, fn ($q) => $q->where('ticket_id', $ticketId));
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
            route('admin.outbound.index', array_filter(['state' => $state, 'ticket_id' => $ticketId])),
        ];
    }

    /** @return array<string, int> */
    private function logicTicketCounts(int $ticketId): array
    {
        $byStatus = TicketEvent::query()
            ->where('ticket_id', $ticketId)
            ->whereIn('status', [
                TicketEvent::STATUS_PENDING,
                TicketEvent::STATUS_QUEUED,
                TicketEvent::STATUS_PROCESSING,
            ])
            ->selectRaw('status, COUNT(*) AS aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $isBlocked = TicketEvent::query()
            ->where('ticket_id', $ticketId)
            ->where('status', TicketEvent::STATUS_FAILED)
            ->exists();

        return [
            'pending' => (int) ($byStatus[TicketEvent::STATUS_PENDING] ?? 0),
            'queued' => (int) ($byStatus[TicketEvent::STATUS_QUEUED] ?? 0),
            'processing' => (int) ($byStatus[TicketEvent::STATUS_PROCESSING] ?? 0),
            'blocked' => $isBlocked ? 1 : 0,
        ];
    }

    /** @return array<string, int> */
    private function outboundTicketCounts(int $ticketId): array
    {
        $base = fn () => FreshdeskOutboundOperation::query()->where('ticket_id', $ticketId);

        return [
            'waiting' => $base()->where('state', 'ready')->whereNull('last_error')->count(),
            'retrying' => $base()->where('state', 'ready')->whereNotNull('last_error')->count(),
            'running' => $base()->whereIn('state', ['dispatched', 'processing'])->count(),
            'failed' => $base()->openFailed()->count(),
            'suspended' => TicketSyncSuspension::query()->where('ticket_id', $ticketId)->count(),
            'completed' => $base()->where('state', 'completed')->where('completed_at', '>=', now()->subDay())->count(),
        ];
    }
}