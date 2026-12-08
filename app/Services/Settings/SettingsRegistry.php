<?php

namespace App\Services\Settings;

/**
 * The only settings an admin may change from the UI. Anything not listed here
 * (API keys, passwords, hosts) stays in .env and is never shown or stored.
 *
 * The key is the config path, so runtime overrides replace the exact value
 * the rest of the code already reads with config().
 */
final class SettingsRegistry
{
    public const TYPE_INT = 'int';

    public const TYPE_BOOL = 'bool';

    public const TYPE_NULLABLE_INT = 'nullable_int';

    /** @return array<string, array<string, mixed>> */
    public static function definitions(): array
    {
        return [
            'freshdesk.outbound_retry.window_hours' => [
                'group' => 'Thử lại khi gửi lệnh lên Freshdesk',
                'label' => 'Thời gian thử lại tối đa (giờ)',
                'help' => 'Lỗi tạm thời (mạng, 5xx, 429) được thử lại trong khoảng này, sau đó lệnh chuyển sang thất bại. Lỗi cố định (400, 404, 405...) luôn thất bại ngay, không thử lại.',
                'type' => self::TYPE_INT,
                'min' => 1,
                'max' => 48,
                'unit' => 'giờ',
            ],
            'freshdesk.outbound_retry.max_delay_seconds' => [
                'group' => 'Thử lại khi gửi lệnh lên Freshdesk',
                'label' => 'Thời gian chờ tối đa giữa 2 lần thử (giây)',
                'help' => 'Chờ tăng dần 30s, 60s, 120s... và dừng ở mức này.',
                'type' => self::TYPE_INT,
                'min' => 30,
                'max' => 3600,
                'unit' => 'giây',
            ],
            'freshdesk.api_rate_limit.max_requests' => [
                'group' => 'Giới hạn gọi Freshdesk',
                'label' => 'Số yêu cầu tối đa mỗi phút',
                'help' => 'Hạn mức chung cho mọi lệnh gửi lên Freshdesk. Đặt không vượt hạn mức của gói Freshdesk.',
                'type' => self::TYPE_INT,
                'min' => 1,
                'max' => 200,
                'unit' => 'request/phút',
            ],
            'freshdesk.reopen_lifecycle_enabled' => [
                'group' => 'Tính năng Release 2',
                'label' => 'Bật tự động mở lại ticket',
                'help' => 'Bật: khách reply ticket đã đóng thì mở lại hoặc tạo ticket mới. Tắt: về hành vi Release 1.',
                'type' => self::TYPE_BOOL,
            ],
            'freshdesk.reopen_threshold_minutes' => [
                'group' => 'Tính năng Release 2',
                'label' => 'Thời hạn mở lại ticket (phút)',
                'help' => 'Trong thời hạn: mở lại ticket cũ. Quá thời hạn: ticket cũ giữ nguyên, mỗi reply tạo ticket mới. 10080 = 7 ngày.',
                'type' => self::TYPE_INT,
                'min' => 1,
                'max' => 525600,
                'unit' => 'phút',
            ],
            'freshdesk.reopen_group_id' => [
                'group' => 'Tính năng Release 2',
                'label' => 'Nhóm xử lý cho ticket mở lại / ticket mới',
                'help' => 'ID group Freshdesk. Để trống: dùng group mặc định (is_default_assignment) đang active.',
                'type' => self::TYPE_NULLABLE_INT,
                'min' => 1,
                'max' => 999999999999,
            ],
            'freshdesk.priority_extra_time_enabled' => [
                'group' => 'Tính năng Release 2',
                'label' => 'Bật cộng giờ khi đổi mức ưu tiên',
                'help' => 'Chạy migration 2026_11_29_000001 trước khi bật, nếu không sự kiện sẽ lỗi và ticket bị chặn.',
                'type' => self::TYPE_BOOL,
            ],
            'services.rocketchat.queue_congestion_threshold' => [
                'group' => 'Cảnh báo Rocket.Chat',
                'label' => 'Ngưỡng cảnh báo nghẽn hàng đợi',
                'help' => 'Tổng job chờ của 3 hàng đợi vượt số này thì gửi cảnh báo.',
                'type' => self::TYPE_INT,
                'min' => 1,
                'max' => 100000,
                'unit' => 'job',
            ],
            'services.rocketchat.queue_monitor_enabled' => [
                'group' => 'Cảnh báo Rocket.Chat',
                'label' => 'Bật cảnh báo nghẽn hàng đợi',
                'help' => 'Tắt khi cần dừng cảnh báo tạm thời (ví dụ lúc bảo trì).',
                'type' => self::TYPE_BOOL,
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    public static function find(string $key): ?array
    {
        return self::definitions()[$key] ?? null;
    }

    /**
     * Turn raw form input into the typed value, or throw with a Vietnamese message.
     */
    public static function cast(string $key, mixed $raw): int|bool|null
    {
        $definition = self::find($key);
        if ($definition === null) {
            throw new \InvalidArgumentException("Cấu hình không được phép chỉnh: {$key}");
        }

        $label = $definition['label'];

        if ($definition['type'] === self::TYPE_BOOL) {
            $value = filter_var($raw, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($value === null) {
                throw new \InvalidArgumentException("{$label}: giá trị bật/tắt không hợp lệ.");
            }

            return $value;
        }

        if ($definition['type'] === self::TYPE_NULLABLE_INT && ($raw === null || trim((string) $raw) === '')) {
            return null;
        }

        if (! is_numeric($raw) || (string) (int) $raw !== trim((string) $raw)) {
            throw new \InvalidArgumentException("{$label}: phải là số nguyên.");
        }

        $value = (int) $raw;
        if ($value < $definition['min'] || $value > $definition['max']) {
            throw new \InvalidArgumentException(
                "{$label}: phải từ {$definition['min']} đến {$definition['max']}."
            );
        }

        return $value;
    }
}
