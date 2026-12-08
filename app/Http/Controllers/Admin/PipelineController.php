<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FreshdeskOutboundOperation;
use App\Models\TicketEvent;
use App\Models\TicketSyncSuspension;
use App\Services\Queue\OutboundRetryService;
use App\Services\Queue\TicketUnblockService;
use Illuminate\Contracts\View\View;

/**
 * Rows behind the dashboard's "Tính toán SLA" and "Cập nhật lên Freshdesk" popups.
 * Returns an HTML fragment; the buttons inside post to the existing admin actions.
 */
class PipelineController extends Controller
{
    private const LIMIT = 50;

    public const LOGIC_TABS = ['pending', 'queued', 'processing', 'blocked'];

    public const OUTBOUND_TABS = ['waiting', 'retrying', 'running', 'failed', 'suspended', 'completed'];

    public function __construct(
        private readonly TicketUnblockService $unblocker,
        private readonly OutboundRetryService $retry,
    ) {}

    public function rows(string $step, string $tab): View
    {
        return $step === 'logic' ? $this->logicRows($tab) : $this->outboundRows($tab);
    }

    private function logicRows(string $tab): View
    {
        if ($tab === 'blocked') {
            $items = $this->unblocker->blockedTickets(null, self::LIMIT);

            return view('admin.partials.pipeline_rows', [
                'step' => 'logic',
                'tab' => $tab,
                'items' => $items->items(),
                'total' => $items->total(),
                'retryableIds' => [],
            ]);
        }

        $query = TicketEvent::query()->where('status', $tab);
        $total = (clone $query)->count();

        return view('admin.partials.pipeline_rows', [
            'step' => 'logic',
            'tab' => $tab,
            'items' => $query->orderBy('received_at')->limit(self::LIMIT)->get(),
            'total' => $total,
            'retryableIds' => [],
        ]);
    }

    private function outboundRows(string $tab): View
    {
        if ($tab === 'suspended') {
            $suspensions = TicketSyncSuspension::query()->orderByDesc('suspended_at');

            return view('admin.partials.pipeline_rows', [
                'step' => 'outbound',
                'tab' => $tab,
                'items' => (clone $suspensions)->limit(self::LIMIT)->get(),
                'total' => $suspensions->count(),
                'retryableIds' => [],
            ]);
        }

        $query = FreshdeskOutboundOperation::query()->select([
            'operation_id', 'ticket_id', 'operation_type', 'state', 'last_error',
            'attempt_count', 'available_at', 'created_at', 'updated_at', 'payload', 'remote_id',
        ]);

        $query = match ($tab) {
            'waiting' => $query->where('state', 'ready')->whereNull('last_error')->orderBy('available_at'),
            'retrying' => $query->where('state', 'ready')->whereNotNull('last_error')->orderBy('available_at'),
            'running' => $query->whereIn('state', ['dispatched', 'processing'])->orderByDesc('updated_at'),
            'completed' => $query->where('state', 'completed')
                ->where('completed_at', '>=', now()->subDay())
                ->orderByDesc('completed_at'),
            default => $query->where('state', 'failed')->orderByDesc('updated_at'),
        };

        $total = (clone $query)->reorder()->count();
        $items = $query->limit(self::LIMIT)->get();

        return view('admin.partials.pipeline_rows', [
            'step' => 'outbound',
            'tab' => $tab,
            'items' => $items,
            'total' => $total,
            'retryableIds' => $this->retry->retryableCommandIds($items),
        ]);
    }
}
