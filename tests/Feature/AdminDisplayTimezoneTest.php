<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\RocketChatDeliveryStatus;
use App\Services\Admin\SystemLogReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Admin pages show UTC+7 while storage and logs stay in UTC.
 */
class AdminDisplayTimezoneTest extends TestCase
{
    use RefreshDatabase;

    private string $logPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logPath = tempnam(sys_get_temp_dir(), 'tz-log');
        file_put_contents($this->logPath, "[2026-11-27 15:30:00] local.ERROR: boom\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->logPath);

        parent::tearDown();
    }

    public function test_system_log_entry_time_is_shown_in_utc_plus_7(): void
    {
        $result = (new SystemLogReader)->search($this->logPath);

        $this->assertSame('2026-11-27 22:30:00', $result['entries'][0]['timestamp']);
    }

    public function test_system_log_time_filter_uses_utc_plus_7(): void
    {
        $reader = new SystemLogReader;

        // 15:30 UTC is 22:30 on the admin's clock.
        $this->assertSame(1, $reader->search($this->logPath, ['time_from' => '22:00', 'time_to' => '23:00'])['total']);
        $this->assertSame(0, $reader->search($this->logPath, ['time_from' => '15:00', 'time_to' => '16:00'])['total']);
    }

    public function test_audit_date_filter_uses_utc_plus_7_day_boundaries(): void
    {
        // 18:00 UTC on the 27th is 01:00 on the 28th in UTC+7.
        RocketChatDeliveryStatus::query()->create([
            'delivery_id' => (string) Str::uuid(),
            'event_code' => RocketChatDeliveryStatus::EVENT_SYSTEM_ERROR,
            'status' => RocketChatDeliveryStatus::STATUS_SUCCESS,
            'http_status' => 200,
            'attempt_count' => 1,
            'attempted_at' => '2026-11-27 18:00:00',
        ]);

        $page = $this->asAdmin();

        $page->get('/admin/rocketchat-audit?date_from=2026-11-28&date_to=2026-11-28')
            ->assertOk()
            ->assertSee('2026-11-28 01:00:00');
        $page->get('/admin/rocketchat-audit?date_from=2026-11-27&date_to=2026-11-27')
            ->assertOk()
            ->assertDontSee('2026-11-28 01:00:00');
    }

    private function asAdmin(): self
    {
        $admin = AdminUser::create([
            'name' => 'QA',
            'username' => 'qa_tz_'.Str::random(6),
            'email' => Str::random(8).'@example.test',
            'password' => 'secret-password',
            'role' => AdminUser::ROLE_SLA_MANAGER,
            'is_active' => true,
        ]);

        return $this->withSession(['admin_logged_in' => true, 'admin_user_id' => $admin->id]);
    }
}
