<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Services\Webhooks\DurableWebhookSpool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminSpoolPagingTest extends TestCase
{
    use RefreshDatabase;

    private string $freshdeskRoot;

    private string $rocketRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $suffix = bin2hex(random_bytes(6));
        $this->freshdeskRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'v34-spool-page-'.$suffix;
        $this->rocketRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'v34-rocket-page-'.$suffix;
        config([
            'freshdesk_spool.root' => $this->freshdeskRoot,
            'freshdesk_spool.require_directory_fsync' => false,
            'rocketchat_audit.root' => $this->rocketRoot,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->freshdeskRoot);
        File::deleteDirectory($this->rocketRoot);

        parent::tearDown();
    }

    public function test_freshdesk_spool_is_paged_fifty_files_at_a_time(): void
    {
        $this->freshdeskFiles(55);
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $first = $admin->getJson('/admin/spool-files?type=freshdesk&folder=ready')->assertOk();
        $this->assertSame(55, $first->json('count'));
        $this->assertCount(50, $first->json('files'));
        $this->assertSame(1, $first->json('page'));
        $this->assertSame(2, $first->json('last_page'));
        $this->assertSame(50, $first->json('per_page'));

        $second = $admin->getJson('/admin/spool-files?type=freshdesk&folder=ready&page=2')->assertOk();
        $this->assertCount(5, $second->json('files'));
        $this->assertSame(2, $second->json('page'));
        $this->assertEmpty(array_intersect(
            array_column($first->json('files'), 'name'),
            array_column($second->json('files'), 'name')
        ), 'a file must appear on one page only');
    }

    public function test_rocketchat_spool_is_paged_and_sorted_newest_first(): void
    {
        $dir = $this->rocketRoot.DIRECTORY_SEPARATOR.'ready';
        File::ensureDirectoryExists($dir);
        foreach (range(1, 52) as $i) {
            $path = $dir.DIRECTORY_SEPARATOR."audit-{$i}.json";
            file_put_contents($path, '{}');
            touch($path, time() - (1000 - $i));
        }
        $admin = $this->asAdmin(AdminUser::ROLE_VIEWER);

        $first = $admin->getJson('/admin/spool-files?type=rocketchat&folder=ready')->assertOk();
        $this->assertSame(52, $first->json('count'));
        $this->assertCount(50, $first->json('files'));
        $this->assertSame('audit-52.json', $first->json('files.0.name'), 'newest file first');
        $this->assertSame(2, $first->json('last_page'));

        $second = $admin->getJson('/admin/spool-files?type=rocketchat&folder=ready&page=2')->assertOk();
        $this->assertCount(2, $second->json('files'));
        $this->assertSame('audit-2.json', $second->json('files.0.name'));
    }

    public function test_an_empty_folder_is_one_empty_page(): void
    {
        $this->asAdmin(AdminUser::ROLE_VIEWER)
            ->getJson('/admin/spool-files?type=rocketchat&folder=ready')
            ->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('files', [])
            ->assertJsonPath('page', 1)
            ->assertJsonPath('last_page', 1);
    }

    public function test_a_page_past_the_end_is_empty_and_reports_the_real_last_page(): void
    {
        $this->freshdeskFiles(3);

        $this->asAdmin(AdminUser::ROLE_VIEWER)
            ->getJson('/admin/spool-files?type=freshdesk&folder=ready&page=9')
            ->assertOk()
            ->assertJsonPath('files', [])
            ->assertJsonPath('last_page', 1)
            ->assertJsonPath('count', 3);
    }

    public function test_the_ticket_filter_pages_its_matches(): void
    {
        $this->freshdeskFiles(53, 19895);
        $this->freshdeskFiles(2, 20001);

        $response = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->getJson('/admin/spool-files?type=freshdesk&folder=ready&ticket_id=19895&page=2')
            ->assertOk()
            ->assertJsonPath('count', 53)
            ->assertJsonPath('ticket_counts.ready', 53)
            ->assertJsonPath('last_page', 2);

        $this->assertSame([19895, 19895, 19895], array_column($response->json('files'), 'ticket_id'));
    }

    public function test_a_bad_page_number_falls_back_to_the_first_page(): void
    {
        $this->freshdeskFiles(2);
        $admin = $this->asAdmin(AdminUser::ROLE_VIEWER);

        $admin->getJson('/admin/spool-files?type=freshdesk&folder=ready&page=-4')->assertOk()->assertJsonPath('page', 1);
        $admin->getJson('/admin/spool-files?type=freshdesk&folder=ready&page=abc')->assertOk()->assertJsonPath('page', 1);
    }

    private function freshdeskFiles(int $count, int $ticketId = 19895): void
    {
        $spool = app(DurableWebhookSpool::class);
        $at = now()->subMinute()->toIso8601ZuluString();

        foreach (range(1, $count) as $i) {
            $spool->accept([
                'ticket_id' => $ticketId,
                'event_type' => 'status_changed',
                'event_timestamp' => $at,
                'ticket_data' => ['status' => 2, 'updated_at' => $at],
            ], "page-{$ticketId}-{$i}-".Str::random(6));
        }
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

        return $this->withSession(['admin_logged_in' => true, 'admin_user_id' => $admin->id]);
    }
}
