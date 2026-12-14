<?php

namespace Tests\Feature;

use App\Models\FreshdeskOutboundOperation;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\TicketDueDateChange;
use App\Models\TicketEvent;
use App\Services\Sla\DueDateChangedHandler;
use App\Services\Sla\HistoryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DueDateChangeAgentTest extends TestCase
{
    use RefreshDatabase;

    private function createTicketWithPolicy(int $ticketId = 20296): Ticket
    {
        SlaPolicy::create([
            'ticket_type' => 'VIP SLA',
            'priority' => 'Medium',
            'version' => 1,
            'total_seconds' => 14400,
            'l1_seconds' => 3600,
            'l2_seconds' => 3600,
            'l3_seconds' => 3600,
            'l4_seconds' => 3600,
            'rt_seconds' => 1800,
        ]);

        return Ticket::create([
            'ticket_id' => $ticketId,
            'subject' => 'Test Change Due Date Agent',
            'status' => 'Open',
            'priority' => 'Medium',
            'ticket_type' => 'VIP SLA',
            'fd_created_at' => Carbon::parse('2026-12-12T10:00:00Z'),
        ]);
    }

    private function createDueDateOperation(
        int $ticketId,
        string $newDueDate,
        ?string $agentName,
        ?int $agentId,
        string $createdAt
    ): FreshdeskOutboundOperation {
        $operation = FreshdeskOutboundOperation::create([
            'operation_id' => (string) Str::uuid(),
            'idempotency_key' => 'change-due-date:'.Str::uuid(),
            'ticket_id' => $ticketId,
            'operation_type' => 'change_due_date',
            'coalesce_key' => 'change_due_date',
            'generation' => 1,
            'sync_epoch' => 0,
            'operation_version' => 1,
            'payload' => [
                'new_due_date' => Carbon::parse($newDueDate)->utc()->toIso8601String(),
                'agent_name' => $agentName,
                'agent_id' => $agentId,
            ],
            'state' => 'completed',
            'available_at' => Carbon::parse($createdAt),
        ]);

        $operation->forceFill([
            'created_at' => Carbon::parse($createdAt),
            'updated_at' => Carbon::parse($createdAt),
        ])->save();

        return $operation;
    }

    private function createDueDateEvent(
        int $ticketId,
        string $newDueDate,
        string $eventTimestamp,
        string $actorName,
        int $actorId,
        array $customFields = []
    ): TicketEvent {
        return TicketEvent::create([
            'ticket_id' => $ticketId,
            'idempotency_key' => 'due-event:'.Str::uuid(),
            'event_type' => TicketEvent::EVENT_DUE_DATE_CHANGED,
            'event_data' => [
                'ticket_data' => [
                    'id' => $ticketId,
                    'priority' => 'Medium',
                    'due_by' => $newDueDate,
                    'custom_fields' => $customFields,
                ],
                'conversation_data' => [
                    'actor_id' => $actorId,
                    'actor_name' => $actorName,
                ],
            ],
            'field_changes' => [
                [
                    'field' => 'due_by',
                    'old_value' => null,
                    'new_value' => $newDueDate,
                ],
            ],
            'status' => TicketEvent::STATUS_PENDING,
            'attempt_count' => 0,
            'event_timestamp' => Carbon::parse($eventTimestamp),
            'received_at' => Carbon::parse($eventTimestamp),
        ]);
    }

    public function test_app_change_due_date_uses_submitting_agent_instead_of_api_key_owner(): void
    {
        $ticket = $this->createTicketWithPolicy(20296);

        $newDue = '2026-12-13T16:59:00Z';
        $this->createDueDateOperation(
            $ticket->ticket_id,
            $newDue,
            'Y Nguyen',
            2001,
            '2026-12-12T14:46:00Z'
        );

        $event = $this->createDueDateEvent(
            $ticket->ticket_id,
            $newDue,
            '2026-12-12T14:46:05Z',
            'Vi Tran',
            9999,
            [
                'cf_processing_mode' => 'due-driven',
                'cf_processing_phase' => 'Điều tra nguyên nhân',
            ]
        );

        app(DueDateChangedHandler::class)->handle(
            $ticket->ticket_id,
            $event->getTicketData(),
            $event->getFieldChanges(),
            $event
        );

        $change = TicketDueDateChange::where('ticket_id', $ticket->ticket_id)->firstOrFail();
        $this->assertSame('Y Nguyen', $change->agent_name);
        $this->assertSame(2001, $change->agent_id);

        $history = app(HistoryService::class)->buildTables($ticket->ticket_id);
        $this->assertCount(1, $history['due_date']);
        $this->assertSame('Y Nguyen', $history['due_date'][0]['agent']);
    }

    public function test_multiple_app_due_date_changes_match_each_agent_by_due_date(): void
    {
        $ticket = $this->createTicketWithPolicy(20297);

        $firstDue = '2026-12-13T16:59:00Z';
        $secondDue = '2026-12-14T19:59:00Z';

        // Both operations exist upfront (e.g. during replay) with different agents.
        $this->createDueDateOperation(
            $ticket->ticket_id,
            $firstDue,
            'Y Nguyen',
            2001,
            '2026-12-12T14:46:00Z'
        );
        $this->createDueDateOperation(
            $ticket->ticket_id,
            $secondDue,
            'An Le',
            2002,
            '2026-12-12T14:58:00Z'
        );

        $handler = app(DueDateChangedHandler::class);

        $firstEvent = $this->createDueDateEvent(
            $ticket->ticket_id,
            $firstDue,
            '2026-12-12T14:46:05Z',
            'Vi Tran',
            9999,
            [
                'cf_processing_mode' => 'due-driven',
                'cf_processing_phase' => 'Điều tra nguyên nhân',
            ]
        );
        $handler->handle(
            $ticket->ticket_id,
            $firstEvent->getTicketData(),
            $firstEvent->getFieldChanges(),
            $firstEvent
        );

        $secondEvent = $this->createDueDateEvent(
            $ticket->ticket_id,
            $secondDue,
            '2026-12-12T14:58:05Z',
            'Vi Tran',
            9999,
            [
                'cf_processing_mode' => 'due-driven',
                'cf_processing_phase' => 'Phát triển giải pháp',
                'cf_change_due_reason' => 'Chuyển giai đoạn xử lý',
            ]
        );
        $handler->handle(
            $ticket->ticket_id,
            $secondEvent->getTicketData(),
            $secondEvent->getFieldChanges(),
            $secondEvent
        );

        $changes = TicketDueDateChange::where('ticket_id', $ticket->ticket_id)
            ->orderBy('change_number')
            ->get();

        $this->assertCount(2, $changes);
        $this->assertSame('Y Nguyen', $changes[0]->agent_name);
        $this->assertSame(2001, $changes[0]->agent_id);
        $this->assertSame('An Le', $changes[1]->agent_name);
        $this->assertSame(2002, $changes[1]->agent_id);
    }

    public function test_direct_freshdesk_due_date_edit_falls_back_to_webhook_actor(): void
    {
        $ticket = $this->createTicketWithPolicy(20298);

        $firstDue = '2026-12-13T16:59:00Z';
        $this->createDueDateOperation(
            $ticket->ticket_id,
            $firstDue,
            'Y Nguyen',
            2001,
            '2026-12-12T14:46:00Z'
        );

        $handler = app(DueDateChangedHandler::class);

        $firstEvent = $this->createDueDateEvent(
            $ticket->ticket_id,
            $firstDue,
            '2026-12-12T14:46:05Z',
            'Vi Tran',
            9999,
            ['cf_processing_mode' => 'due-driven']
        );
        $handler->handle(
            $ticket->ticket_id,
            $firstEvent->getTicketData(),
            $firstEvent->getFieldChanges(),
            $firstEvent
        );

        // Second change performed directly in Freshdesk UI (no matching outbound op).
        $directDue = '2026-12-15T10:00:00Z';
        $directEvent = $this->createDueDateEvent(
            $ticket->ticket_id,
            $directDue,
            '2026-12-12T16:00:00Z',
            'Minh Tran',
            3003,
            ['cf_processing_mode' => 'due-driven']
        );
        $handler->handle(
            $ticket->ticket_id,
            $directEvent->getTicketData(),
            $directEvent->getFieldChanges(),
            $directEvent
        );

        $changes = TicketDueDateChange::where('ticket_id', $ticket->ticket_id)
            ->orderBy('change_number')
            ->get();

        $this->assertCount(2, $changes);
        $this->assertSame('Y Nguyen', $changes[0]->agent_name);
        $this->assertSame('Minh Tran', $changes[1]->agent_name);
        $this->assertSame(3003, $changes[1]->agent_id);
    }

    public function test_direct_edit_matching_stale_or_consumed_app_operation_does_not_reuse_old_agent(): void
    {
        $ticket = $this->createTicketWithPolicy(20299);
        $handler = app(DueDateChangedHandler::class);

        $firstDue = '2026-12-20T16:59:00Z';
        $this->createDueDateOperation(
            $ticket->ticket_id,
            $firstDue,
            'Y Nguyen',
            2001,
            '2026-12-10T10:00:00Z'
        );

        // 1. App change consumed on Dec 10.
        $firstEvent = $this->createDueDateEvent(
            $ticket->ticket_id,
            $firstDue,
            '2026-12-10T10:00:05Z',
            'Vi Tran',
            9999,
            ['cf_processing_mode' => 'due-driven']
        );
        $handler->handle($ticket->ticket_id, $firstEvent->getTicketData(), $firstEvent->getFieldChanges(), $firstEvent);

        // 2. Direct edit 30 minutes later to a different date.
        $secondEvent = $this->createDueDateEvent(
            $ticket->ticket_id,
            '2026-12-25T16:59:00Z',
            '2026-12-10T10:30:00Z',
            'Minh Tran',
            3003,
            ['cf_processing_mode' => 'due-driven']
        );
        $handler->handle($ticket->ticket_id, $secondEvent->getTicketData(), $secondEvent->getFieldChanges(), $secondEvent);

        // 3. Direct edit 1 hour later reverting to the same date as step 1 (still inside 5h window, but already consumed).
        $revertSameDayEvent = $this->createDueDateEvent(
            $ticket->ticket_id,
            $firstDue,
            '2026-12-10T11:00:00Z',
            'Minh Tran',
            3003,
            ['cf_processing_mode' => 'due-driven']
        );
        $handler->handle($ticket->ticket_id, $revertSameDayEvent->getTicketData(), $revertSameDayEvent->getFieldChanges(), $revertSameDayEvent);

        // 4. Direct edit 2 days later to a different date, then back to firstDue (outside 5h window).
        $laterOtherEvent = $this->createDueDateEvent(
            $ticket->ticket_id,
            '2026-12-26T16:59:00Z',
            '2026-12-12T10:00:00Z',
            'Lan Pham',
            4004,
            ['cf_processing_mode' => 'due-driven']
        );
        $handler->handle($ticket->ticket_id, $laterOtherEvent->getTicketData(), $laterOtherEvent->getFieldChanges(), $laterOtherEvent);

        $laterRevertEvent = $this->createDueDateEvent(
            $ticket->ticket_id,
            $firstDue,
            '2026-12-12T14:00:00Z',
            'Lan Pham',
            4004,
            ['cf_processing_mode' => 'due-driven']
        );
        $handler->handle($ticket->ticket_id, $laterRevertEvent->getTicketData(), $laterRevertEvent->getFieldChanges(), $laterRevertEvent);

        $changes = TicketDueDateChange::where('ticket_id', $ticket->ticket_id)
            ->orderBy('change_number')
            ->get();

        $this->assertCount(5, $changes);
        $this->assertSame('Y Nguyen', $changes[0]->agent_name);
        $this->assertSame('Minh Tran', $changes[2]->agent_name);
        $this->assertSame(3003, $changes[2]->agent_id);
        $this->assertSame('Lan Pham', $changes[4]->agent_name);
        $this->assertSame(4004, $changes[4]->agent_id);
    }
}
