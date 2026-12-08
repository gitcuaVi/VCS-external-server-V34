<?php

namespace App\Support;

/**
 * One place for the Vietnamese names the admin pages show for internal codes
 * (operation types, event types, states), so every page says the same thing.
 * An unknown code is shown as it is, never hidden.
 */
final class AdminLabels
{
    public const OPERATION_TYPES = [
        'sync_sla' => 'Đồng bộ SLA',
        'sync_priority_due' => 'Đồng bộ hạn xử lý theo mức ưu tiên',
        'change_due_date' => 'Đổi hạn xử lý',
        'change_group' => 'Đổi nhóm xử lý',
        'add_tag' => 'Gắn thẻ ticket',
        'reopen_ticket' => 'Mở lại ticket',
        'create_followup_ticket' => 'Tạo ticket mới',
    ];

    public const OPERATION_STATES = [
        'failed' => 'Thất bại (chưa xử lý)',
        'retrying' => 'Đang chờ thử lại',
        'ready' => 'Chờ gửi',
        'dispatched' => 'Đã giao xử lý',
        'processing' => 'Đang xử lý',
        'completed' => 'Hoàn tất',
        'superseded' => 'Đã thay thế',
        'acknowledged' => 'Đã xử lý (ẩn)',
    ];

    public const EVENT_TYPES = [
        'ticket_created' => 'Tạo ticket',
        'status_changed' => 'Đổi trạng thái',
        'priority_changed' => 'Đổi mức ưu tiên',
        'group_changed' => 'Đổi nhóm xử lý',
        'agent_replied' => 'Agent phản hồi',
        'requester_replied' => 'Khách hàng phản hồi',
        'due_date_changed' => 'Đổi hạn xử lý',
        'ticket_reopened' => 'Mở lại ticket',
    ];

    public const EVENT_STATES = [
        'pending' => 'Chờ xử lý',
        'queued' => 'Trong hàng đợi',
        'processing' => 'Đang tính',
        'processed' => 'Đã xử lý',
        'failed' => 'Lỗi',
    ];

    public const QUEUE_STATES = [
        'ready' => 'Sẵn sàng',
        'blocked' => 'Bị chặn',
        'dispatched' => 'Đã giao xử lý',
        'processing' => 'Đang xử lý',
        'completed' => 'Hoàn tất',
        'replay' => 'Tái xử lý (replay)',
    ];

    /** Short names for badges. */
    public const ERROR_KINDS = [
        'permanent' => 'Cố định',
        'transient' => 'Tạm thời',
        'unknown' => 'Chưa rõ',
    ];

    /** Longer names for the filter list. */
    public const ERROR_KIND_FILTER = [
        'permanent' => 'Cố định (không tự hết)',
        'transient' => 'Tạm thời (tự thử lại)',
        'unknown' => 'Chưa phân loại',
    ];

    public static function operation(?string $code): string
    {
        return self::OPERATION_TYPES[(string) $code] ?? (string) $code;
    }

    public static function operationState(?string $code): string
    {
        return self::OPERATION_STATES[(string) $code] ?? (string) $code;
    }

    public static function event(?string $code): string
    {
        return self::EVENT_TYPES[(string) $code] ?? (string) $code;
    }

    public static function eventState(?string $code): string
    {
        return self::EVENT_STATES[(string) $code] ?? (string) $code;
    }

    public static function queueState(?string $code): string
    {
        return self::QUEUE_STATES[(string) $code] ?? (string) $code;
    }

    /** "Đồng bộ SLA (sync_sla)": the name for people, the code for whoever traces it in logs. */
    public static function operationWithCode(?string $code): string
    {
        $label = self::operation($code);

        return $label === (string) $code ? $label : "{$label} ({$code})";
    }

    public static function eventWithCode(?string $code): string
    {
        $label = self::event($code);

        return $label === (string) $code ? $label : "{$label} ({$code})";
    }
}
