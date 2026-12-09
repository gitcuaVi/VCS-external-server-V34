<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Freshdesk API Configuration
    |--------------------------------------------------------------------------
    */

    'domain' => env('FRESHDESK_DOMAIN'),
    'api_key' => env('FRESHDESK_API_KEY'),
    'timezone' => env('FRESHDESK_TIMEZONE', 'Asia/Ho_Chi_Minh'),

    'fail_time_include_priority_extra' => filter_var(
        env('FRESHDESK_FAIL_TIME_INCLUDE_PRIORITY_EXTRA', false),
        FILTER_VALIDATE_BOOL
    ),

    'api_rate_limit' => [
        'enabled' => filter_var(env('FRESHDESK_API_RATE_LIMIT_ENABLED', true), FILTER_VALIDATE_BOOL),
        'max_requests' => (int) env('FRESHDESK_API_RATE_LIMIT', 50),
        'window_seconds' => (int) env('FRESHDESK_API_RATE_WINDOW_SECONDS', 60),
        'redis_connection' => env('FRESHDESK_API_RATE_LIMIT_REDIS_CONNECTION', 'default'),
        'key' => env('FRESHDESK_API_RATE_LIMIT_KEY', 'freshdesk:api:global'),
    ],

    // A ticket handed out again this many times without finishing (worker died,
    // Redis down) is blocked, so it shows in "Ticket bị chặn" instead of looping.
    'ticket_logic' => [
        'max_redispatch' => (int) env('FRESHDESK_LOGIC_MAX_REDISPATCH', 5),
    ],

    'group_sync' => [
        'refresh_cooldown_seconds' => (int) env('FRESHDESK_GROUP_REFRESH_COOLDOWN_SECONDS', 1800),
        'missing_ttl_seconds' => (int) env('FRESHDESK_GROUP_MISSING_TTL_SECONDS', 1800),
        'lock_seconds' => (int) env('FRESHDESK_GROUP_LOCK_SECONDS', 45),
        'lock_wait_seconds' => (int) env('FRESHDESK_GROUP_LOCK_WAIT_SECONDS', 2),
    ],

    /*
    |--------------------------------------------------------------------------
    | Basic Auth for Webhook Endpoint
    |--------------------------------------------------------------------------
    */

    'basic_auth' => [
        'username' => env('FRESHDESK_WEBHOOK_USER', 'admin'),
        'password' => env('FRESHDESK_WEBHOOK_PASSWORD'),
    ],

    // Separate credential for /api/admin (SLA policy CRUD, group refresh).
    // Unset, or equal to the webhook credential => /api/admin answers 401.
    'admin_api_basic_auth' => [
        'username' => env('ADMIN_API_USER'),
        'password' => env('ADMIN_API_PASSWORD'),
    ],

    // Requests per minute per client IP (authenticated traffic).
    'api_rate_limits' => [
        'webhooks' => (int) env('API_RATE_LIMIT_WEBHOOKS', 600),
        'tickets' => (int) env('API_RATE_LIMIT_TICKETS', 300),
        'admin' => (int) env('API_RATE_LIMIT_ADMIN', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Group Mapping (Freshdesk Group ID → Internal Name)
    |--------------------------------------------------------------------------
    */

    'group_mapping' => [
        // Automatically populated from Freshdesk API (php artisan freshdesk:sync-groups)
    ],

    /*
    |--------------------------------------------------------------------------
    | Group Layers (Internal Name → Layer)
    |--------------------------------------------------------------------------
    */

    'group_layers' => [
        // Auto-detected dynamically (L1, L2, L3, L4)
    ],

    /*
    |--------------------------------------------------------------------------
    | CX Groups
    |--------------------------------------------------------------------------
    */

    'cx_groups' => [
        'CX',
        'Group CX',
    ],

    /*
    |--------------------------------------------------------------------------
    | Status Map (Freshdesk numeric → string)
    |--------------------------------------------------------------------------
    */

    'status_map' => [
        2 => 'Open',
        3 => 'Pending',
        4 => 'Resolved',
        5 => 'Closed',
        6 => 'Waiting For Customer',
        7 => 'Processing',
    ],

    /*
    |--------------------------------------------------------------------------
    | Priority Map (Freshdesk numeric → string)
    |--------------------------------------------------------------------------
    */

    'priority_map' => [
        1 => 'Low',
        2 => 'Medium',
        3 => 'High',
        4 => 'Urgent',
    ],

    /*
    |--------------------------------------------------------------------------
    | Priority Weight (for comparison)
    |--------------------------------------------------------------------------
    */

    'priority_weight' => [
        'Low' => 1,
        'Medium' => 2,
        'High' => 3,
        'Urgent' => 4,
    ],

    /*
    |--------------------------------------------------------------------------
    | Initial Priority Window (seconds)
    |--------------------------------------------------------------------------
    | Thời gian cửa sổ ổn định sau khi tạo ticket.
    | Đổi priority trong khoảng này được xem là điều chỉnh khởi tạo và không cấp Extra Time.
    */

    'initial_priority_window_seconds' => (int) env(
        'FRESHDESK_INITIAL_PRIORITY_WINDOW_SECONDS',
        60
    ),

    /*
    |--------------------------------------------------------------------------
    | Status Categories for SLA Timer Logic
    |--------------------------------------------------------------------------
    */

    // Timer runs (counting SLA time)
    'run_statuses' => [
        'Open',
        'Processing',
    ],

    // Timer pauses (not counting SLA time)
    'pause_statuses' => [
        'Waiting For Customer',
        'Pending',
    ],

    // Timer ends (ticket finished)
    'end_statuses' => [
        'Resolved',
        'Closed',
    ],

    /*
    |--------------------------------------------------------------------------
    | Reopen Threshold (minutes)
    |--------------------------------------------------------------------------
    | Ngưỡng thời gian (phút) kể từ khi đóng ticket (BRD BR-REO-02: 7 ngày).
    | <= ngưỡng: Reopen ticket cũ. > ngưỡng: Tạo ticket mới.
    | UAT có thể đặt số phút nhỏ để test nhanh.
    */

    'reopen_threshold_minutes' => (int) env('FRESHDESK_REOPEN_THRESHOLD', 10080),

    /*
    | Release 2 – Reopen Lifecycle (BRD BR-REO-01/02, V.7, V.8).
    | Off: requester replies are only written to the timeline (Release 1).
    */
    'reopen_lifecycle_enabled' => filter_var(
        env('REOPEN_LIFECYCLE_ENABLED', false),
        FILTER_VALIDATE_BOOL
    ),

    // Group for reopened and follow-up tickets. Empty = the active group
    // marked is_default_assignment (L1 default) in freshdesk_groups.
    'reopen_group_id' => env('FRESHDESK_REOPEN_GROUP_ID'),

    /*
    |--------------------------------------------------------------------------
    | Legacy Ticket Filter (Phase 1)
    |--------------------------------------------------------------------------
    */

    'enable_legacy_ticket_filter' => (bool) env('ENABLE_LEGACY_TICKET_FILTER', true),
    'go_live_timestamp' => env('GO_LIVE_TIMESTAMP'),

    // With the go-live filter on, only ticket_created starts tracking a ticket.
    // Other events of an unknown ticket wait (spool retry) this many hours for
    // ticket_created, then are ignored as pre-go-live tickets.
    'untracked_event_grace_hours' => (int) env('FRESHDESK_UNTRACKED_EVENT_GRACE_HOURS', 2),

    /*
    |--------------------------------------------------------------------------
    | Release 2 – Priority Extra Time (BRD BR-PRI-03)
    |--------------------------------------------------------------------------
    | Off: Release 1 behaviour. Freshdesk recalculates due_by when Priority
    | changes and the server follows it; the stage calculation is stored only.
    | On: the server computes SLA / Due Date per BR-PRI-03, keeps Layer budgets
    | as the BRD requires, pushes due_by / fr_due_by to Freshdesk and does not
    | let Freshdesk's own recalculation overwrite them.
    */
    'priority_extra_time_enabled' => filter_var(
        env('PRIORITY_EXTRA_TIME_ENABLED', false),
        FILTER_VALIDATE_BOOL
    ),

    /*
    |--------------------------------------------------------------------------
    | Outbound retry (transient errors only)
    |--------------------------------------------------------------------------
    | Permanent errors (400, 404, 405...) never retry. Transient ones (network,
    | 5xx, 429) wait 30s, 60s, 120s... up to max_delay_seconds between tries
    | and stop after window_hours. Both can be changed in the admin UI.
    */
    'outbound_retry' => [
        'window_hours' => (int) env('FRESHDESK_OUTBOUND_RETRY_WINDOW_HOURS', 4),
        'max_delay_seconds' => (int) env('FRESHDESK_OUTBOUND_RETRY_MAX_DELAY_SECONDS', 300),
    ],

];
