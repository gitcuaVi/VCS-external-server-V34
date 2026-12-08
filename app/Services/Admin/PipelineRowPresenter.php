<?php

namespace App\Services\Admin;

use App\Models\FreshdeskOutboundOperation;
use App\Models\TicketEvent;
use App\Models\TicketSyncSuspension;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Turns queue rows into the plain arrays the dashboard popups draw: one card in
 * the list, one detail panel, and the actions the viewer may run on it.
 */
class PipelineRowPresenter
{
    /** Longest payload shown in the detail panel. */
    private const PAYLOAD_LIMIT = 3000;

    /** @return array<string, mixed> */
    public function event(TicketEvent $event): array
    {
        $detail = [
            'Ticket' => $event->ticket_id,
            'Loại event' => $event->event_type,
            'Trạng thái' => $event->status,
            'Lần thử' => $event->attempt_count,
            'Nhận lúc' => $this->time($event->received_at),
            'Thời điểm event' => $this->time($event->event_timestamp),
        ];

        return [
            'key' => 'event-'.$event->getKey(),
            'ticket_id' => (int) $event->ticket_id,
            'title' => (string) $event->event_type,
            'subtitle' => 'Nhận lúc '.$this->time($event->received_at),
            'badge' => $this->badge($event->status, 'slate'),
            'detail' => $this->detail($detail, $event->last_error),
            'actions' => [],
        ];
    }

    /**
     * @param  object  $row  one row of TicketUnblockService::blockedTickets()
     * @return array<string, mixed>
     */
    public function blockedTicket(object $row): array
    {
        $detail = [
            'Ticket' => $row->ticket_id,
            'Event lỗi' => $row->failed_count,
            'Event đầu tiên' => $row->first_event_type,
            'Hàng đợi' => $row->replay_locked ? 'replay' : ($row->outbox_state ?? '—'),
            'Bị chặn từ' => $this->time($row->first_event_at),
        ];

        $actions = [];
        if (! $row->replay_locked) {
            $actions[] = [
                'label' => 'Thử lại',
                'icon' => 'fa-rotate-right',
                'tone' => 'amber',
                'url' => route('admin.blocked.unblock', $row->ticket_id),
                'confirm' => "Thử lại ticket {$row->ticket_id}? {$row->failed_count} event lỗi sẽ được tính lại. Hãy chắc chắn đã sửa nguyên nhân lỗi.",
            ];
        }

        return [
            'key' => 'blocked-'.$row->ticket_id,
            'ticket_id' => (int) $row->ticket_id,
            'title' => $row->failed_count.' event lỗi',
            'subtitle' => Str::limit((string) $row->last_error, 70),
            'badge' => $row->replay_locked ? $this->badge('replay', 'violet') : $this->badge('bị chặn', 'rose'),
            'detail' => $this->detail($detail, $row->last_error),
            'actions' => $actions,
            'note' => $row->replay_locked ? 'Ticket đang ở chế độ replay, cần đội phát triển xử lý.' : null,
        ];
    }

    /**
     * @param  array<string, true>  $retryableIds  see OutboundRetryService::retryableCommandIds()
     * @return array<string, mixed>
     */
    public function operation(FreshdeskOutboundOperation $operation, array $retryableIds): array
    {
        $retrying = $operation->state === 'ready' && $operation->last_error !== null;
        $detail = [
            'Ticket' => $operation->ticket_id,
            'Loại lệnh' => $operation->operation_type,
            'Trạng thái' => $this->operationState($operation, $retrying)['label'],
            'Lần thử' => $operation->attempt_count,
            'Thử tiếp lúc' => $retrying ? $this->time($operation->available_at) : null,
            'Tạo lúc' => $this->time($operation->created_at),
            'Cập nhật' => $this->time($operation->updated_at),
            'Mã bản ghi Freshdesk' => $operation->remote_id,
        ];

        $state = $this->operationState($operation, $retrying);

        return [
            'key' => 'op-'.$operation->operation_id,
            'ticket_id' => (int) $operation->ticket_id,
            'title' => (string) $operation->operation_type,
            'subtitle' => $retrying
                ? 'Lần '.$operation->attempt_count.' · thử tiếp '.$this->time($operation->available_at)
                : 'Cập nhật '.$this->time($operation->updated_at),
            'badge' => $this->badge($state['label'], $state['tone']),
            'detail' => $this->detail($detail, $operation->last_error, $operation->payload),
            'actions' => $this->operationActions($operation, $retryableIds),
        ];
    }

    /** @return array<string, mixed> */
    public function suspension(TicketSyncSuspension $suspension): array
    {
        $detail = [
            'Ticket' => $suspension->ticket_id,
            'Mã Freshdesk' => $suspension->http_status,
            'Bởi' => $suspension->suspended_by,
            'Từ lúc' => $this->time($suspension->suspended_at),
        ];

        return [
            'key' => 'suspended-'.$suspension->ticket_id,
            'ticket_id' => (int) $suspension->ticket_id,
            'title' => 'Ngừng đồng bộ',
            'subtitle' => Str::limit((string) $suspension->reason, 70),
            'badge' => $this->badge('ngừng', 'amber'),
            'detail' => $this->detail($detail, $suspension->reason),
            'actions' => [[
                'label' => 'Bật lại',
                'icon' => 'fa-play',
                'tone' => 'emerald',
                'url' => route('admin.suspended.resume', $suspension->ticket_id),
                'confirm' => "Bật lại đồng bộ ticket {$suspension->ticket_id}? Hệ thống sẽ gửi một lần sync SLA.",
            ]],
        ];
    }

    /**
     * @param  array<string, true>  $retryableIds
     * @return list<array<string, string>>
     */
    private function operationActions(FreshdeskOutboundOperation $operation, array $retryableIds): array
    {
        if ($operation->state === 'ready') {
            return [[
                'label' => 'Dừng',
                'icon' => 'fa-stop',
                'tone' => 'rose',
                'url' => route('admin.outbound.stop', $operation->operation_id),
                'confirm' => "Dừng {$operation->operation_type} của ticket {$operation->ticket_id}? Lệnh sẽ chuyển sang Failed và có thể chạy lại.",
            ]];
        }

        if ($operation->state !== 'failed') {
            return [];
        }

        if ($operation->operation_type === 'sync_sla') {
            return [[
                'label' => 'Sync lại ticket',
                'icon' => 'fa-rotate',
                'tone' => 'sky',
                'url' => route('admin.outbound.resync', $operation->ticket_id),
                'confirm' => "Sync lại ticket {$operation->ticket_id} lên Freshdesk?",
            ]];
        }

        if (isset($retryableIds[$operation->operation_id])) {
            return [[
                'label' => 'Chạy lại',
                'icon' => 'fa-play',
                'tone' => 'amber',
                'url' => route('admin.outbound.retry', $operation->operation_id),
                'confirm' => "Chạy lại {$operation->operation_type} cho ticket {$operation->ticket_id}?",
            ]];
        }

        return [];
    }

    /** @return array{label: string, tone: string} */
    private function operationState(FreshdeskOutboundOperation $operation, bool $retrying): array
    {
        return match (true) {
            $operation->state === 'failed' => ['label' => 'Failed', 'tone' => 'rose'],
            $operation->state === 'completed' => ['label' => 'Hoàn tất', 'tone' => 'emerald'],
            $retrying => ['label' => 'Đang retry', 'tone' => 'amber'],
            $operation->state === 'ready' => ['label' => 'Chờ gửi', 'tone' => 'slate'],
            default => ['label' => 'Đang xử lý', 'tone' => 'sky'],
        };
    }

    /** @return array{label: string, tone: string} */
    private function badge(string $label, string $tone): array
    {
        return ['label' => $label, 'tone' => $tone];
    }

    /**
     * Plain-text detail panel: "label: value" lines, then the error, then the payload.
     *
     * @param  array<string, mixed>  $fields
     */
    private function detail(array $fields, ?string $error, ?array $payload = null): string
    {
        $lines = [];
        foreach ($fields as $label => $value) {
            if ($value !== null && $value !== '') {
                $lines[] = "{$label}: {$value}";
            }
        }

        if ($error !== null && $error !== '') {
            $lines[] = '';
            $lines[] = 'Lỗi:';
            $lines[] = $error;
        }

        if ($payload) {
            $lines[] = '';
            $lines[] = 'Payload:';
            $lines[] = Str::limit(
                (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
                self::PAYLOAD_LIMIT
            );
        }

        return implode("\n", $lines);
    }

    private function time(mixed $value): string
    {
        if (! $value) {
            return '—';
        }

        return Carbon::parse($value, config('app.timezone'))
            ->timezone(config('app.display_timezone'))
            ->format('H:i d/m/Y');
    }
}
