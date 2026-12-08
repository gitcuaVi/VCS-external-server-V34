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
                'group' => 'Retry gửi lệnh lên Freshdesk',
                'label' => 'Thời gian retry tối đa (giờ)',
                'help' => 'Lỗi tạm thời (mạng, 5xx, 429) được thử lại trong khoảng này, sau đó lệnh chuyển "failed". Lỗi vĩnh viễn (400, 404, 405...) luôn failed ngay.',
                'type' => self::TYPE_INT,
                'min' => 1,
                'max' => 48,
                'unit' => 'giờ',
            ],
            'freshdesk.outbound_retry.max_delay_seconds' => [
                'group' => 'Retry gửi lệnh lên Freshdesk',
                'label' => 'Thời gian chờ tối đa giữa 2 lần thử (giây)',
                'help' => 'Chờ tăng dần 30s, 60s, 120s... và dừng ở mức này.',
                'type' => self::TYPE_INT,
                'min' => 30,
                'max' => 3600,
                'unit' => 'giây',
            ],
            'freshdesk_spool.max_attempts' => [
                'group' => 'Retry nhận webhook',
                'label' => 'Số lần thử tối đa',
                'help' => 'Webhook nạp lỗi được thử lại tới số lần này rồi chuyển vào quarantine.',
                'type' => self::TYPE_INT,
                'min' => 3,
                'max' => 100,
                'unit' => 'lần',
            ],
            'freshdesk_spool.max_age_seconds' => [
                'group' => 'Retry nhận webhook',
                'label' => 'Tuổi tối đa của webhook (giây)',
                'help' => 'Quá tuổi này webhook chưa xử lý được sẽ chuyển vào quarantine. 86400 = 24 giờ.',
                'type' => self::TYPE_INT,
                'min' => 600,
                'max' => 172800,
                'unit' => 'giây',
            ],
            'freshdesk.api_rate_limit.max_requests' => [
                'group' => 'Giới hạn gọi Freshdesk',
                'label' => 'Số request tối đa mỗi phút',
                'help' => 'Hạn mức chung cho mọi lệnh gửi lên Freshdesk. Đặt không vượt hạn mức của gói Freshdesk.',
                'type' => self::TYPE_INT,
                'min' => 1,
                'max' => 200,
                'unit' => 'request/phút',
            ],
            'freshdesk.reopen_lifecycle_enabled' => [
                'group' => 'Release 2',
                'label' => 'Bật Reopen Lifecycle',
                'help' => 'Bật: khách reply ticket đã đóng thì mở lại hoặc tạo ticket mới. Tắt: về hành vi Release 1.',
                'type' => self::TYPE_BOOL,
            ],
            'freshdesk.reopen_threshold_minutes' => [
                'group' => 'Release 2',
                'label' => 'Ngưỡng reopen (phút)',
                'help' => 'Trong ngưỡng: mở lại ticket cũ. Quá ngưỡng: ticket cũ giữ nguyên, mỗi reply tạo ticket mới. 10080 = 7 ngày.',
                'type' => self::TYPE_INT,
                'min' => 1,
                'max' => 525600,
                'unit' => 'phút',
            ],
            'freshdesk.reopen_group_id' => [
                'group' => 'Release 2',
                'label' => 'Group cho ticket reopen / ticket mới',
                'help' => 'ID group Freshdesk. Để trống: dùng group mặc định (is_default_assignment) đang active.',
                'type' => self::TYPE_NULLABLE_INT,
                'min' => 1,
                'max' => 999999999999,
            ],
            'freshdesk.priority_extra_time_enabled' => [
                'group' => 'Release 2',
                'label' => 'Bật cộng giờ khi đổi Priority',
                'help' => 'Chạy migration 2026_11_29_000001 trước khi bật, nếu không event sẽ lỗi và ticket bị chặn.',
                'type' => self::TYPE_BOOL,
            ],
            'freshdesk.fail_time_include_priority_extra' => [
                'group' => 'Release 2',
                'label' => 'Tính giờ cộng thêm vào thời gian Fail',
                'help' => 'Bật: thời gian Fail trên ticket đã gồm phần giờ được cộng khi đổi Priority.',
                'type' => self::TYPE_BOOL,
            ],
            'freshdesk.untracked_event_grace_hours' => [
                'group' => 'Nhận webhook',
                'label' => 'Chờ ticket_created tối đa (giờ)',
                'help' => 'Event của ticket chưa có ticket_created được giữ lại chờ trong khoảng này, sau đó bỏ qua như ticket trước go-live.',
                'type' => self::TYPE_INT,
                'min' => 0,
                'max' => 72,
                'unit' => 'giờ',
            ],
            'freshdesk.api_rate_limits.webhooks' => [
                'group' => 'Giới hạn API nhận vào (theo IP)',
                'label' => 'Webhook Freshdesk (request/phút)',
                'help' => 'Đặt quá thấp sẽ chặn nhầm webhook thật từ Freshdesk (HTTP 429).',
                'type' => self::TYPE_INT,
                'min' => 60,
                'max' => 10000,
                'unit' => 'request/phút',
            ],
            'freshdesk.api_rate_limits.tickets' => [
                'group' => 'Giới hạn API nhận vào (theo IP)',
                'label' => 'API ticket cho widget (request/phút)',
                'help' => 'Widget Freshdesk của agent gọi API này khi mở ticket.',
                'type' => self::TYPE_INT,
                'min' => 30,
                'max' => 10000,
                'unit' => 'request/phút',
            ],
            'freshdesk.api_rate_limits.admin' => [
                'group' => 'Giới hạn API nhận vào (theo IP)',
                'label' => 'API admin (request/phút)',
                'help' => 'Áp dụng cho /api/admin và /api/health.',
                'type' => self::TYPE_INT,
                'min' => 10,
                'max' => 10000,
                'unit' => 'request/phút',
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
            'services.rocketchat.redis_monitor_enabled' => [
                'group' => 'Cảnh báo Rocket.Chat',
                'label' => 'Bật cảnh báo Redis down',
                'help' => 'Cảnh báo khi Redis không kết nối được.',
                'type' => self::TYPE_BOOL,
            ],
            'services.rocketchat.database_monitor_enabled' => [
                'group' => 'Cảnh báo Rocket.Chat',
                'label' => 'Bật cảnh báo PostgreSQL down',
                'help' => 'Cảnh báo khi cơ sở dữ liệu không kết nối được.',
                'type' => self::TYPE_BOOL,
            ],
            'services.rocketchat.alert_dedup_seconds' => [
                'group' => 'Cảnh báo Rocket.Chat',
                'label' => 'Chống trùng cảnh báo (giây)',
                'help' => 'Cùng một lỗi không được gửi lại trong khoảng này.',
                'type' => self::TYPE_INT,
                'min' => 0,
                'max' => 86400,
                'unit' => 'giây',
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
