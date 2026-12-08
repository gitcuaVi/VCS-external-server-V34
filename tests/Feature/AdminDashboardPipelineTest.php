<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\FreshdeskOutboundOperation;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Services\Queue\TicketLogicMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminDashboardPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_logic_counts_cover_unfinished_statuses_and_distinct_blocked_tickets(): void
    {
        $this->ticket(91001);
        $this->ticket(91002);
        $this->event(91001, 'pending');
        $this->event(91001, 'queued');
        $this->event(91001, 'processing');
        $this->event(91001, 'failed');
        $this->event(91001, 'failed');
        $this->event(91002, 'failed');
        $this->event(91002, 'processed');

        $counts = app(TicketLogicMonitorService::class)->counts();

        $this->assertSame(1, $counts['pending']);
        $this->assertSame(1, $counts['queued']);
        $this->assertSame(1, $counts['processing']);
        $this->assertSame(3, $counts['failed']);
        $this->assertSame(2, $counts['blocked_tickets']);
    }

    public function test_dashboard_shows_both_steps_with_links_for_managers(): void
    {
        $this->ticket(91001);
        $this->event(91001, 'failed');
        $this->operation(91001, 'failed');

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->get('/admin/dashboard')
            ->assertOk()
            ->assertSee('Tính toán SLA')
            ->assertSee('Cập nhật lên Freshdesk')
            ->assertSee('Ticket bị chặn')
            ->assertSee('id="pipeline-modal"', false)
            ->assertSee("openPipelineModal('logic', 'blocked')", false)
            ->assertSee("openPipelineModal('outbound', 'failed')", false);
    }

    public function test_admin_pages_render_balanced_html(): void
    {
        // A stray </div> in a partial silently breaks the page layout (the dashboard once spilled
        // out of its container), so every page that includes a partial is checked.
        $this->ticket(91001);
        $this->event(91001, 'failed');
        $this->operation(91001, 'failed');
        $pages = [
            '/admin/dashboard', '/admin/outbound-operations', '/admin/outbound-operations/error-groups',
            '/admin/blocked-tickets', '/admin/ticket-sync-suspensions', '/admin/settings',
        ];

        foreach ($pages as $page) {
            $html = $this->asAdmin(AdminUser::ROLE_SUPER_ADMIN)->get($page)->assertOk()->getContent();
            $markup = preg_replace('#<script\b.*?</script>#s', '', $html);

            $this->assertSame(
                preg_match_all('#<div[\s>]#', $markup),
                preg_match_all('#</div>#', $markup),
                "Unbalanced <div> tags on {$page}"
            );
        }

        $viewerHtml = $this->asAdmin(AdminUser::ROLE_VIEWER)->get('/admin/dashboard')->assertOk()->getContent();
        $markup = preg_replace('#<script\b.*?</script>#s', '', $viewerHtml);
        $this->assertSame(preg_match_all('#<div[\s>]#', $markup), preg_match_all('#</div>#', $markup));
    }

    public function test_viewer_can_open_the_popups_but_is_told_it_is_watch_only(): void
    {
        $this->ticket(91001);
        $this->event(91001, 'failed');

        $this->asAdmin(AdminUser::ROLE_VIEWER)
            ->get('/admin/dashboard')
            ->assertOk()
            ->assertSee('Tính toán SLA')
            ->assertSee('Cập nhật lên Freshdesk')
            ->assertSee('id="pipeline-modal"', false)
            ->assertSee('chỉ có quyền giám sát');
    }

    private function ticket(int $ticketId): void
    {
        Ticket::create(['ticket_id' => $ticketId, 'status' => 'Open', 'priority' => 'High', 'fd_created_at' => '2026-11-20T08:00:00Z']);
    }

    private function event(int $ticketId, string $status): void
    {
        TicketEvent::create([
            'ticket_id' => $ticketId,
            'idempotency_key' => 'dash-test:'.Str::uuid(),
            'event_type' => TicketEvent::EVENT_STATUS_CHANGED,
            'event_data' => ['ticket_data' => []],
            'field_changes' => [],
            'status' => $status,
            'event_timestamp' => '2026-12-07T10:00:00Z',
            'received_at' => '2026-12-07T10:00:00Z',
            'logic_generation' => 1,
        ]);
    }

    private function operation(int $ticketId, string $state): void
    {
        FreshdeskOutboundOperation::create([
            'operation_id' => (string) Str::uuid(),
            'idempotency_key' => 'dash-test:'.Str::uuid(),
            'ticket_id' => $ticketId,
            'operation_type' => 'sync_sla',
            'coalesce_key' => 'sync_sla',
            'generation' => 0,
            'sync_epoch' => 0,
            'operation_version' => 1,
            'payload' => [],
            'state' => $state,
            'last_error' => 'status=405',
            'attempt_count' => 1,
            'available_at' => now(),
        ]);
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
