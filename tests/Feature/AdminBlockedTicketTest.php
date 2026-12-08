<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketLogicOutbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminBlockedTicketTest extends TestCase
{
    use RefreshDatabase;

    private const TICKET_ID = 90500;

    protected function setUp(): void
    {
        parent::setUp();

        Ticket::create([
            'ticket_id' => self::TICKET_ID,
            'status' => 'Open',
            'priority' => 'High',
            'fd_created_at' => '2026-11-20T08:00:00Z',
        ]);
    }

    public function test_viewer_cannot_open_or_use_the_page(): void
    {
        $event = $this->event('failed');
        $this->outbox('blocked');

        $this->asAdmin(AdminUser::ROLE_VIEWER)->get('/admin/blocked-tickets')->assertForbidden();
        $this->asAdmin(AdminUser::ROLE_VIEWER)->post('/admin/blocked-tickets/'.self::TICKET_ID.'/unblock')->assertForbidden();

        $this->assertSame('failed', $event->fresh()->status);
    }

    public function test_manager_sees_the_blocked_ticket_with_its_error(): void
    {
        $this->event('failed', ['last_error' => 'CHECK constraint violated']);
        $this->event('failed');
        $this->outbox('blocked');

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->get('/admin/blocked-tickets')
            ->assertOk()
            ->assertSee((string) self::TICKET_ID)
            ->assertSee('CHECK constraint violated')
            ->assertSee('Gỡ chặn');
    }

    public function test_both_sync_views_share_one_tab_bar_with_the_blocked_count(): void
    {
        $this->event('failed');
        $this->event('failed');
        $this->outbox('blocked');
        $admin = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);

        $admin->get('/admin/outbound-operations')
            ->assertOk()
            ->assertSee('Lệnh gửi Freshdesk')
            ->assertSee('Ticket bị chặn');
        $admin->get('/admin/blocked-tickets')
            ->assertOk()
            ->assertSee('Lệnh gửi Freshdesk')
            ->assertSee('Ticket bị chặn');
    }

    public function test_page_is_empty_when_nothing_is_blocked(): void
    {
        $this->event('processed');

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->get('/admin/blocked-tickets')
            ->assertOk()
            ->assertSee('Không có ticket nào bị chặn');
    }

    public function test_unblock_puts_failed_events_back_to_pending_and_reopens_the_outbox(): void
    {
        $failedA = $this->event('failed', ['last_error' => 'boom', 'attempt_count' => 4]);
        $failedB = $this->event('failed', ['last_error' => 'boom', 'attempt_count' => 4]);
        $processed = $this->event('processed');
        $this->outbox('blocked', ['last_error' => 'boom']);

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->from('/admin/blocked-tickets')
            ->post('/admin/blocked-tickets/'.self::TICKET_ID.'/unblock')
            ->assertRedirect('/admin/blocked-tickets')
            ->assertSessionHas('success');

        foreach ([$failedA, $failedB] as $event) {
            $fresh = $event->fresh();
            $this->assertSame('pending', $fresh->status);
            $this->assertSame(0, $fresh->attempt_count);
            $this->assertNull($fresh->last_error);
        }
        $this->assertSame('processed', $processed->fresh()->status);

        $outbox = TicketLogicOutbox::query()->where('ticket_id', self::TICKET_ID)->sole();
        $this->assertSame('ready', $outbox->state);
        $this->assertSame('normal', $outbox->dispatch_kind);
        $this->assertNull($outbox->lease_token);
        $this->assertNull($outbox->last_error);

        $audit = AdminAuditLog::query()->where('action', 'blocked_ticket.unblock')->sole();
        $this->assertSame(self::TICKET_ID, $audit->entity_id);
        $this->assertSame(2, $audit->new_values['events_reset']);
    }

    public function test_unblock_creates_the_outbox_when_it_is_missing(): void
    {
        $this->event('failed', ['logic_generation' => 3]);

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->post('/admin/blocked-tickets/'.self::TICKET_ID.'/unblock')
            ->assertSessionHas('success');

        $outbox = TicketLogicOutbox::query()->where('ticket_id', self::TICKET_ID)->sole();
        $this->assertSame('ready', $outbox->state);
        $this->assertSame(3, $outbox->requested_generation);
    }

    public function test_ticket_without_failed_events_is_rejected(): void
    {
        $this->event('processed');
        $this->outbox('completed');

        $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
            ->post('/admin/blocked-tickets/'.self::TICKET_ID.'/unblock')
            ->assertSessionHas('error');

        $this->assertSame('completed', TicketLogicOutbox::query()->sole()->state);
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'blocked_ticket.unblock')->count());
    }

    public function test_ticket_in_replay_is_not_unblocked_here(): void
    {
        $event = $this->event('failed');
        $this->outbox('blocked', ['dispatch_kind' => 'replay']);

        $page = $this->asAdmin(AdminUser::ROLE_SLA_MANAGER);
        $page->get('/admin/blocked-tickets')->assertOk()->assertSee('Đang tái xử lý');
        $page->post('/admin/blocked-tickets/'.self::TICKET_ID.'/unblock')->assertSessionHas('error');

        $this->assertSame('failed', $event->fresh()->status);
        $this->assertSame('blocked', TicketLogicOutbox::query()->sole()->state);
    }

    public function test_ticket_being_processed_is_not_unblocked(): void
    {
        $event = $this->event('failed');
        $this->outbox('blocked');
        $held = Cache::lock('ticket_processing:'.self::TICKET_ID, 30);
        $this->assertTrue($held->get());

        try {
            $this->asAdmin(AdminUser::ROLE_SLA_MANAGER)
                ->post('/admin/blocked-tickets/'.self::TICKET_ID.'/unblock')
                ->assertSessionHas('error');
        } finally {
            $held->release();
        }

        $this->assertSame('failed', $event->fresh()->status);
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
        ]);
    }

    private function event(string $status, array $overrides = []): TicketEvent
    {
        return TicketEvent::create(array_merge([
            'ticket_id' => self::TICKET_ID,
            'idempotency_key' => 'blocked-test:'.Str::uuid(),
            'event_type' => TicketEvent::EVENT_STATUS_CHANGED,
            'event_data' => ['ticket_data' => []],
            'field_changes' => [],
            'status' => $status,
            'event_timestamp' => '2026-12-07T10:00:00Z',
            'received_at' => '2026-12-07T10:00:00Z',
            'logic_generation' => 1,
        ], $overrides));
    }

    private function outbox(string $state, array $overrides = []): TicketLogicOutbox
    {
        return TicketLogicOutbox::create(array_merge([
            'ticket_id' => self::TICKET_ID,
            'state' => $state,
            'dispatch_kind' => 'normal',
            'requested_generation' => 1,
            'acked_generation' => 0,
            'sync_epoch' => 0,
            'available_at' => now()->subMinute(),
        ], $overrides));
    }
}
