<?php

namespace App\Services\Admin;

use App\Models\FreshdeskOutboundOperation;
use App\Models\TicketEvent;
use App\Models\TicketSyncSuspension;
use App\Services\Queue\OutboundRetryService;
use App\Support\AdminLabels;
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
            'Loại sự kiện' => AdminLabels::event($event->event_type),
            'Trạng thái' => AdminLabels::eventState($event->status),
            'Lần thử' => $event->attempt_count,
            'Nhận lúc' => $this->time($event->received_at),
            'Thời điểm sự kiện' => $this->time($event->event_timestamp),
        ];

        $isFailed = $event->status === TicketEvent::STATUS_FAILED;

        return [
            'key' => 'event-'.$event->getKey(),
            'ticket_id' => (int) $event->ticket_id,
            'title' => AdminLabels::event($event->event_type),
            'subtitle' => $isFailed && $event->last_error
                ? Str::limit((string) $event->last_error, 70)
                : 'Nhận lúc '.$this->time($event->received_at),
            'badge' => $this->badge(AdminLabels::eventState($event->status), $isFailed ? 'rose' : 'slate'),
            'detail' => $this->detail($detail, $event->last_error),
            'actions' => [],
        ];
    }

    /**
     * @param  object  $row  one row of TicketUnblockService::blockedTickets()
     * @return array<string, mixed>
     */
    public function blockedTicket(object $row, bool $canAct = true): array
    {
        $detail = [
            'Ticket' => $row->ticket_id,
            'Sự kiện lỗi' => $row->failed_count,
            'Sự kiện lỗi đầu tiên' => AdminLabels::event($row->first_event_type),
            'Hàng đợi' => $row->replay_locked ? AdminLabels::queueState('replay') : ($row->outbox_state ? AdminLabels::queueState($row->outbox_state) : '—'),
            'Bị chặn từ' => $this->time($row->first_event_at),
        ];

        $actions = [];
        if ($canAct && ! $row->replay_locked) {
            $actions[] = [
                'label' => 'Gỡ chặn',
                'icon' => 'fa-lock-open',
                'tone' => 'amber',
                'url' => route('admin.blocked.unblock', $row->ticket_id),
                'confirm' => "Gỡ chặn ticket {$row->ticket_id}? {$row->failed_count} sự kiện lỗi sẽ được tính lại. Hãy chắc chắn đã sửa nguyên nhân lỗi.",
            ];
        }

        return [
            'key' => 'blocked-'.$row->ticket_id,
            'ticket_id' => (int) $row->ticket_id,
            'title' => $row->failed_count.' sự kiện lỗi',
            'subtitle' => Str::limit((string) $row->last_error, 70),
            'badge' => $row->replay_locked ? $this->badge('Tái xử lý', 'violet') : $this->badge('Bị chặn', 'rose'),
            'detail' => $this->detail($detail, $row->last_error),
            'actions' => $actions,
            'note' => $row->replay_locked ? 'Ticket đang ở chế độ replay, cần đội phát triển xử lý.' : null,
        ];
    }

    /**
     * @param  array<string, true>  $retryableIds  see OutboundRetryService::retryableCommandIds()
     * @return array<string, mixed>
     */
    public function operation(FreshdeskOutboundOperation $operation, array $retryableIds, array $suspendedTickets = [], bool $canAct = true): array
    {
        // A finished operation is history: the ticket's suspension changes nothing about it.
        $suspended = isset($suspendedTickets[(int) $operation->ticket_id]) && $operation->state !== 'completed';
        $retrying = $operation->state === 'ready' && $operation->last_error !== null;
        $detail = [
            'Ticket' => $operation->ticket_id,
            'Loại lệnh' => AdminLabels::operation($operation->operation_type),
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
            'title' => AdminLabels::operation($operation->operation_type),
            'subtitle' => $retrying
                ? 'Lần '.$operation->attempt_count.' · thử tiếp '.$this->time($operation->available_at)
                : 'Cập nhật '.$this->time($operation->updated_at),
            'badge' => $this->badge($state['label'], $state['tone']),
            'detail' => $this->detail($detail, $operation->last_error, $canAct ? $operation->payload : null),
            'actions' => match (true) {
                ! $canAct => [],
                $suspended => [$this->resumeAction((int) $operation->ticket_id)],
                default => $this->operationActions($operation, $retryableIds),
            },
            'note' => $this->operationNote($operation, $retryableIds, $suspended, $canAct),
        ];
    }

    /**
     * Why a row has no re-run button, so the missing button is never a mystery.
     *
     * @param  array<string, true>  $retryableIds
     */
    private function operationNote(FreshdeskOutboundOperation $operation, array $retryableIds, bool $suspended, bool $canAct): ?string
    {
        if ($suspended) {
            return 'Ticket đang ngừng đồng bộ nên mọi lệnh gửi lên Freshdesk bị bỏ qua.'
                .($canAct ? ' Bật lại đồng bộ để gửi.' : '');
        }

        if (! $canAct) {
            return null;
        }

        if ($operation->state === 'failed'
            && in_array($operation->operation_type, OutboundRetryService::RETRYABLE_COMMANDS, true)
            && ! isset($retryableIds[$operation->operation_id])) {
            return 'Ticket đã có lệnh cùng loại mới hơn, nên không chạy lại lệnh cũ này để khỏi ghi đè giá trị mới.';
        }

        return null;
    }

    /** @return array<string, string> */
    private function resumeAction(int $ticketId): array
    {
        return [
            'label' => 'Bật lại đồng bộ',
            'icon' => 'fa-play',
            'tone' => 'emerald',
            'url' => route('admin.suspended.resume', $ticketId),
            'confirm' => "Bật lại đồng bộ ticket {$ticketId}? Hệ thống sẽ gửi một lần sync SLA.",
        ];
    }

    /** @return array<string, mixed> */
    private function suspendAction(int $ticketId): array
    {
        return [
            'label' => 'Ngừng đồng bộ ticket',
            'icon' => 'fa-ban',
            'tone' => 'slate',
            'url' => route('admin.suspended.store'),
            'fields' => ['ticket_id' => $ticketId, 'reason' => 'Dừng từ popup Vận hành'],
            'confirm' => "Ngừng đồng bộ ticket {$ticketId}? Mọi lệnh gửi Freshdesk của ticket này sẽ bị bỏ qua cho tới khi bật lại.",
        ];
    }

    /** @return array<string, mixed> */
    public function suspension(TicketSyncSuspension $suspension, bool $canAct = true): array
    {
        $detail = [
            'Ticket' => $suspension->ticket_id,
            'Mã phản hồi' => $suspension->http_status,
            'Người thực hiện' => $suspension->suspended_by,
            'Từ lúc' => $this->time($suspension->suspended_at),
        ];

        return [
            'key' => 'suspended-'.$suspension->ticket_id,
            'ticket_id' => (int) $suspension->ticket_id,
            'title' => 'Ngừng đồng bộ',
            'subtitle' => Str::limit((string) $suspension->reason, 70),
            'badge' => $this->badge('Ngừng', 'amber'),
            'detail' => $this->detail($detail, $suspension->reason),
            'actions' => $canAct ? [[
                'label' => 'Bật lại',
                'icon' => 'fa-play',
                'tone' => 'emerald',
                'url' => route('admin.suspended.resume', $suspension->ticket_id),
                'confirm' => "Bật lại đồng bộ ticket {$suspension->ticket_id}? Hệ thống sẽ gửi một lần sync SLA.",
            ]] : [],
        ];
    }

    /**
     * @param  array<string, true>  $retryableIds
     * @return list<array<string, string>>
     */
    private function operationActions(FreshdeskOutboundOperation $operation, array $retryableIds): array
    {
        $actions = [];

        if ($operation->state === 'ready') {
            $actions[] = [
                'label' => 'Dừng',
                'icon' => 'fa-stop',
                'tone' => 'rose',
                'url' => route('admin.outbound.stop', $operation->operation_id),
                'confirm' => 'Dừng lệnh "'.AdminLabels::operation($operation->operation_type).'" của ticket '.$operation->ticket_id.'? Lệnh sẽ chuyển sang trạng thái thất bại và có thể chạy lại.',
            ];
        }

        if ($operation->state === 'failed' && $operation->operation_type === 'sync_sla') {
            $actions[] = [
                'label' => 'Đồng bộ lại ticket',
                'icon' => 'fa-rotate',
                'tone' => 'sky',
                'url' => route('admin.outbound.resync', $operation->ticket_id),
                'confirm' => "Đồng bộ lại ticket {$operation->ticket_id} lên Freshdesk?",
            ];
        } elseif ($operation->state === 'failed' && isset($retryableIds[$operation->operation_id])) {
            $actions[] = [
                'label' => 'Chạy lại',
                'icon' => 'fa-play',
                'tone' => 'amber',
                'url' => route('admin.outbound.retry', $operation->operation_id),
                'confirm' => 'Chạy lại lệnh "'.AdminLabels::operation($operation->operation_type).'" cho ticket '.$operation->ticket_id.'?',
            ];
        }

        if ($operation->state === 'failed') {
            $actions[] = [
                'label' => 'Đã xử lý',
                'icon' => 'fa-check',
                'tone' => 'emerald',
                'url' => route('admin.outbound.ack', $operation->operation_id),
            ];
        }

        if ($operation->state !== 'completed') {
            $actions[] = $this->suspendAction((int) $operation->ticket_id);
        }

        return $actions;
    }

    /** @return array{label: string, tone: string} */
    private function operationState(FreshdeskOutboundOperation $operation, bool $retrying): array
    {
        return match (true) {
            $operation->state === 'failed' => ['label' => 'Thất bại', 'tone' => 'rose'],
            $operation->state === 'completed' => ['label' => 'Hoàn tất', 'tone' => 'emerald'],
            $retrying => ['label' => 'Đang chờ thử lại', 'tone' => 'amber'],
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
