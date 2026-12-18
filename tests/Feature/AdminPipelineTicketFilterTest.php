<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\FreshdeskOutboundOperation;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketSyncSuspension;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminPipelineTicketFilterTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): self
    {
        $admin = AdminUser::firstOrCreate(
            ['username' => 'pipeline_admin'],
            [
                'name' => 'Test Admin',
                'email' => 'pipeline_admin@example.test',
                'password' => 'secret123456',
                'role' => AdminUser::ROLE_SUPER_ADMIN,
                'is_active' => true,
            ]
        );

        return $this->withSession([
            'admin_logged_in' => true,
            'admin_user_id' => $admin->id,
            'admin_user' => $admin->username,
            'admin_username' => $admin->username,
            'admin_role' => $admin->role,
        ]);
    }

    private function createTicket(int $ticketId): void
    {
        Ticket::firstOrCreate(
            ['ticket_id' => $ticketId],
            [
                'subject' => "Ticket #{$ticketId}",
                'status' => 'Open',
                'priority' => 'High',
                'ticket_type' => 'VIP SLA',
                'fd_created_at' => now()->subHour(),
            ]
        );
    }

    private function createEvent(int $ticketId, string $status): void
    {
        $this->createTicket($ticketId);

        TicketEvent::create([
            'ticket_id' => $ticketId,
            'idempotency_key' => 'evt:'.Str::uuid(),
            'event_type' => TicketEvent::EVENT_STATUS_CHANGED,
            'event_data' => ['ticket_data' => []],
            'field_changes' => [],
            'status' => $status,
            'attempt_count' => $status === TicketEvent::STATUS_FAILED ? 4 : 0,
            'last_error' => $status === TicketEvent::STATUS_FAILED ? 'Test error' : null,
            'event_timestamp' => now(),
            'received_at' => now(),
        ]);
    }

    private function createOperation(int $ticketId, string $state, ?string $lastError = null, bool $completedNow = false): void
    {
        $this->createTicket($ticketId);

        FreshdeskOutboundOperation::create([
            'operation_id' => (string) Str::uuid(),
            'idempotency_key' => 'op:'.Str::uuid(),
            'ticket_id' => $ticketId,
            'operation_type' => 'sync_sla',
            'coalesce_key' => 'sync_sla',
            'generation' => 1,
            'sync_epoch' => 0,
            'operation_version' => 1,
            'payload' => ['ticket_id' => $ticketId],
            'state' => $state,
            'last_error' => $lastError,
            'available_at' => now(),
            'completed_at' => $completedNow ? now() : null,
        ]);
    }

    public function test_logic_pipeline_filters_by_ticket_id_and_returns_ticket_counts(): void
    {
        $this->createEvent(19895, TicketEvent::STATUS_PENDING);
        $this->createEvent(19895, TicketEvent::STATUS_FAILED);
        $this->createEvent(19895, TicketEvent::STATUS_FAILED);
        $this->createEvent(20001, TicketEvent::STATUS_PENDING);
        $this->createEvent(20001, TicketEvent::STATUS_FAILED);

        $response = $this->actingAsAdmin()
            ->getJson('/admin/pipeline/logic/pending?ticket_id=19895');

        $response->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('ticket_id', '19895')
            ->assertJsonPath('items.0.ticket_id', 19895)
            ->assertJsonPath('ticket_counts', [
                'pending' => 1,
                'queued' => 0,
                'processing' => 0,
                'failed' => 2,
                'blocked' => 1,
            ]);

        $failedResponse = $this->actingAsAdmin()
            ->getJson('/admin/pipeline/logic/failed?ticket_id=19895');

        $failedResponse->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('items.0.ticket_id', 19895)
            ->assertJsonPath('items.0.badge.tone', 'rose');

        $blockedResponse = $this->actingAsAdmin()
            ->getJson('/admin/pipeline/logic/blocked?ticket_id=19895');

        $blockedResponse->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.ticket_id', 19895);
    }

    public function test_outbound_pipeline_filters_by_ticket_id_returns_counts_and_hides_bulk_retry(): void
    {
        $this->createOperation(19895, 'failed', 'HTTP 400');
        $this->createOperation(19895, 'completed', null, true);
        $this->createOperation(20001, 'failed', 'HTTP 400');

        TicketSyncSuspension::create([
            'ticket_id' => 19895,
            'reason' => 'Manual stop',
            'http_status' => 404,
            'suspended_by' => 'admin',
            'suspended_at' => now(),
        ]);

        // Unfiltered failed tab shows bulk retry button and returns both tickets.
        $unfiltered = $this->actingAsAdmin()
            ->getJson('/admin/pipeline/outbound/failed');

        $unfiltered->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('ticket_id', null)
            ->assertJsonPath('ticket_counts', null)
            ->assertJsonCount(1, 'tab_actions');

        // Filtered failed tab returns only ticket 19895, hides bulk retry, and includes per-tab counts.
        $filtered = $this->actingAsAdmin()
            ->getJson('/admin/pipeline/outbound/failed?ticket_id=19895');

        $filtered->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('ticket_id', '19895')
            ->assertJsonPath('items.0.ticket_id', 19895)
            ->assertJsonCount(0, 'tab_actions')
            ->assertJsonPath('ticket_counts', [
                'waiting' => 0,
                'retrying' => 0,
                'running' => 0,
                'failed' => 1,
                'suspended' => 1,
                'completed' => 1,
            ]);

        // Filtered suspended tab matches ticket 19895 only.
        $suspended = $this->actingAsAdmin()
            ->getJson('/admin/pipeline/outbound/suspended?ticket_id=19895');

        $suspended->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.ticket_id', 19895);
    }

    public function test_invalid_ticket_id_query_is_ignored(): void
    {
        $this->createEvent(19895, TicketEvent::STATUS_PENDING);
        $this->createEvent(20001, TicketEvent::STATUS_PENDING);

        $response = $this->actingAsAdmin()
            ->getJson('/admin/pipeline/logic/pending?ticket_id=abc');

        $response->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('ticket_id', null)
            ->assertJsonPath('ticket_counts', null);
    }

    public function test_outbound_operations_page_shows_status_column_and_all_state_filter(): void
    {
        $this->createOperation(19895, 'failed', 'HTTP 400');
        $this->createOperation(19895, 'ready', 'Temporary 503');
        $this->createOperation(19895, 'completed', null, true);

        $response = $this->actingAsAdmin()
            ->get('/admin/outbound-operations?state=all&ticket_id=19895');

        $response->assertOk()
            ->assertSee('Trạng thái')
            ->assertSee('Thất bại chưa xử lý')
            ->assertSee('Đang chờ thử lại')
            ->assertSee('Hoàn tất');
    }

    public function test_error_groups_page_shows_all_tickets_and_filters_by_ticket_id(): void
    {
        foreach ([20277, 20247, 99001, 99002, 99005, 99006] as $id) {
            $this->createOperation($id, 'failed', "Freshdesk sync failed for ticket {$id} (reason: ticket_not_found_or_no_access, status=404)");
        }
        $this->createOperation(20299, 'failed', 'Freshdesk sync failed for ticket 20299 (reason: server_error, status=500): boom');

        $all = $this->actingAsAdmin()->get('/admin/outbound-operations/error-groups');
        $all->assertOk()
            ->assertDontSee('Ví dụ ticket')
            ->assertSee('99006')
            ->assertSee('20277')
            ->assertSee('20299');

        $filtered = $this->actingAsAdmin()->get('/admin/outbound-operations/error-groups?ticket_id=99006');
        $filtered->assertOk()
            ->assertSee('99006')
            ->assertSee('20277')
            ->assertDontSee('20299');
    }

    public function test_suspended_tickets_page_filters_by_ticket_id(): void
    {
        foreach ([19990, 19991] as $id) {
            $this->createTicket($id);
            TicketSyncSuspension::create([
                'ticket_id' => $id,
                'reason' => "Stopped {$id}",
                'http_status' => 404,
                'suspended_by' => 'admin',
                'suspended_at' => now(),
            ]);
        }

        $response = $this->actingAsAdmin()->get('/admin/ticket-sync-suspensions?ticket_id=19990');
        $response->assertOk()
            ->assertSee('Stopped 19990')
            ->assertDontSee('Stopped 19991');
    }
}
