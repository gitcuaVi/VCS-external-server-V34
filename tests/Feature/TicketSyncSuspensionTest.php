<?php

namespace Tests\Feature;

use App\Exceptions\FreshdeskPermanentApiException;
use App\Jobs\ExecuteFreshdeskOutboundOperationJob;
use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use App\Models\FreshdeskOutboundOperation;
use App\Models\Ticket;
use App\Models\TicketSyncSuspension;
use App\Services\FreshdeskApiService;
use App\Services\Queue\OutboundMonitorService;
use App\Services\Queue\OutboundRetryService;
use App\Services\Queue\TicketSyncSuspensionService;
use App\Services\Sla\AppTimerSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class TicketSyncSuspensionTest extends TestCase
{
    use RefreshDatabase;

    private const TICKET = 93001;

    protected function setUp(): void
    {
        parent::setUp();
        Ticket::create(['ticket_id' => self::TICKET, 'status' => 'Open', 'priority' => 'High', 'fd_created_at' => '2026-11-20T08:00:00Z']);
    }

    public function test_a_405_on_the_ticket_suspends_it_and_fails_the_operation(): void
    {
        $operation = $this->dispatched('sync_sla');
        $sync = $this->mock(AppTimerSyncService::class);
        $sync->shouldReceive('syncTicket')->once()
            ->andThrow(new FreshdeskPermanentApiException('Freshdesk sync failed (status=405)', 405));

        $this->runJob($operation, $sync);

        $this->assertSame('failed', $operation->fresh()->state);
        $suspension = TicketSyncSuspension::query()->findOrFail(self::TICKET);
        $this->assertSame(405, $suspension->http_status);
        $this->assertSame(TicketSyncSuspensionService::SYSTEM, $suspension->suspended_by);
    }

    public function test_a_404_suspends_but_a_400_validation_error_does_not(): void
    {
        $service = app(TicketSyncSuspensionService::class);

        $this->assertTrue($service->shouldSuspendAfter('sync_sla', 404));
        $this->assertTrue($service->shouldSuspendAfter('change_due_date', 405));
        $this->assertFalse($service->shouldSuspendAfter('sync_sla', 400));
        $this->assertFalse($service->shouldSuspendAfter('sync_sla', 422));
        $this->assertFalse($service->shouldSuspendAfter('sync_sla', null));
        $this->assertFalse($service->shouldSuspendAfter('create_followup_ticket', 404));

        $operation = $this->dispatched('sync_sla');
        $sync = $this->mock(AppTimerSyncService::class);
        $sync->shouldReceive('syncTicket')->once()
            ->andThrow(new FreshdeskPermanentApiException('Validation failed - cf_component', 400));
        $this->runJob($operation, $sync);

        $this->assertSame('failed', $operation->fresh()->state);
        $this->assertSame(0, TicketSyncSuspension::query()->count());
    }

    public function test_a_suspended_ticket_is_never_sent_to_freshdesk(): void
    {
        app(TicketSyncSuspensionService::class)->suspend(self::TICKET, 'spam', 405, 'test');
        $operation = $this->dispatched('sync_sla');
        $sync = $this->mock(AppTimerSyncService::class);
        $sync->shouldNotReceive('syncTicket');

        $this->runJob($operation, $sync);

        $fresh = $operation->fresh();
        $this->assertSame('superseded', $fresh->state);
        $this->assertNotNull($fresh->completed_at);
    }

    public function test_resume_removes_the_stop_and_queues_one_sync(): void
    {
        $service = app(TicketSyncSuspensionService::class);
        $service->suspend(self::TICKET, 'spam', 405, 'test');

        $service->resume(self::TICKET);

        $this->assertSame(0, TicketSyncSuspension::query()->count());
        $this->assertSame(1, FreshdeskOutboundOperation::query()
            ->where('ticket_id', self::TICKET)->where('operation_type', 'sync_sla')->where('state', 'ready')->count());
    }

    public function test_resume_refuses_a_ticket_that_is_not_suspended(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(TicketSyncSuspensionService::class)->resume(self::TICKET);
    }

    public function test_manual_resync_and_group_retry_are_refused_while_suspended(): void
    {
        app(TicketSyncSuspensionService::class)->suspend(self::TICKET, 'spam', 405, 'test');
        $failed = $this->operation('sync_sla', 'failed', ['last_error' => 'Freshdesk sync failed for ticket 93001 (status=405)']);

        try {
            app(OutboundRetryService::class)->resyncTicket(self::TICKET);
            $this->fail('Resync must be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('ngừng đồng bộ', $exception->getMessage());
        }

        $groupId = OutboundMonitorService::groupId('sync_sla', OutboundMonitorService::signature($failed->last_error));
        $result = app(OutboundMonitorService::class)->retryGroup($groupId);

        $this->assertSame(0, $result['queued']);
        $this->assertSame(1, $result['skipped']);
    }

    public function test_manager_can_suspend_and_resume_from_the_page(): void
    {
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->post('/admin/ticket-sync-suspensions', ['ticket_id' => self::TICKET, 'reason' => 'ticket spam'])
            ->assertSessionHas('success');
        $this->assertSame('ticket spam', TicketSyncSuspension::query()->findOrFail(self::TICKET)->reason);

        $admin->get('/admin/ticket-sync-suspensions')->assertOk()->assertSee('ticket spam')->assertSee('Bật lại');

        $admin->postJson('/admin/ticket-sync-suspensions/'.self::TICKET.'/resume')->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(0, TicketSyncSuspension::query()->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'ticket_sync.suspend')->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'ticket_sync.resume')->count());
    }

    public function test_manual_suspend_rejects_unknown_and_already_suspended_tickets(): void
    {
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->post('/admin/ticket-sync-suspensions', ['ticket_id' => 99999999])->assertSessionHas('error');
        $admin->post('/admin/ticket-sync-suspensions', ['ticket_id' => self::TICKET]);
        $admin->post('/admin/ticket-sync-suspensions', ['ticket_id' => self::TICKET])->assertSessionHas('error');

        $this->assertSame(1, TicketSyncSuspension::query()->count());
    }

    public function test_viewer_cannot_suspend_or_resume(): void
    {
        $viewer = $this->asAdmin(AdminUser::ROLE_VIEWER);

        $viewer->post('/admin/ticket-sync-suspensions', ['ticket_id' => self::TICKET])->assertForbidden();
        $viewer->get('/admin/ticket-sync-suspensions')->assertForbidden();
        $viewer->post('/admin/ticket-sync-suspensions/'.self::TICKET.'/resume')->assertForbidden();
    }

    public function test_the_operations_page_offers_to_resume_a_suspended_ticket_instead_of_a_resync_that_would_be_refused(): void
    {
        $this->operation('sync_sla', 'failed', ['last_error' => 'Freshdesk sync failed (status=404)']);
        app(TicketSyncSuspensionService::class)->suspend(self::TICKET, 'Freshdesk trả 404', 404, 'hệ thống');

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->get('/admin/outbound-operations')
            ->assertOk()
            ->assertSee('Bật lại đồng bộ')
            ->assertSee(route('admin.suspended.resume', self::TICKET), false)
            ->assertDontSee(route('admin.outbound.resync', self::TICKET), false);
    }

    public function test_a_completed_operation_of_a_suspended_ticket_shows_no_resume_action(): void
    {
        $this->operation('sync_sla', 'completed', ['completed_at' => now()->subHour()]);
        app(TicketSyncSuspensionService::class)->suspend(self::TICKET, 'spam', 405, 'test');

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->getJson('/admin/pipeline/outbound/completed')
            ->assertOk()
            ->assertJsonPath('items.0.actions', [])
            ->assertJsonPath('items.0.note', null);
    }

    public function test_popup_tab_and_counts_include_suspended_tickets(): void
    {
        app(TicketSyncSuspensionService::class)->suspend(self::TICKET, 'spam', 405, 'test');

        $this->assertSame(1, app(OutboundMonitorService::class)->stateCounts()['suspended']);
        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->getJson('/admin/pipeline/outbound/suspended')
            ->assertOk()
            ->assertJsonPath('items.0.ticket_id', self::TICKET)
            ->assertJsonPath('items.0.actions.0.url', route('admin.suspended.resume', self::TICKET));
    }

    private function dispatched(string $type): FreshdeskOutboundOperation
    {
        return $this->operation($type, 'dispatched', ['lease_token' => (string) Str::uuid()]);
    }

    private function operation(string $type, string $state, array $overrides = []): FreshdeskOutboundOperation
    {
        return FreshdeskOutboundOperation::create(array_merge([
            'operation_id' => (string) Str::uuid(),
            'idempotency_key' => "{$type}:suspend-test:".Str::uuid(),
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

    private function runJob(FreshdeskOutboundOperation $operation, AppTimerSyncService $sync): void
    {
        (new ExecuteFreshdeskOutboundOperationJob(
            $operation->operation_id,
            (string) $operation->lease_token,
            0,
            0,
            1
        ))->handle($sync, app(FreshdeskApiService::class));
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
