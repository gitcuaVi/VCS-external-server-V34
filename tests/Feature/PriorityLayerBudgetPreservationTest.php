<?php

namespace Tests\Feature;

use App\Models\FreshdeskGroup;
use App\Models\FreshdeskOutboundOperation;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketGroupMetric;
use App\Services\Queue\FreshdeskOutboundService;
use App\Services\Sla\AppTimerSyncService;
use App\Services\SlaCalculationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PriorityLayerBudgetPreservationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'freshdesk.priority_extra_time_enabled' => true,
            'freshdesk.initial_priority_window_seconds' => 60,
        ]);

        FreshdeskGroup::create([
            'group_id' => '101',
            'name' => 'L1 Support',
            'main_layer' => 'L1',
            'is_active' => true,
        ]);

        SlaPolicy::create([
            'ticket_type' => 'VIP SLA',
            'priority' => 'Medium',
            'version' => 1,
            'total_seconds' => 172800,
            'l1_seconds' => 14400,
            'l2_seconds' => 28800,
            'l3_seconds' => 57600,
            'l4_seconds' => 72000,
            'rt_seconds' => 3600,
        ]);

        SlaPolicy::create([
            'ticket_type' => 'VIP SLA',
            'priority' => 'High',
            'version' => 1,
            'total_seconds' => 86400,
            'l1_seconds' => 7200,
            'l2_seconds' => 14400,
            'l3_seconds' => 28800,
            'l4_seconds' => 36000,
            'rt_seconds' => 1800,
        ]);

        SlaPolicy::create([
            'ticket_type' => 'VIP SLA',
            'priority' => 'Urgent',
            'version' => 1,
            'total_seconds' => 28800,
            'l1_seconds' => 1800,
            'l2_seconds' => 3600,
            'l3_seconds' => 7200,
            'l4_seconds' => 16200,
            'rt_seconds' => 900,
        ]);
    }

    private function createEvent(
        int $ticketId,
        string $eventType,
        string $timestamp,
        array $ticketData,
        array $changes = []
    ): TicketEvent {
        if ($eventType === TicketEvent::EVENT_TICKET_CREATED) {
            Ticket::firstOrCreate(
                ['ticket_id' => $ticketId],
                [
                    'subject' => $ticketData['subject'] ?? 'Test Ticket',
                    'status' => $ticketData['status'] ?? 'Open',
                    'priority' => $ticketData['priority'] ?? 'High',
                    'ticket_type' => $ticketData['ticket_type'] ?? 'VIP SLA',
                    'group_id' => $ticketData['group_id'] ?? '101',
                    'fd_created_at' => Carbon::parse($ticketData['created_at'] ?? $timestamp),
                ]
            );
        }

        return TicketEvent::create([
            'ticket_id' => $ticketId,
            'idempotency_key' => $eventType.':'.Str::uuid(),
            'event_type' => $eventType,
            'event_data' => ['ticket_data' => $ticketData],
            'field_changes' => $changes,
            'status' => TicketEvent::STATUS_PENDING,
            'attempt_count' => 0,
            'event_timestamp' => Carbon::parse($timestamp),
            'received_at' => Carbon::parse($timestamp),
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function layerBudgets(int $ticketId): array
    {
        return TicketGroupMetric::query()
            ->where('ticket_id', $ticketId)
            ->whereNull('group_id')
            ->pluck('total_seconds', 'layer')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    public function test_uc1_preserves_layer_budgets_even_when_status_event_runs_after_webhook_saved_new_priority(): void
    {
        $sla = app(SlaCalculationService::class);
        $ticketId = 20297;

        $createdEvent = $this->createEvent($ticketId, TicketEvent::EVENT_TICKET_CREATED, '2026-12-12T09:00:00Z', [
            'id' => $ticketId,
            'subject' => 'Ticket 20297 reproduction',
            'status' => 'Open',
            'priority' => 'High',
            'ticket_type' => 'VIP SLA',
            'group_id' => '101',
            'created_at' => '2026-12-12T09:00:00Z',
        ]);
        $sla->handleTicketCreated($ticketId, $createdEvent->getTicketData(), $createdEvent);

        // Simulate WebhookController saving priority="Urgent" from the priority_changed
        // webhook before the logic worker processes status_changed + priority_changed.
        Ticket::where('ticket_id', $ticketId)->update(['priority' => 'Urgent']);

        $statusEvent = $this->createEvent(
            $ticketId,
            TicketEvent::EVENT_STATUS_CHANGED,
            '2026-12-12T10:00:00Z',
            ['id' => $ticketId, 'status' => 'Processing', 'priority' => 'High'],
            [['field' => 'status', 'old_value' => 'Open', 'new_value' => 'Processing']]
        );
        $sla->handleStatusChanged($ticketId, $statusEvent->getTicketData(), $statusEvent->getFieldChanges(), $statusEvent);

        $priorityEvent = $this->createEvent(
            $ticketId,
            TicketEvent::EVENT_PRIORITY_CHANGED,
            '2026-12-12T10:00:01Z',
            ['id' => $ticketId, 'status' => 'Processing', 'priority' => 'Urgent'],
            [['field' => 'priority', 'old_value' => 'High', 'new_value' => 'Urgent']]
        );
        $sla->handlePriorityChanged($ticketId, $priorityEvent->getTicketData(), $priorityEvent->getFieldChanges(), $priorityEvent);

        $dueEvent = $this->createEvent(
            $ticketId,
            TicketEvent::EVENT_DUE_DATE_CHANGED,
            '2026-12-12T10:00:02Z',
            ['id' => $ticketId, 'priority' => 'Urgent', 'due_by' => '2026-12-12T17:00:00Z'],
            [['field' => 'due_by', 'old_value' => '2026-12-13T09:00:00Z', 'new_value' => '2026-12-12T17:00:00Z']]
        );
        $sla->handleDueDateChanged($ticketId, $dueEvent->getTicketData(), $dueEvent->getFieldChanges(), $dueEvent);

        // Layer budgets must stay at High policy values, not Urgent.
        $this->assertSame([
            'L1' => 7200,
            'L2' => 14400,
            'L3' => 28800,
            'L4' => 36000,
        ], $this->layerBudgets($ticketId));

        $l1Used = (int) TicketGroupMetric::where('ticket_id', $ticketId)
            ->where('layer', 'L1')
            ->whereNull('group_id')
            ->value('used_seconds');
        $this->assertGreaterThanOrEqual(3600, $l1Used);

        // Must never push due_by back to Freshdesk for priority changes.
        $this->assertSame(
            0,
            FreshdeskOutboundOperation::where('ticket_id', $ticketId)
                ->where('operation_type', FreshdeskOutboundService::SYNC_PRIORITY_DUE)
                ->count()
        );

        // cf_timer_history must carry the Extra Time deadline & effective SLA for the UI.
        $compact = app(AppTimerSyncService::class)->generateCompactJson(
            Ticket::where('ticket_id', $ticketId)->firstOrFail()
        );
        $this->assertSame('2026-12-12T14:00:01Z', $compact['db']);
        $this->assertSame(18001 * 1000, $compact['ttr']['at']);
        $this->assertSame(14400 * 1000, $compact['et']['et']);
    }

    public function test_uc2_upgrade_after_overdue_preserves_layer_budgets(): void
    {
        $sla = app(SlaCalculationService::class);
        $ticketId = 20298;

        $createdEvent = $this->createEvent($ticketId, TicketEvent::EVENT_TICKET_CREATED, '2026-12-10T09:00:00Z', [
            'id' => $ticketId,
            'subject' => 'UC-2 test',
            'status' => 'Open',
            'priority' => 'High',
            'ticket_type' => 'VIP SLA',
            'group_id' => '101',
            'created_at' => '2026-12-10T09:00:00Z',
        ]);
        $sla->handleTicketCreated($ticketId, $createdEvent->getTicketData(), $createdEvent);

        // 30 hours later (> 24h High SLA => previous stage failed).
        $priorityEvent = $this->createEvent(
            $ticketId,
            TicketEvent::EVENT_PRIORITY_CHANGED,
            '2026-12-11T15:00:00Z',
            ['id' => $ticketId, 'status' => 'Open', 'priority' => 'Urgent'],
            [['field' => 'priority', 'old_value' => 'High', 'new_value' => 'Urgent']]
        );
        $sla->handlePriorityChanged($ticketId, $priorityEvent->getTicketData(), $priorityEvent->getFieldChanges(), $priorityEvent);

        // Freshdesk recalculates due_by and sends due_date_changed.
        $dueEvent = $this->createEvent(
            $ticketId,
            TicketEvent::EVENT_DUE_DATE_CHANGED,
            '2026-12-11T15:00:01Z',
            ['id' => $ticketId, 'priority' => 'Urgent', 'due_by' => '2026-12-10T17:00:00Z'],
            [['field' => 'due_by', 'old_value' => '2026-12-11T09:00:00Z', 'new_value' => '2026-12-10T17:00:00Z']]
        );
        $sla->handleDueDateChanged($ticketId, $dueEvent->getTicketData(), $dueEvent->getFieldChanges(), $dueEvent);

        // Subsequent status change must also keep the preserved High Layer budgets.
        $statusEvent = $this->createEvent(
            $ticketId,
            TicketEvent::EVENT_STATUS_CHANGED,
            '2026-12-11T15:05:00Z',
            ['id' => $ticketId, 'status' => 'Processing', 'priority' => 'Urgent'],
            [['field' => 'status', 'old_value' => 'Open', 'new_value' => 'Processing']]
        );
        $sla->handleStatusChanged($ticketId, $statusEvent->getTicketData(), $statusEvent->getFieldChanges(), $statusEvent);

        $this->assertSame([
            'L1' => 7200,
            'L2' => 14400,
            'L3' => 28800,
            'L4' => 36000,
        ], $this->layerBudgets($ticketId));

        // UC-2 must also keep the previous Due Date and effective SLA in DB
        // (not overwritten by Freshdesk's due_date_changed) and never enqueue sync_priority_due.
        $ttr = Ticket::where('ticket_id', $ticketId)->firstOrFail()->getOrCreateTtrMetric();
        $this->assertSame(86400, (int) $ttr->total_seconds);
        $this->assertSame('2026-12-11T09:00:00Z', $ttr->latest_due_date_ttr->utc()->toIso8601ZuluString());
        $this->assertSame(
            0,
            FreshdeskOutboundOperation::where('ticket_id', $ticketId)
                ->where('operation_type', FreshdeskOutboundService::SYNC_PRIORITY_DUE)
                ->count()
        );
    }

    public function test_uc4_downgrade_after_overdue_preserves_layer_budgets(): void
    {
        $sla = app(SlaCalculationService::class);
        $ticketId = 20299;

        $createdEvent = $this->createEvent($ticketId, TicketEvent::EVENT_TICKET_CREATED, '2026-12-10T09:00:00Z', [
            'id' => $ticketId,
            'subject' => 'UC-4 test',
            'status' => 'Open',
            'priority' => 'Urgent',
            'ticket_type' => 'VIP SLA',
            'group_id' => '101',
            'created_at' => '2026-12-10T09:00:00Z',
        ]);
        $sla->handleTicketCreated($ticketId, $createdEvent->getTicketData(), $createdEvent);

        // 10 hours later (> 8h Urgent SLA => previous stage failed).
        $priorityEvent = $this->createEvent(
            $ticketId,
            TicketEvent::EVENT_PRIORITY_CHANGED,
            '2026-12-10T19:00:00Z',
            ['id' => $ticketId, 'status' => 'Open', 'priority' => 'High'],
            [['field' => 'priority', 'old_value' => 'Urgent', 'new_value' => 'High']]
        );
        $sla->handlePriorityChanged($ticketId, $priorityEvent->getTicketData(), $priorityEvent->getFieldChanges(), $priorityEvent);

        $dueEvent = $this->createEvent(
            $ticketId,
            TicketEvent::EVENT_DUE_DATE_CHANGED,
            '2026-12-10T19:00:01Z',
            ['id' => $ticketId, 'priority' => 'High', 'due_by' => '2026-12-11T09:00:00Z'],
            [['field' => 'due_by', 'old_value' => '2026-12-10T17:00:00Z', 'new_value' => '2026-12-11T09:00:00Z']]
        );
        $sla->handleDueDateChanged($ticketId, $dueEvent->getTicketData(), $dueEvent->getFieldChanges(), $dueEvent);

        $this->assertSame([
            'L1' => 1800,
            'L2' => 3600,
            'L3' => 7200,
            'L4' => 16200,
        ], $this->layerBudgets($ticketId));
    }

    public function test_uc3_downgrade_after_uc1_while_still_passing_reallocates_layers_and_keeps_used_time(): void
    {
        $sla = app(SlaCalculationService::class);
        $ticketId = 20300;

        $createdEvent = $this->createEvent($ticketId, TicketEvent::EVENT_TICKET_CREATED, '2026-12-12T09:00:00Z', [
            'id' => $ticketId,
            'subject' => 'UC-1 then UC-3 test',
            'status' => 'Open',
            'priority' => 'High',
            'ticket_type' => 'VIP SLA',
            'group_id' => '101',
            'created_at' => '2026-12-12T09:00:00Z',
        ]);
        $sla->handleTicketCreated($ticketId, $createdEvent->getTicketData(), $createdEvent);

        // 1 hour later: High -> Urgent (UC-1, Extra Time granted, keeps High Layer budgets).
        $upgradeEvent = $this->createEvent(
            $ticketId,
            TicketEvent::EVENT_PRIORITY_CHANGED,
            '2026-12-12T10:00:00Z',
            ['id' => $ticketId, 'status' => 'Open', 'priority' => 'Urgent'],
            [['field' => 'priority', 'old_value' => 'High', 'new_value' => 'Urgent']]
        );
        $sla->handlePriorityChanged($ticketId, $upgradeEvent->getTicketData(), $upgradeEvent->getFieldChanges(), $upgradeEvent);

        $this->assertSame([
            'L1' => 7200,
            'L2' => 14400,
            'L3' => 28800,
            'L4' => 36000,
        ], $this->layerBudgets($ticketId));

        // 1 hour later (still passing UC-1 stage): Urgent -> Medium (UC-3, no Extra Time).
        $downgradeEvent = $this->createEvent(
            $ticketId,
            TicketEvent::EVENT_PRIORITY_CHANGED,
            '2026-12-12T11:00:00Z',
            ['id' => $ticketId, 'status' => 'Open', 'priority' => 'Medium'],
            [['field' => 'priority', 'old_value' => 'Urgent', 'new_value' => 'Medium']]
        );
        $sla->handlePriorityChanged($ticketId, $downgradeEvent->getTicketData(), $downgradeEvent->getFieldChanges(), $downgradeEvent);

        // Layer budgets must now be reallocated to Medium standard SLA.
        $this->assertSame([
            'L1' => 14400,
            'L2' => 28800,
            'L3' => 57600,
            'L4' => 72000,
        ], $this->layerBudgets($ticketId));

        // Used time must be preserved cumulatively (2 hours = 7200s), never reset.
        $l1Used = (int) TicketGroupMetric::where('ticket_id', $ticketId)
            ->where('layer', 'L1')
            ->whereNull('group_id')
            ->value('used_seconds');
        $this->assertSame(7200, $l1Used);

        // Moving to UC-3 (no Extra Time) must hide both TTR and RT Extra Time tooltips.
        $compact = app(AppTimerSyncService::class)->generateCompactJson(
            Ticket::where('ticket_id', $ticketId)->firstOrFail()
        );
        $this->assertNull($compact['et']['et']);
        $this->assertNull($compact['et']['ret']);
    }

    public function test_extra_time_tooltip_persists_across_closed_and_manual_reopen_until_next_stage(): void
    {
        $sla = app(SlaCalculationService::class);
        $sync = app(AppTimerSyncService::class);
        $ticketId = 20301;

        $createdEvent = $this->createEvent($ticketId, TicketEvent::EVENT_TICKET_CREATED, '2026-12-12T09:00:00Z', [
            'id' => $ticketId,
            'subject' => 'Tooltip Closed -> Processing test',
            'status' => 'Open',
            'priority' => 'High',
            'ticket_type' => 'VIP SLA',
            'group_id' => '101',
            'created_at' => '2026-12-12T09:00:00Z',
        ]);
        $sla->handleTicketCreated($ticketId, $createdEvent->getTicketData(), $createdEvent);

        // 10 minutes later: both TTR (14400s) and RT (450s) are granted Extra Time.
        $upgradeEvent = $this->createEvent(
            $ticketId,
            TicketEvent::EVENT_PRIORITY_CHANGED,
            '2026-12-12T09:10:00Z',
            ['id' => $ticketId, 'status' => 'Processing', 'priority' => 'Urgent'],
            [['field' => 'priority', 'old_value' => 'High', 'new_value' => 'Urgent']]
        );
        $sla->handlePriorityChanged($ticketId, $upgradeEvent->getTicketData(), $upgradeEvent->getFieldChanges(), $upgradeEvent);

        // Close the ticket without agent reply: both TTR and RT Extra Time tooltips must persist.
        $closeEvent = $this->createEvent(
            $ticketId,
            TicketEvent::EVENT_STATUS_CHANGED,
            '2026-12-12T10:00:00Z',
            ['id' => $ticketId, 'status' => 'Closed', 'priority' => 'Urgent'],
            [['field' => 'status', 'old_value' => 'Processing', 'new_value' => 'Closed']]
        );
        $sla->handleStatusChanged($ticketId, $closeEvent->getTicketData(), $closeEvent->getFieldChanges(), $closeEvent);

        $compactAfterClose = $sync->generateCompactJson(
            Ticket::where('ticket_id', $ticketId)->firstOrFail()
        );
        $this->assertSame(14400 * 1000, $compactAfterClose['et']['et']);
        $this->assertSame(450 * 1000, $compactAfterClose['et']['ret']);
        $this->assertSame(900 * 1000, $compactAfterClose['et']['rsg']);
        $this->assertSame(600 * 1000, $compactAfterClose['et']['rpu']);

        // Manually move Closed -> Processing: both tooltips must stay visible.
        $reopenManualEvent = $this->createEvent(
            $ticketId,
            TicketEvent::EVENT_STATUS_CHANGED,
            '2026-12-12T11:00:00Z',
            ['id' => $ticketId, 'status' => 'Processing', 'priority' => 'Urgent'],
            [['field' => 'status', 'old_value' => 'Closed', 'new_value' => 'Processing']]
        );
        $sla->handleStatusChanged($ticketId, $reopenManualEvent->getTicketData(), $reopenManualEvent->getFieldChanges(), $reopenManualEvent);

        $compactAfterManualReopen = $sync->generateCompactJson(
            Ticket::where('ticket_id', $ticketId)->firstOrFail()
        );
        $this->assertSame(14400 * 1000, $compactAfterManualReopen['et']['et']);
        $this->assertSame(450 * 1000, $compactAfterManualReopen['et']['ret']);
        $this->assertSame('2026-12-12T14:10:00Z', $compactAfterManualReopen['et']['dn']);
    }
}
