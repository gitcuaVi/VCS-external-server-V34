<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use App\Services\Admin\SystemLogCleaner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminSystemLogCleanupTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'log-cleanup-'.Str::random(8);
        mkdir($this->directory);
        $this->app->instance(SystemLogCleaner::class, new SystemLogCleaner($this->directory));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->directory);

        parent::tearDown();
    }

    public function test_only_super_admin_can_delete_logs(): void
    {
        $this->logFile('laravel-old.log', 40);

        foreach ([AdminUser::ROLE_VIEWER, AdminUser::ROLE_SLA_MANAGER] as $role) {
            $this->asAdmin($role)->post('/admin/system-logs/delete', ['file' => 'laravel-old.log'])->assertForbidden();
            $this->asAdmin($role)->post('/admin/system-logs/purge', ['days' => 30])->assertForbidden();
        }

        $this->assertFileExists($this->directory.'/laravel-old.log');
    }

    public function test_deleting_an_old_file_removes_it_and_audits(): void
    {
        $this->logFile('laravel-old.log', 40);

        $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN)
            ->post('/admin/system-logs/delete', ['file' => 'laravel-old.log'])
            ->assertSessionHas('success');

        $this->assertFileDoesNotExist($this->directory.'/laravel-old.log');
        $audit = AdminAuditLog::query()->where('action', 'system_log.delete')->sole();
        $this->assertSame(['laravel-old.log'], $audit->new_values['files']);
    }

    public function test_a_log_written_in_the_last_24_hours_is_never_deleted(): void
    {
        $this->logFile('laravel-today.log', 0);

        $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN)
            ->post('/admin/system-logs/delete', ['file' => 'laravel-today.log'])
            ->assertSessionHas('error');
        $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN)
            ->post('/admin/system-logs/purge', ['days' => 7])
            ->assertSessionHas('success');

        $this->assertFileExists($this->directory.'/laravel-today.log');
    }

    public function test_paths_and_non_log_files_are_refused(): void
    {
        file_put_contents($this->directory.'/keep.txt', 'x');
        touch($this->directory.'/keep.txt', time() - 90 * 86400);
        $admin = $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN);

        $admin->post('/admin/system-logs/delete', ['file' => 'keep.txt'])->assertSessionHas('error');
        $admin->post('/admin/system-logs/delete', ['file' => '../.env'])->assertSessionHas('error');
        $admin->post('/admin/system-logs/purge', ['days' => 7]);

        $this->assertFileExists($this->directory.'/keep.txt');
    }

    public function test_purge_deletes_only_files_older_than_the_given_days(): void
    {
        $this->logFile('laravel-100.log', 100);
        $this->logFile('laravel-40.log', 40);
        $this->logFile('laravel-10.log', 10);

        $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN)
            ->post('/admin/system-logs/purge', ['days' => 30])
            ->assertSessionHas('success');

        $this->assertFileDoesNotExist($this->directory.'/laravel-100.log');
        $this->assertFileDoesNotExist($this->directory.'/laravel-40.log');
        $this->assertFileExists($this->directory.'/laravel-10.log');
        $this->assertSame(
            ['laravel-100.log', 'laravel-40.log'],
            collect(AdminAuditLog::query()->where('action', 'system_log.delete')->sole()->new_values['files'])->sort()->values()->all()
        );
    }

    public function test_purge_rejects_too_small_or_too_large_ages(): void
    {
        $this->logFile('laravel-100.log', 100);
        $admin = $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN);

        $admin->post('/admin/system-logs/purge', ['days' => 1])->assertSessionHas('error');
        $admin->post('/admin/system-logs/purge', ['days' => 5000])->assertSessionHas('error');

        $this->assertFileExists($this->directory.'/laravel-100.log');
    }

    private function logFile(string $name, int $daysOld): void
    {
        file_put_contents($this->directory.DIRECTORY_SEPARATOR.$name, str_repeat('x', 100));
        touch($this->directory.DIRECTORY_SEPARATOR.$name, time() - $daysOld * 86400);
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
