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

class AdminOutboundBulkTest extends TestCase
{
    use RefreshDatabase;

    private const TICKET = 94001;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ticket(self::TICKET);
    }

    public function test_acknowledging_hides_a_failed_row_from_list_counts_groups_and_bulk_reruns(): void
    {
        $op = $this->operation('sync_sla', 'failed', ['last_error' => 'Freshdesk sync failed (status=400)']);
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->postJson('/admin/outbound-operations/'.$op->operation_id.'/acknowledge', ['note' => 'đã sửa danh sách'])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $fresh = $op->fresh();
        $this->assertNotNull($fresh->acknowledged_at);
        $this->assertSame('đã sửa danh sách', $fresh->acknowledged_note);
        $this->assertSame('failed', $fresh->state, 'history keeps the failed state');

        $this->assertSame(0, app(OutboundMonitorService::class)->stateCounts()['failed']);
        $this->assertCount(0, app(OutboundMonitorService::class)->errorGroups());
        $admin->getJson('/admin/pipeline/outbound/failed')->assertJsonPath('total', 0);
        $admin->get('/admin/outbound-operations')->assertOk()->assertDontSee((string) self::TICKET);
        $admin->postJson('/admin/outbound-operations/retry-all-failed')->assertOk();
        $this->assertSame(0, FreshdeskOutboundOperation::query()->where('state', 'ready')->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'outbound.acknowledge')->count());
    }

    public function test_acknowledged_rows_can_be_viewed_and_restored(): void
    {
        $op = $this->operation('sync_sla', 'failed', ['last_error' => 'status=400']);
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);
        $admin->postJson('/admin/outbound-operations/'.$op->operation_id.'/acknowledge', ['note' => 'xong']);

        $admin->get('/admin/outbound-operations?state=acknowledged')
            ->assertOk()
            ->assertSee((string) self::TICKET)
            ->assertSee('Đã xử lý bởi')
            ->assertSee('xong')
            ->assertSee('Bỏ đánh dấu');

        $admin->postJson('/admin/outbound-operations/'.$op->operation_id.'/unacknowledge')->assertOk();

        $this->assertNull($op->fresh()->acknowledged_at);
        $this->assertSame(1, app(OutboundMonitorService::class)->stateCounts()['failed']);
    }

    public function test_only_failed_rows_can_be_acknowledged(): void
    {
        $ready = $this->operation('sync_sla', 'ready');

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->postJson('/admin/outbound-operations/'.$ready->operation_id.'/acknowledge')
            ->assertStatus(422);

        $this->assertNull($ready->fresh()->acknowledged_at);
    }

    public function test_viewer_cannot_acknowledge_or_use_bulk_actions(): void
    {
        $op = $this->operation('sync_sla', 'failed', ['last_error' => 'status=400']);
        $viewer = $this->asAdmin(AdminUser::ROLE_VIEWER);

        $viewer->postJson('/admin/outbound-operations/'.$op->operation_id.'/acknowledge')->assertForbidden();
        $viewer->post('/admin/outbound-operations/bulk', ['action' => 'ack', 'ids' => [$op->operation_id]])->assertForbidden();
        $viewer->post('/admin/outbound-operations/hide-superseded')->assertForbidden();

        $this->assertNull($op->fresh()->acknowledged_at);
    }

    public function test_bulk_acknowledge_marks_only_the_selected_failed_rows_with_one_note(): void
    {
        $a = $this->operation('sync_sla', 'failed', ['last_error' => 'status=400']);
        $b = $this->operation('sync_sla', 'failed', ['last_error' => 'status=400']);
        $untouched = $this->operation('sync_sla', 'failed', ['last_error' => 'status=400']);
        $ready = $this->operation('sync_sla', 'ready');

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->post('/admin/outbound-operations/bulk', [
                'action' => 'ack',
                'note' => 'dữ liệu cũ',
                'ids' => [$a->operation_id, $b->operation_id, $ready->operation_id],
            ])
            ->assertSessionHas('success');

        $this->assertSame('dữ liệu cũ', $a->fresh()->acknowledged_note);
        $this->assertNotNull($b->fresh()->acknowledged_at);
        $this->assertNull($untouched->fresh()->acknowledged_at);
        $this->assertNull($ready->fresh()->acknowledged_at);
        $this->assertSame(3, AdminAuditLog::query()->where('action', 'outbound.bulk_ack')->sole()->new_values['selected']);
    }

    public function test_bulk_retry_queues_one_sync_per_ticket_and_skips_what_no_longer_applies(): void
    {
        $this->ticket(94002);
        $one = $this->operation('sync_sla', 'failed', ['last_error' => 'status=503']);
        $twin = $this->operation('sync_sla', 'failed', ['last_error' => 'status=503']);
        $other = $this->operation('sync_sla', 'failed', ['ticket_id' => 94002, 'last_error' => 'status=503']);
        $ghost = $this->operation('sync_sla', 'failed', ['ticket_id' => 99999999, 'last_error' => 'status=503']);

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->post('/admin/outbound-operations/bulk', [
                'action' => 'retry',
                'ids' => [$one->operation_id, $twin->operation_id, $other->operation_id, $ghost->operation_id],
            ])
            ->assertSessionHas('success');

        $this->assertSame(2, FreshdeskOutboundOperation::query()->where('state', 'ready')->count());
    }

    public function test_bulk_stop_only_stops_rows_waiting_to_be_sent(): void
    {
        $waiting = $this->operation('sync_sla', 'ready');
        $running = $this->operation('sync_sla', 'processing');

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->post('/admin/outbound-operations/bulk', ['action' => 'stop', 'ids' => [$waiting->operation_id, $running->operation_id]])
            ->assertSessionHas('success');

        $this->assertSame('failed', $waiting->fresh()->state);
        $this->assertSame('processing', $running->fresh()->state);
    }

    public function test_bulk_unack_returns_rows_to_the_failed_list(): void
    {
        $op = $this->operation('sync_sla', 'failed', [
            'last_error' => 'status=400',
            'acknowledged_at' => now(),
            'acknowledged_by' => 'x',
        ]);

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->post('/admin/outbound-operations/bulk', ['action' => 'unack', 'ids' => [$op->operation_id]])
            ->assertSessionHas('success');

        $this->assertNull($op->fresh()->acknowledged_at);
    }

    public function test_bulk_request_is_validated(): void
    {
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->post('/admin/outbound-operations/bulk', ['action' => 'delete', 'ids' => [(string) Str::uuid()]])->assertSessionHasErrors('action');
        $admin->post('/admin/outbound-operations/bulk', ['action' => 'ack', 'ids' => ['not-a-uuid']])->assertSessionHasErrors('ids.0');
        $admin->post('/admin/outbound-operations/bulk', ['action' => 'ack', 'ids' => []])->assertSessionHasErrors('ids');
        $tooMany = array_map(fn () => (string) Str::uuid(), range(1, 101));
        $admin->post('/admin/outbound-operations/bulk', ['action' => 'ack', 'ids' => $tooMany])->assertSessionHasErrors('ids');
    }

    public function test_hide_superseded_marks_old_due_date_commands_but_keeps_the_newest(): void
    {
        $old = $this->operation('change_due_date', 'failed', ['last_error' => 'status=400']);
        FreshdeskOutboundOperation::query()->whereKey($old->operation_id)->update(['created_at' => now()->subHour()]);
        $newest = $this->operation('change_due_date', 'failed', ['last_error' => 'status=400']);
        $sync = $this->operation('sync_sla', 'failed', ['last_error' => 'status=400']);

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->post('/admin/outbound-operations/hide-superseded')
            ->assertSessionHas('success');

        $this->assertNotNull($old->fresh()->acknowledged_at);
        $this->assertStringContainsString('mới hơn', (string) $old->fresh()->acknowledged_note);
        $this->assertNull($newest->fresh()->acknowledged_at);
        $this->assertNull($sync->fresh()->acknowledged_at);
    }

    public function test_filters_by_operation_type_and_error_kind(): void
    {
        $this->operation('sync_sla', 'failed', ['last_error' => 'Freshdesk sync failed (status=405)', 'ticket_id' => 94010]);
        $this->operation('sync_sla', 'failed', ['last_error' => 'Freshdesk sync failed (status=503)', 'ticket_id' => 94011]);
        $this->operation('change_group', 'failed', ['last_error' => 'Freshdesk group failed (status=400)', 'ticket_id' => 94012]);
        $this->operation('sync_sla', 'failed', ['last_error' => 'Ticket is not tracked', 'ticket_id' => 94013]);
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->get('/admin/outbound-operations?kind=permanent')
            ->assertSee('94010')->assertSee('94012')->assertDontSee('94011')->assertDontSee('94013');
        $admin->get('/admin/outbound-operations?kind=transient')
            ->assertSee('94011')->assertDontSee('94010');
        $admin->get('/admin/outbound-operations?kind=unknown')
            ->assertSee('94013')->assertDontSee('94010');
        $admin->get('/admin/outbound-operations?type=change_group')
            ->assertSee('94012')->assertDontSee('94010');
        $admin->get('/admin/outbound-operations?type=drop_table')->assertSessionHasErrors('type');
    }

    public function test_the_full_error_and_payload_are_on_the_page_for_the_row_detail(): void
    {
        $this->operation('change_due_date', 'failed', [
            'last_error' => 'Freshdesk Due Date PUT failed: '.str_repeat('dài ', 120).'CUỐI',
            'payload' => ['new_due_date' => '2026-12-31T10:00:00Z'],
        ]);

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->get('/admin/outbound-operations')
            ->assertOk()
            ->assertSee('Lỗi đầy đủ')
            ->assertSee('CUỐI')
            ->assertSee('2026-12-31T10:00:00Z');
    }

    public function test_the_list_offers_selection_only_where_a_bulk_action_makes_sense(): void
    {
        $this->operation('sync_sla', 'failed', ['last_error' => 'status=400']);
        $this->operation('sync_sla', 'completed', ['completed_at' => now()]);
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->get('/admin/outbound-operations?state=failed')->assertSee('id="select-all"', false)->assertSee('Ẩn lệnh cũ');
        $admin->get('/admin/outbound-operations?state=completed')->assertDontSee('id="select-all"', false)->assertDontSee('id="bulk-form"', false);
    }

    private function ticket(int $ticketId): void
    {
        Ticket::create(['ticket_id' => $ticketId, 'status' => 'Open', 'priority' => 'High', 'fd_created_at' => '2026-11-20T08:00:00Z']);
    }

    private function operation(string $type, string $state, array $overrides = []): FreshdeskOutboundOperation
    {
        return FreshdeskOutboundOperation::create(array_merge([
            'operation_id' => (string) Str::uuid(),
            'idempotency_key' => "{$type}:bulk-test:".Str::uuid(),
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
