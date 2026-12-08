<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use App\Models\FreshdeskOutboundOperation;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketLogicOutbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminPipelineModalTest extends TestCase
{
    use RefreshDatabase;

    private const TICKET = 92001;

    protected function setUp(): void
    {
        parent::setUp();
        Ticket::create(['ticket_id' => self::TICKET, 'status' => 'Open', 'priority' => 'High', 'fd_created_at' => '2026-11-20T08:00:00Z']);
    }

    public function test_every_signed_in_admin_can_watch_but_only_managers_get_actions(): void
    {
        $this->operation('sync_sla', 'failed', ['last_error' => 'status=400', 'payload' => ['secret' => 'customer@example.test']]);

        $viewer = $this->asAdmin(AdminUser::ROLE_VIEWER)->getJson('/admin/pipeline/outbound/failed')
            ->assertOk()
            ->assertJsonPath('can_act', false)
            ->assertJsonPath('more_url', null)
            ->assertJsonPath('tab_actions', [])
            ->assertJsonPath('items.0.actions', []);
        $this->assertStringNotContainsString('customer@example.test', $viewer->json('items.0.detail'));
        $this->assertStringContainsString('status=400', $viewer->json('items.0.detail'));

        $manager = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)->getJson('/admin/pipeline/outbound/failed')
            ->assertOk()
            ->assertJsonPath('can_act', true);
        $this->assertStringContainsString('customer@example.test', $manager->json('items.0.detail'));
        $this->assertNotEmpty($manager->json('items.0.actions'));
    }

    public function test_a_viewer_sees_no_buttons_on_any_tab(): void
    {
        $this->event('failed', ['last_error' => 'boom']);
        $this->outbox('blocked');
        $this->operation('sync_sla', 'ready');
        app(\App\Services\Queue\TicketSyncSuspensionService::class)->suspend(self::TICKET, 'spam', 405, 'test');
        $viewer = $this->asAdmin(AdminUser::ROLE_VIEWER);

        $viewer->getJson('/admin/pipeline/logic/blocked')->assertOk()->assertJsonPath('items.0.actions', []);
        $viewer->getJson('/admin/pipeline/outbound/waiting')->assertOk()->assertJsonPath('items.0.actions', []);
        $viewer->getJson('/admin/pipeline/outbound/suspended')->assertOk()->assertJsonPath('items.0.actions', []);
    }

    public function test_guests_cannot_load_popup_rows(): void
    {
        $this->getJson('/admin/pipeline/outbound/failed')->assertUnauthorized();
    }

    public function test_unknown_step_or_tab_is_not_found(): void
    {
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->get('/admin/pipeline/other/failed')->assertNotFound();
        $admin->get('/admin/pipeline/outbound/archived')->assertNotFound();
    }

    public function test_popup_lists_are_paged_fifty_at_a_time(): void
    {
        foreach (range(1, 55) as $i) {
            $this->event('pending', ['event_timestamp' => now()->addSeconds($i)]);
        }
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $first = $admin->getJson('/admin/pipeline/logic/pending')->assertOk();
        $this->assertSame(50, $first->json('shown'));
        $this->assertSame(55, $first->json('total'));
        $this->assertSame(1, $first->json('page'));
        $this->assertSame(2, $first->json('last_page'));

        $second = $admin->getJson('/admin/pipeline/logic/pending?page=2')->assertOk();
        $this->assertSame(5, $second->json('shown'));
        $this->assertSame(2, $second->json('page'));
        $this->assertNotSame($first->json('items.0.key'), $second->json('items.0.key'));
    }

    public function test_outbound_and_blocked_tabs_page_too(): void
    {
        foreach (range(1, 52) as $i) {
            $this->operation('sync_sla', 'failed', ['last_error' => 'status=400']);
        }
        foreach (range(95001, 95052) as $ticketId) {
            Ticket::create(['ticket_id' => $ticketId, 'status' => 'Open', 'priority' => 'High', 'fd_created_at' => '2026-11-20T08:00:00Z']);
            $this->event('failed', ['ticket_id' => $ticketId]);
        }
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->getJson('/admin/pipeline/outbound/failed')->assertJsonPath('shown', 50)->assertJsonPath('total', 52)->assertJsonPath('last_page', 2);
        $admin->getJson('/admin/pipeline/outbound/failed?page=2')->assertJsonPath('shown', 2)->assertJsonPath('page', 2);
        $admin->getJson('/admin/pipeline/logic/blocked')->assertJsonPath('shown', 50)->assertJsonPath('total', 52);
        $admin->getJson('/admin/pipeline/logic/blocked?page=2')->assertJsonPath('shown', 2)->assertJsonPath('page', 2);
    }

    public function test_a_page_past_the_end_is_empty_and_reports_the_real_last_page(): void
    {
        $this->event('pending');

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->getJson('/admin/pipeline/logic/pending?page=9')
            ->assertOk()
            ->assertJsonPath('shown', 0)
            ->assertJsonPath('last_page', 1);
    }

    public function test_completed_tab_lists_only_the_last_24_hours(): void
    {
        $this->operation('sync_sla', 'completed', ['completed_at' => now()->subHours(2), 'remote_id' => 'recent-op']);
        Ticket::create(['ticket_id' => 92002, 'status' => 'Open', 'priority' => 'High', 'fd_created_at' => '2026-11-20T08:00:00Z']);
        $this->operation('sync_sla', 'completed', ['ticket_id' => 92002, 'completed_at' => now()->subDays(3)]);

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->getJson('/admin/pipeline/outbound/completed')
            ->assertOk()
            ->assertJsonPath('shown', 1)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.ticket_id', self::TICKET);
    }

    public function test_logic_tabs_list_unfinished_events_without_any_action(): void
    {
        $this->event('pending', ['event_type' => 'status_changed']);

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->getJson('/admin/pipeline/logic/pending')
            ->assertOk()
            ->assertJsonPath('items.0.ticket_id', self::TICKET)
            ->assertJsonPath('items.0.title', 'Đổi trạng thái')
            ->assertJsonPath('items.0.actions', []);
    }

    public function test_blocked_tab_offers_retry_for_the_ticket(): void
    {
        $this->event('failed', ['last_error' => 'boom']);
        $this->outbox('blocked');

        $response = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->getJson('/admin/pipeline/logic/blocked')
            ->assertOk()
            ->assertJsonPath('items.0.actions.0.label', 'Gỡ chặn')
            ->assertJsonPath('items.0.actions.0.url', route('admin.blocked.unblock', self::TICKET));
        $this->assertStringContainsString('boom', $response->json('items.0.detail'));
    }

    public function test_outbound_tabs_show_the_right_action_per_state(): void
    {
        $waiting = $this->operation('sync_sla', 'ready');
        $failed = $this->operation('sync_sla', 'failed', ['last_error' => 'status=405']);
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->getJson('/admin/pipeline/outbound/waiting')
            ->assertJsonPath('items.0.actions.0.label', 'Dừng')
            ->assertJsonPath('items.0.actions.0.url', route('admin.outbound.stop', $waiting->operation_id));
        $admin->getJson('/admin/pipeline/outbound/failed')
            ->assertJsonPath('items.0.actions.0.url', route('admin.outbound.resync', self::TICKET))
            ->assertJsonCount(3, 'items.0.actions');
        $this->assertNotSame($waiting->operation_id, $failed->operation_id);
    }

    public function test_every_open_operation_row_can_stop_syncing_its_ticket(): void
    {
        $this->operation('sync_sla', 'failed', ['last_error' => 'status=400']);

        $response = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->getJson('/admin/pipeline/outbound/failed')
            ->assertOk();

        $labels = array_column($response->json('items.0.actions'), 'label');
        $this->assertSame(['Đồng bộ lại ticket', 'Đã xử lý', 'Ngừng đồng bộ ticket'], $labels);
        $suspend = $response->json('items.0.actions.2');
        $this->assertSame(route('admin.suspended.store'), $suspend['url']);
        $this->assertSame(self::TICKET, $suspend['fields']['ticket_id']);
    }

    public function test_a_suspended_ticket_row_offers_only_to_resume_and_says_why(): void
    {
        $this->operation('sync_sla', 'failed', ['last_error' => 'status=405']);
        app(\App\Services\Queue\TicketSyncSuspensionService::class)->suspend(self::TICKET, 'spam', 405, 'test');

        $response = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->getJson('/admin/pipeline/outbound/failed')
            ->assertJsonCount(1, 'items.0.actions')
            ->assertJsonPath('items.0.actions.0.label', 'Bật lại đồng bộ');
        $this->assertStringContainsString('ngừng đồng bộ', $response->json('items.0.note'));
    }

    public function test_an_old_due_date_command_explains_why_it_cannot_be_re_run(): void
    {
        $older = $this->operation('change_due_date', 'failed', ['last_error' => 'status=400']);
        FreshdeskOutboundOperation::query()->whereKey($older->operation_id)->update(['created_at' => now()->subHour()]);
        $this->operation('change_due_date', 'failed', ['last_error' => 'status=400']);

        $items = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->getJson('/admin/pipeline/outbound/failed')
            ->json('items');

        $withNote = array_values(array_filter($items, fn (array $item): bool => $item['note'] !== null));
        $this->assertCount(1, $withNote);
        $this->assertStringContainsString('mới hơn', $withNote[0]['note']);
        $this->assertNotContains('Chạy lại', array_column($withNote[0]['actions'], 'label'));
    }

    public function test_failed_tab_offers_run_all_and_the_button_queues_every_failed_ticket(): void
    {
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);
        $admin->getJson('/admin/pipeline/outbound/failed')->assertJsonPath('tab_actions', []);

        $this->operation('sync_sla', 'failed', ['last_error' => 'Freshdesk sync failed for ticket 92001 (status=503)']);
        Ticket::create(['ticket_id' => 92005, 'status' => 'Open', 'priority' => 'High', 'fd_created_at' => '2026-11-20T08:00:00Z']);
        $this->operation('sync_sla', 'failed', ['ticket_id' => 92005, 'last_error' => 'Freshdesk sync failed for ticket 92005 (status=400)']);
        $admin->getJson('/admin/pipeline/outbound/failed')
            ->assertJsonPath('tab_actions.0.label', 'Chạy lại tất cả')
            ->assertJsonPath('tab_actions.0.url', route('admin.outbound.retry_all'));

        $admin->postJson('/admin/outbound-operations/retry-all-failed')
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertSame(2, FreshdeskOutboundOperation::query()->where('state', 'ready')->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'outbound.retry_all_failed')->count());
    }

    public function test_run_all_skips_suspended_tickets_and_is_closed_to_viewers(): void
    {
        $this->operation('sync_sla', 'failed', ['last_error' => 'status=405']);
        app(\App\Services\Queue\TicketSyncSuspensionService::class)->suspend(self::TICKET, 'spam', 405, 'test');

        $this->asAdmin(AdminUser::ROLE_VIEWER)->postJson('/admin/outbound-operations/retry-all-failed')->assertForbidden();
        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)->postJson('/admin/outbound-operations/retry-all-failed')->assertOk();

        $this->assertSame(0, FreshdeskOutboundOperation::query()->where('state', 'ready')->count());
    }

    public function test_the_suspend_button_posts_fields_the_store_route_accepts(): void
    {
        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->postJson('/admin/ticket-sync-suspensions', ['ticket_id' => self::TICKET, 'reason' => 'Dừng từ popup Vận hành'])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertTrue(app(\App\Services\Queue\TicketSyncSuspensionService::class)->isSuspended(self::TICKET));
    }

    public function test_stopping_a_waiting_operation_marks_it_failed_and_audits(): void
    {
        $operation = $this->operation('sync_sla', 'ready', ['last_error' => 'status=503', 'attempt_count' => 3]);

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->postJson('/admin/outbound-operations/'.$operation->operation_id.'/stop')
            ->assertOk()
            ->assertJson(['ok' => true]);

        $fresh = $operation->fresh();
        $this->assertSame('failed', $fresh->state);
        $this->assertStringContainsString('Dừng thủ công', (string) $fresh->last_error);
        $this->assertNotNull($fresh->completed_at);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'outbound.stop')->count());
    }

    public function test_an_operation_already_sent_to_a_worker_cannot_be_stopped(): void
    {
        $operation = $this->operation('sync_sla', 'processing');

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->postJson('/admin/outbound-operations/'.$operation->operation_id.'/stop')
            ->assertStatus(422)
            ->assertJson(['ok' => false]);

        $this->assertSame('processing', $operation->fresh()->state);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'outbound.stop')->count());
    }

    public function test_viewer_cannot_stop_an_operation(): void
    {
        $operation = $this->operation('sync_sla', 'ready');

        $this->asAdmin(AdminUser::ROLE_VIEWER)
            ->postJson('/admin/outbound-operations/'.$operation->operation_id.'/stop')
            ->assertForbidden();

        $this->assertSame('ready', $operation->fresh()->state);
    }

    public function test_retry_actions_answer_json_for_the_popup_and_redirect_for_forms(): void
    {
        $this->event('failed');
        $this->outbox('blocked');
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->postJson('/admin/blocked-tickets/'.self::TICKET.'/unblock')->assertOk()->assertJson(['ok' => true]);
        $admin->postJson('/admin/blocked-tickets/'.self::TICKET.'/unblock')->assertStatus(422)->assertJson(['ok' => false]);

        $admin->from('/admin/blocked-tickets')
            ->post('/admin/outbound-operations/tickets/'.self::TICKET.'/resync')
            ->assertRedirect('/admin/blocked-tickets')
            ->assertSessionHas('success');
    }

    private function event(string $status, array $overrides = []): TicketEvent
    {
        return TicketEvent::create(array_merge([
            'ticket_id' => self::TICKET,
            'idempotency_key' => 'pipe-test:'.Str::uuid(),
            'event_type' => TicketEvent::EVENT_STATUS_CHANGED,
            'event_data' => ['ticket_data' => []],
            'field_changes' => [],
            'status' => $status,
            'event_timestamp' => '2026-12-07T10:00:00Z',
            'received_at' => '2026-12-07T10:00:00Z',
            'logic_generation' => 1,
        ], $overrides));
    }

    private function outbox(string $state): TicketLogicOutbox
    {
        return TicketLogicOutbox::create([
            'ticket_id' => self::TICKET,
            'state' => $state,
            'dispatch_kind' => 'normal',
            'requested_generation' => 1,
            'acked_generation' => 0,
            'sync_epoch' => 0,
            'available_at' => now()->subMinute(),
        ]);
    }

    private function operation(string $type, string $state, array $overrides = []): FreshdeskOutboundOperation
    {
        return FreshdeskOutboundOperation::create(array_merge([
            'operation_id' => (string) Str::uuid(),
            'idempotency_key' => "{$type}:pipe-test:".Str::uuid(),
            'ticket_id' => self::TICKET,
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
