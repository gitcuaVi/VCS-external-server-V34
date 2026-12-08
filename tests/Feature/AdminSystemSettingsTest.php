<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use App\Models\SystemSetting;
use App\Services\Settings\RuntimeSettingsService;
use App\Services\Settings\SettingsRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminSystemSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const RETRY_WINDOW = 'freshdesk.outbound_retry.window_hours';

    private const REOPEN_ENABLED = 'freshdesk.reopen_lifecycle_enabled';

    private const REOPEN_GROUP = 'freshdesk.reopen_group_id';

    public function test_only_super_admin_can_open_or_change_settings(): void
    {
        foreach ([AdminUser::ROLE_VIEWER, AdminUser::ROLE_SLA_MANAGER] as $role) {
            $this->asAdmin($role)->get('/admin/settings')->assertForbidden();
            $this->asAdmin($role)->put('/admin/settings', ['settings' => [self::RETRY_WINDOW => 2]])->assertForbidden();
        }

        $this->assertSame(0, SystemSetting::query()->count());
    }

    public function test_page_lists_settings_and_never_shows_secrets(): void
    {
        config(['freshdesk.api_key' => 'super-secret-key-123']);

        $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN)
            ->get('/admin/settings')
            ->assertOk()
            ->assertSee('Thời gian thử lại tối đa')
            ->assertSee('Bật tự động mở lại ticket')
            ->assertDontSee('super-secret-key-123')
            ->assertDontSee('FRESHDESK_API_KEY');
    }

    public function test_saving_overrides_config_and_writes_audit(): void
    {
        $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN)
            ->from('/admin/settings')
            ->put('/admin/settings', ['settings' => [
                self::RETRY_WINDOW => '2',
                self::REOPEN_ENABLED => '1',
            ]])
            ->assertRedirect('/admin/settings')
            ->assertSessionHas('success');

        $this->assertSame(2, config(self::RETRY_WINDOW));
        $this->assertTrue(config(self::REOPEN_ENABLED));
        $this->assertSame('2', SystemSetting::query()->whereKey(self::RETRY_WINDOW)->value('value'));

        $audit = AdminAuditLog::query()->where('action', 'settings.update')->sole();
        $this->assertSame(4, $audit->old_values[self::RETRY_WINDOW]);
        $this->assertSame(2, $audit->new_values[self::RETRY_WINDOW]);
    }

    public function test_saving_the_env_value_again_removes_the_override(): void
    {
        $admin = $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN);
        $admin->put('/admin/settings', ['settings' => [self::RETRY_WINDOW => '2']]);
        $this->assertSame(1, SystemSetting::query()->count());

        $admin->put('/admin/settings', ['settings' => [self::RETRY_WINDOW => '4']]);

        $this->assertSame(0, SystemSetting::query()->count());
        $this->assertSame(4, config(self::RETRY_WINDOW));
    }

    public function test_invalid_values_are_rejected_and_nothing_is_saved(): void
    {
        $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN)
            ->put('/admin/settings', ['settings' => [
                self::RETRY_WINDOW => '2',
                'freshdesk.api_rate_limit.max_requests' => '5000',
            ]])
            ->assertSessionHas('error');

        $this->assertSame(0, SystemSetting::query()->count());
        $this->assertSame(4, config(self::RETRY_WINDOW));
    }

    public function test_non_numeric_and_unknown_settings_are_rejected(): void
    {
        $admin = $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN);

        $admin->put('/admin/settings', ['settings' => [self::RETRY_WINDOW => 'abc']])->assertSessionHas('error');
        $admin->put('/admin/settings', ['settings' => ['freshdesk.api_key' => 'x']])->assertSessionHas('error');

        $this->assertSame(0, SystemSetting::query()->count());
    }

    public function test_group_id_can_be_cleared_back_to_empty(): void
    {
        $admin = $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN);
        $admin->put('/admin/settings', ['settings' => [self::REOPEN_GROUP => '12345']]);
        $this->assertSame(12345, config(self::REOPEN_GROUP));

        $admin->put('/admin/settings', ['settings' => [self::REOPEN_GROUP => '']]);

        $this->assertNull(config(self::REOPEN_GROUP));
        $this->assertSame(0, SystemSetting::query()->count());
    }

    public function test_reset_restores_the_env_value_and_audits(): void
    {
        $admin = $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN);
        $admin->put('/admin/settings', ['settings' => [self::RETRY_WINDOW => '2']]);

        $admin->post('/admin/settings/reset', ['key' => self::RETRY_WINDOW])->assertSessionHas('success');

        $this->assertSame(4, config(self::RETRY_WINDOW));
        $this->assertSame(0, SystemSetting::query()->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'settings.reset')->count());
    }

    public function test_every_listed_setting_exists_in_config_and_is_saveable(): void
    {
        $admin = $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN);
        $payload = [];

        foreach (SettingsRegistry::definitions() as $key => $definition) {
            $this->assertNotNull(config($key) ?? ($definition['type'] === 'nullable_int' ? 0 : null), "{$key} is missing from config");
            $payload[$key] = config($key);
        }

        // Submitting the current values changes nothing and is accepted.
        $admin->put('/admin/settings', ['settings' => array_map(
            static fn ($value) => is_bool($value) ? (int) $value : $value,
            $payload
        )])->assertSessionHas('success');

        $this->assertSame(0, SystemSetting::query()->count());
    }

    public function test_worker_picks_up_a_stored_override_without_restart(): void
    {
        $service = app(RuntimeSettingsService::class);
        $service->apply(force: true);
        $this->assertSame(4, config(self::RETRY_WINDOW));

        SystemSetting::create(['key' => self::RETRY_WINDOW, 'value' => '1', 'updated_by' => 'test']);
        $service->apply(force: true);

        $this->assertSame(1, config(self::RETRY_WINDOW));
    }

    private function asAdmin(string $role): self
    {
        $admin = AdminUser::create([
            'name' => "QA {$role}",
            'username' => "qa_{$role}_".Str::random(6),
            'email' => Str::random(8).'@example.test',
            'password' => 'secret-password',
            'role' => $role,
            'is_active' => true,
        ]);

        return $this->withSession([
            'admin_logged_in' => true,
            'admin_user_id' => $admin->id,
            'admin_username' => $admin->username,
            'admin_role' => $role,
        ]);
    }
}
