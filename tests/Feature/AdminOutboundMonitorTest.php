<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use App\Models\FreshdeskOutboundOperation;
use App\Models\Ticket;
use App\Services\Queue\OutboundMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminOutboundMonitorTest extends TestCase
{
    use RefreshDatabase;

    private const CF_ERROR = 'Freshdesk sync failed for ticket %d (reason: bad_request, status=400): Validation failed - custom_fields.cf_component: It should be one of these values';

    public function test_summary_counts_each_state_and_separates_retrying_from_waiting(): void
    {
        $this->operation(90001, 'sync_sla', 'ready');
        $this->operation(90002, 'sync_sla', 'ready', ['last_error' => 'Freshdesk sync failed (status=503)', 'attempt_count' => 3]);
        $this->operation(90003, 'sync_sla', 'processing');
        $this->operation(90004, 'sync_sla', 'failed', ['last_error' => 'x']);
        $this->operation(90005, 'sync_sla', 'completed', ['completed_at' => now()->subHour()]);
        $this->operation(90006, 'sync_sla', 'completed', ['completed_at' => now()->subDays(3)]);

        $counts = app(OutboundMonitorService::class)->stateCounts();

        $this->assertSame(1, $counts['waiting']);
        $this->assertSame(1, $counts['retrying']);
        $this->assertSame(1, $counts['running']);
        $this->assertSame(1, $counts['failed']);
        $this->assertSame(1, $counts['completed_24h']);
    }

    public function test_the_operations_page_links_to_the_dashboard_instead_of_repeating_its_numbers(): void
    {
        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->get('/admin/outbound-operations')
            ->assertOk()
            ->assertSee('Xem tổng quan ở Dashboard')
            ->assertSee(route('admin.dashboard'), false)
            ->assertDontSee('Hoàn tất 24 giờ');
    }

    public function test_retrying_filter_shows_attempts_and_next_try_time(): void
    {
        $this->operation(90002, 'sync_sla', 'ready', [
            'last_error' => 'Freshdesk sync failed (status=503)',
            'attempt_count' => 4,
            'available_at' => now()->addMinutes(5),
        ]);
        $this->operation(90001, 'sync_sla', 'ready');

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->get('/admin/outbound-operations?state=retrying')
            ->assertOk()
            ->assertSee('90002')
            ->assertDontSee('90001')
            ->assertSee('thử tiếp');
    }

    public function test_failed_operations_are_grouped_by_error_with_ids_collapsed(): void
    {
        foreach ([20170, 20123, 20199] as $ticketId) {
            $this->operation($ticketId, 'sync_sla', 'failed', ['last_error' => sprintf(self::CF_ERROR, $ticketId)]);
        }
        $this->operation(19990, 'sync_sla', 'failed', ['last_error' => 'Freshdesk sync failed for ticket 19990 (reason: http_error, status=405)']);

        $groups = app(OutboundMonitorService::class)->errorGroups();

        $this->assertCount(2, $groups);
        $this->assertSame(3, $groups[0]['ticket_count']);
        $this->assertSame('permanent', $groups[0]['kind']);
        $this->assertSame(1, $groups[1]['ticket_count']);
    }

    public function test_the_pagination_bar_is_always_shown_even_for_one_page_or_none(): void
    {
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->get('/admin/outbound-operations')
            ->assertOk()
            ->assertSee('Hiển thị 0 - 0 trên tổng số', false)
            ->assertSee('Trang 1 / 1');

        foreach ([90201, 90202, 90203] as $ticketId) {
            $this->operation($ticketId, 'sync_sla', 'failed', ['last_error' => 'status=400']);
        }
        $admin->get('/admin/outbound-operations')
            ->assertSee('Hiển thị 1 - 3 trên tổng số', false)
            ->assertSee('Trang 1 / 1');
        $admin->get('/admin/blocked-tickets')->assertSee('Hiển thị 0 - 0 trên tổng số', false);
        $admin->get('/admin/ticket-sync-suspensions')->assertSee('Trang 1 / 1');
        $admin->get('/admin/outbound-operations/error-groups')->assertSee('Hiển thị 1 - 1 trên tổng số', false);
    }

    public function test_the_pagination_bar_shows_the_range_and_links_between_pages(): void
    {
        foreach (range(1, 55) as $i) {
            $this->operation(90300 + $i, 'sync_sla', 'failed', ['last_error' => 'status=400']);
        }
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->get('/admin/outbound-operations')
            ->assertSee('Hiển thị 1 - 50 trên tổng số', false)
            ->assertSee('Trang 1 / 2')
            ->assertSee('rel="next"', false)
            ->assertDontSee('rel="prev"', false);
        $admin->get('/admin/outbound-operations?page=2')
            ->assertSee('Hiển thị 51 - 55 trên tổng số', false)
            ->assertSee('Trang 2 / 2')
            ->assertSee('rel="prev"', false)
            ->assertDontSee('rel="next"', false);
    }

    public function test_the_error_group_page_is_paged_twenty_groups_at_a_time(): void
    {
        foreach (range(1, 25) as $i) {
            $this->operation(90100 + $i, 'sync_sla', 'failed', ['last_error' => "Distinct error number {$i} (status=400)"]);
        }
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->get('/admin/outbound-operations/error-groups')
            ->assertOk()
            ->assertSee('page=2');
        $this->assertSame(25, app(OutboundMonitorService::class)->errorGroups()->count());
        $this->assertCount(5, $admin->get('/admin/outbound-operations/error-groups?page=2')->viewData('groups')->items());
        $this->assertCount(20, $admin->get('/admin/outbound-operations/error-groups')->viewData('groups')->items());
    }

    public function test_error_kind_follows_the_status_the_job_retries_on(): void
    {
        $this->assertSame('transient', OutboundMonitorService::kind('failed (status=503)'));
        $this->assertSame('transient', OutboundMonitorService::kind('failed (status=429)'));
        $this->assertSame('permanent', OutboundMonitorService::kind('failed (status=405)'));
        $this->assertSame('unknown', OutboundMonitorService::kind('Ticket 1 is not tracked'));
    }

    public function test_group_page_lists_groups_for_managers_only(): void
    {
        $this->operation(20170, 'sync_sla', 'failed', ['last_error' => sprintf(self::CF_ERROR, 20170)]);

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->get('/admin/outbound-operations/error-groups')
            ->assertOk()
            ->assertSee('cf_component')
            ->assertSee('Chạy lại nhóm');
        $this->asAdmin(AdminUser::ROLE_VIEWER)
            ->get('/admin/outbound-operations/error-groups')
            ->assertForbidden();
    }

    public function test_retrying_a_group_queues_one_new_sync_per_ticket_and_audits(): void
    {
        foreach ([20170, 20123] as $ticketId) {
            Ticket::create(['ticket_id' => $ticketId, 'status' => 'Open', 'priority' => 'High', 'fd_created_at' => '2026-11-20T08:00:00Z']);
            // Two failed copies per ticket: still one new sync each.
            $this->operation($ticketId, 'sync_sla', 'failed', ['last_error' => sprintf(self::CF_ERROR, $ticketId)]);
            $this->operation($ticketId, 'sync_sla', 'failed', ['last_error' => sprintf(self::CF_ERROR, $ticketId)]);
        }
        $other = $this->operation(19990, 'sync_sla', 'failed', ['last_error' => 'status=405']);
        $groupId = OutboundMonitorService::groupId('sync_sla', OutboundMonitorService::signature(sprintf(self::CF_ERROR, 20170)));

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->post("/admin/outbound-operations/error-groups/{$groupId}/retry")
            ->assertSessionHas('success');

        $this->assertSame(2, FreshdeskOutboundOperation::query()->where('state', 'ready')->count());
        $this->assertSame('failed', $other->fresh()->state);
        $audit = AdminAuditLog::query()->where('action', 'outbound.retry_error_group')->sole();
        $this->assertSame(2, $audit->new_values['queued']);
    }

    public function test_group_retry_skips_tickets_that_no_longer_exist(): void
    {
        $this->operation(77777, 'sync_sla', 'failed', ['last_error' => sprintf(self::CF_ERROR, 77777)]);
        $groupId = OutboundMonitorService::groupId('sync_sla', OutboundMonitorService::signature(sprintf(self::CF_ERROR, 77777)));

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->post("/admin/outbound-operations/error-groups/{$groupId}/retry")
            ->assertSessionHas('success');

        $this->assertSame(0, FreshdeskOutboundOperation::query()->where('state', 'ready')->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'outbound.retry_error_group')->sole()->new_values['skipped']);
    }

    public function test_retrying_an_unknown_group_is_rejected(): void
    {
        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->post('/admin/outbound-operations/error-groups/0123456789abcdef/retry')
            ->assertSessionHas('error');
    }

    public function test_viewer_cannot_retry_a_group(): void
    {
        $this->asAdmin(AdminUser::ROLE_VIEWER)
            ->post('/admin/outbound-operations/error-groups/0123456789abcdef/retry')
            ->assertForbidden();
    }

    private function operation(int $ticketId, string $type, string $state, array $overrides = []): FreshdeskOutboundOperation
    {
        return FreshdeskOutboundOperation::create(array_merge([
            'operation_id' => (string) Str::uuid(),
            'idempotency_key' => "{$type}:monitor-test:".Str::uuid(),
            'ticket_id' => $ticketId,
            'operation_type' => $type,
            'coalesce_key' => $type,
            'generation' => 0,
            'sync_epoch' => 0,
            'operation_version' => 1,
            'payload' => [],
            'state' => $state,
            'attempt_count' => 1,
            'available_at' => now(),
        ], $overrides));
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
