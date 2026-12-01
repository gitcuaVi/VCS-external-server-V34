<?php

namespace Tests\Feature;

use App\Jobs\ExecuteFreshdeskOutboundOperationJob;
use App\Models\FreshdeskOutboundOperation;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketSlaStage;
use App\Models\TicketSlaStageMetric;
use App\Services\FreshdeskApiService;
use App\Services\Queue\FreshdeskOutboundService;
use App\Services\SlaCalculationService;
use App\Services\Sla\AppTimerSyncService;
use App\Services\Sla\DueDateChangedHandler;
use App\Services\Sla\HistoryService;
use App\Services\Sla\PriorityChangedHandler;
use App\Services\Sla\TimerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Release 2, PRIORITY_EXTRA_TIME_ENABLED = true (BRD BR-PRI-03, V.4).
 * VIP SLA policies: Medium 168h, High 24h, Urgent 6h.
 */
class PriorityExtraTimeServerOwnedTest extends TestCase
{
    use RefreshDatabase;

    private const H = 3600;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'freshdesk.priority_extra_time_enabled' => true,
            'freshdesk.domain' => 'qa.freshdesk.test',
            'freshdesk.api_key' => 'qa-key',
        ]);
        Http::fake(['*' => Http::response(['success' => true, 'tags' => []], 200)]);

        $this->policy('Medium', 168 * self::H, 4 * self::H, [4, 49, 66, 49]);
        $this->policy('High', 24 * self::H, 1 * self::H, [0.5, 7, 9.5, 7]);
        $this->policy('Urgent', 6 * self::H, 1 * self::H, [0.5, 1.5, 2, 2]);
    }

    public function test_uc1_upgrade_applies_extra_time_to_live_metrics_and_queues_the_push(): void
    {
        // Created 08:00, 1h used, Medium -> Urgent at 09:00.
        $ticket = $this->ticket('Medium', ttrUsed: 1 * self::H, rtUsed: 1 * self::H);
        $this->changePriority($ticket, 'Medium', 'Urgent', '2026-08-10T09:00:00Z');

        $ttr = $ticket->getOrCreateTtrMetric()->fresh();
        $this->assertSame(4 * self::H, $ttr->total_seconds);                       // 1h + 3h extra
        $this->assertSame('2026-08-10T12:00:00+00:00', $ttr->latest_due_date_ttr->toIso8601String());

        $rt = $ticket->getOrCreateFirstResponseMetric()->fresh();
        // RT: remaining 3h, 50% x 1h = 30m -> 1h30m, due 09:30.
        $this->assertSame(90 * 60, $rt->total_seconds);
        $this->assertSame('2026-08-10T09:30:00+00:00', $rt->latest_due_date_rt->toIso8601String());

        $metric = $this->stageMetric($ticket, 'ttr');
        $this->assertSame(3 * self::H, $metric->extra_time_granted_seconds);
        $this->assertSame(4 * self::H, $metric->effective_sla_seconds);
        $this->assertSame('granted', $metric->eligibility_status);
        $this->assertSame('pending', $metric->metric_result);
        $this->assertStringStartsWith('UC-1:', $metric->result_reason);

        // Layer budgets stay as before the change.
        $this->assertSame(49 * self::H, $this->layerBudget($ticket, 'L2'));

        $push = FreshdeskOutboundOperation::query()
            ->where('operation_type', FreshdeskOutboundService::SYNC_PRIORITY_DUE)
            ->sole();
        $this->assertSame($ticket->ticket_id, (int) $push->ticket_id);
        $this->assertSame('ready', $push->state);
    }

    public function test_uc2_upgrade_after_an_overdue_stage_keeps_the_old_due_date(): void
    {
        // High 24h already exceeded: 30h used.
        $ticket = $this->ticket('High', ttrUsed: 30 * self::H, rtUsed: 2 * self::H, ttrDue: '2026-08-11T08:00:00Z');
        $this->changePriority($ticket, 'High', 'Urgent', '2026-08-11T14:00:00Z');

        $metric = $this->stageMetric($ticket, 'ttr');
        $this->assertSame(0, $metric->extra_time_granted_seconds);
        $this->assertSame('ineligible', $metric->eligibility_status);
        $this->assertStringStartsWith('UC-2:', $metric->result_reason);

        $ttr = $ticket->getOrCreateTtrMetric()->fresh();
        $this->assertSame(24 * self::H, $ttr->total_seconds);
        $this->assertSame('2026-08-11T08:00:00+00:00', $ttr->latest_due_date_ttr->toIso8601String());

        $previous = TicketSlaStage::query()->where('trigger_type', 'initial')->with('metrics')->sole();
        $this->assertSame('fail', $previous->metrics->firstWhere('metric_type', 'ttr')->metric_result);
        // No extra time: Freshdesk keeps managing the Due Date, nothing is pushed.
        $this->assertSame(0, FreshdeskOutboundOperation::query()
            ->where('operation_type', FreshdeskOutboundService::SYNC_PRIORITY_DUE)
            ->count());
        // The failed stage only queues the has_stage_fail_SLA tag.
        $this->assertSame(1, FreshdeskOutboundOperation::query()
            ->where('operation_type', FreshdeskOutboundService::ADD_TAG)
            ->count());
    }

    public function test_priority_change_without_extra_time_keeps_release_one_flow(): void
    {
        // UC-3 on a ticket that never got extra time: Freshdesk keeps the Due Date.
        $ticket = $this->ticket('Urgent', ttrUsed: 1 * self::H, rtUsed: 1800);
        $this->changePriority($ticket, 'Urgent', 'High', '2026-08-10T09:00:00Z');

        $this->assertStringStartsWith('UC-3:', $this->stageMetric($ticket, 'ttr')->result_reason);
        $ttr = $ticket->getOrCreateTtrMetric()->fresh();
        $this->assertSame(6 * self::H, $ttr->total_seconds);   // untouched; Freshdesk webhook updates it
        $this->assertSame(0, FreshdeskOutboundOperation::query()->count());
        $this->assertFalse(PriorityChangedHandler::ticketHasServerOwnedDeadline($ticket));
    }

    public function test_uc2_uc4_on_a_ticket_without_extra_time_also_keep_release_one_flow(): void
    {
        $ticket = $this->ticket('Urgent', ttrUsed: 7 * self::H, rtUsed: 1800, ttrDue: '2026-08-10T14:00:00Z');
        $this->changePriority($ticket, 'Urgent', 'High', '2026-08-10T16:00:00Z');

        $this->assertStringStartsWith('UC-4:', $this->stageMetric($ticket, 'ttr')->result_reason);
        $this->assertSame(0, FreshdeskOutboundOperation::query()
            ->where('operation_type', FreshdeskOutboundService::SYNC_PRIORITY_DUE)
            ->count());
        $this->assertSame(1, FreshdeskOutboundOperation::query()
            ->where('operation_type', FreshdeskOutboundService::ADD_TAG)
            ->count());

        // Freshdesk's own recalculation is still followed for this ticket.
        $this->dueDateChanged($ticket, '2026-08-11T08:00:00Z', '2026-08-10T16:00:05Z');
        $this->assertSame('2026-08-11T08:00:00+00:00', $ticket->getOrCreateTtrMetric()->fresh()->latest_due_date_ttr->toIso8601String());
    }

    public function test_uc3_after_extra_time_is_applied_by_the_server_and_resets_layers(): void
    {
        $ticket = $this->ticket('Medium', ttrUsed: 1 * self::H, rtUsed: 1 * self::H);
        $this->changePriority($ticket, 'Medium', 'Urgent', '2026-08-10T09:00:00Z');   // UC-1: 4h
        $this->assertTrue(PriorityChangedHandler::ticketHasServerOwnedDeadline($ticket));

        // Urgent -> High at 10:00 with 2h used: previous remaining 2h > 0 -> UC-3.
        $ticket->getOrCreateTtrMetric()->update(['used_seconds' => 2 * self::H]);
        $this->changePriority($ticket->fresh(), 'Urgent', 'High', '2026-08-10T10:00:00Z');

        $ttr = $ticket->getOrCreateTtrMetric()->fresh();
        $this->assertSame(24 * self::H, $ttr->total_seconds);
        $this->assertSame('2026-08-11T08:00:00+00:00', $ttr->latest_due_date_ttr->toIso8601String());   // 10:00 + 22h
        $this->assertSame((int) (7 * self::H), $this->layerBudget($ticket, 'L2'));
        $this->assertSame((int) (9.5 * self::H), $this->layerBudget($ticket, 'L3'));
        $this->assertSame(1, FreshdeskOutboundOperation::query()
            ->where('operation_type', FreshdeskOutboundService::SYNC_PRIORITY_DUE)
            ->where('state', 'ready')
            ->count());
    }

    public function test_uc4_after_extra_time_applies_the_new_sla_but_keeps_layers(): void
    {
        $ticket = $this->ticket('Medium', ttrUsed: 1 * self::H, rtUsed: 1 * self::H);
        $this->changePriority($ticket, 'Medium', 'Urgent', '2026-08-10T09:00:00Z');   // UC-1: 4h

        // 5h used > 4h effective: the Urgent stage is overdue -> UC-4.
        $ticket->getOrCreateTtrMetric()->update(['used_seconds' => 5 * self::H]);
        $this->changePriority($ticket->fresh(), 'Urgent', 'High', '2026-08-10T13:00:00Z');

        $metrics = TicketSlaStage::query()->where('trigger_type', 'priority_change')
            ->orderByDesc('sequence_number')->first()->metrics;
        $this->assertStringStartsWith('UC-4:', $metrics->firstWhere('metric_type', 'ttr')->result_reason);
        $this->assertSame(24 * self::H, $ticket->getOrCreateTtrMetric()->fresh()->total_seconds);
        $this->assertSame(49 * self::H, $this->layerBudget($ticket, 'L2'));   // kept from before
    }

    public function test_later_recalculation_keeps_the_layer_budgets_chosen_by_the_priority_change(): void
    {
        $ticket = $this->ticket('Medium', ttrUsed: 1 * self::H, rtUsed: 1 * self::H);
        $this->changePriority($ticket, 'Medium', 'Urgent', '2026-08-10T09:00:00Z');

        // Status/group events call this without overrides.
        app(TimerService::class)->recalculateGroupMetrics($ticket->fresh());

        $this->assertSame(49 * self::H, $this->layerBudget($ticket, 'L2'));
    }

    public function test_freshdesk_own_recalculation_does_not_overwrite_the_server_due_date(): void
    {
        $ticket = $this->ticket('Medium', ttrUsed: 1 * self::H, rtUsed: 1 * self::H);
        $this->changePriority($ticket, 'Medium', 'Urgent', '2026-08-10T09:00:00Z');

        // Freshdesk recalculates Urgent from creation: 08:00 + 6h = 14:00.
        $this->dueDateChanged($ticket, '2026-08-10T14:00:00Z', '2026-08-10T09:00:05Z');

        $ttr = $ticket->getOrCreateTtrMetric()->fresh();
        $this->assertSame('2026-08-10T12:00:00+00:00', $ttr->latest_due_date_ttr->toIso8601String());
        $this->assertSame(4 * self::H, $ttr->total_seconds);
        $this->assertSame('priority-driven', $ttr->processing_mode);
        $this->assertSame(0, TicketSlaStage::query()->where('trigger_type', 'due_date_change')->count());
        $this->assertSame(1, FreshdeskOutboundOperation::query()
            ->where('operation_type', FreshdeskOutboundService::SYNC_PRIORITY_DUE)
            ->where('state', 'ready')
            ->count());
    }

    public function test_echo_of_the_server_push_is_ignored(): void
    {
        $ticket = $this->ticket('Medium', ttrUsed: 1 * self::H, rtUsed: 1 * self::H);
        $this->changePriority($ticket, 'Medium', 'Urgent', '2026-08-10T09:00:00Z');
        $pushes = FreshdeskOutboundOperation::query()->count();

        $this->dueDateChanged($ticket, '2026-08-10T12:00:00Z', '2026-08-10T09:01:00Z');

        $this->assertSame($pushes, FreshdeskOutboundOperation::query()->count());
        $this->assertSame('2026-08-10T12:00:00+00:00', $ticket->getOrCreateTtrMetric()->fresh()->latest_due_date_ttr->toIso8601String());
    }

    public function test_widget_payload_carries_the_extra_time_tooltip(): void
    {
        $ticket = $this->ticket('Medium', ttrUsed: 1 * self::H, rtUsed: 1 * self::H);
        $this->changePriority($ticket, 'Medium', 'Urgent', '2026-08-10T09:00:00Z');

        $payload = app(AppTimerSyncService::class)->generateCompactJson($ticket->fresh());

        $this->assertSame(6 * self::H * 1000, $payload['et']['sg']);
        $this->assertSame(3 * self::H * 1000, $payload['et']['et']);
        $this->assertSame(1 * self::H * 1000, $payload['et']['pu']);
        $this->assertSame('2026-08-10T09:00:00Z', $payload['et']['pc']);
        $this->assertSame('2026-08-10T12:00:00Z', $payload['et']['dn']);
        $this->assertSame(30 * 60 * 1000, $payload['et']['ret']);
        $this->assertNull($payload['et']['rfr']);
    }

    public function test_downgrade_shows_no_extra_time_tooltip(): void
    {
        $ticket = $this->ticket('Urgent', ttrUsed: 1 * self::H, rtUsed: 1800);
        $this->changePriority($ticket, 'Urgent', 'High', '2026-08-10T09:00:00Z');

        $payload = app(AppTimerSyncService::class)->generateCompactJson($ticket->fresh());

        $this->assertNull($payload['et']['et']);
        $this->assertNull($payload['et']['sg']);
    }

    public function test_push_sends_due_by_and_fr_due_by_while_the_ticket_runs(): void
    {
        $ticket = $this->ticket('Medium', ttrUsed: 1 * self::H, rtUsed: 1 * self::H);
        $this->changePriority($ticket, 'Medium', 'Urgent', '2026-08-10T09:00:00Z');

        $remote = $this->runPush($ticket);

        $this->assertSame('due_by:2026-08-10T12:00:00Z', $remote);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request['due_by'] === '2026-08-10T12:00:00Z'
            && $request['fr_due_by'] === '2026-08-10T09:30:00Z');
    }

    public function test_push_is_skipped_while_the_freshdesk_sla_timer_is_off(): void
    {
        $ticket = $this->ticket('Medium', ttrUsed: 1 * self::H, rtUsed: 1 * self::H);
        $this->changePriority($ticket, 'Medium', 'Urgent', '2026-08-10T09:00:00Z');
        $ticket->update(['status' => 'Pending']);

        $this->assertSame('skipped:sla_timer_off', $this->runPush($ticket));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
    }

    public function test_second_upgrade_uses_the_effective_sla_of_the_previous_priority_stage(): void
    {
        $ticket = $this->ticket('Medium', ttrUsed: 1 * self::H, rtUsed: 1 * self::H);
        // Medium -> High at 09:00: extra = min(167h, 12h) = 12h, effective 13h.
        $this->changePriority($ticket, 'Medium', 'High', '2026-08-10T09:00:00Z');
        $this->assertSame(13 * self::H, $ticket->getOrCreateTtrMetric()->fresh()->total_seconds);

        // High -> Urgent at 10:00 with 2h used: remaining 11h, extra = min(11h, 3h) = 3h.
        $ticket->getOrCreateTtrMetric()->update(['used_seconds' => 2 * self::H]);
        $this->changePriority($ticket->fresh(), 'High', 'Urgent', '2026-08-10T10:00:00Z');

        $ttr = $ticket->getOrCreateTtrMetric()->fresh();
        $this->assertSame(5 * self::H, $ttr->total_seconds);
        $this->assertSame('2026-08-10T13:00:00+00:00', $ttr->latest_due_date_ttr->toIso8601String());

        $first = TicketSlaStage::query()->where('trigger_type', 'priority_change')->orderBy('sequence_number')->with('metrics')->first();
        $this->assertSame('pass', $first->metrics->firstWhere('metric_type', 'ttr')->metric_result);
    }

    public function test_priority_history_table_shows_release_two_stages_and_skips_reopen_stages(): void
    {
        $ticket = $this->ticket('Medium', ttrUsed: 1 * self::H, rtUsed: 1 * self::H);
        $this->changePriority($ticket, 'Medium', 'High', '2026-08-10T09:00:00Z');
        $ticket->getOrCreateTtrMetric()->update(['used_seconds' => 2 * self::H]);
        $this->changePriority($ticket->fresh(), 'High', 'Urgent', '2026-08-10T10:00:00Z');

        // A reopen stage (M8) has no priority stage number.
        $reopenEvent = $this->event($ticket, TicketEvent::EVENT_REQUESTER_REPLIED, [], '2026-08-12T10:00:00Z', []);
        TicketSlaStage::create([
            'ticket_id' => $ticket->ticket_id,
            'sla_policy_id' => SlaPolicy::query()->where('priority', 'Urgent')->value('id'),
            'sequence_number' => 99,
            'priority_stage_number' => null,
            'trigger_type' => 'reopen',
            'priority' => 'Urgent',
            'processing_mode' => 'priority-driven',
            'opened_at' => '2026-08-12T10:00:00Z',
            'opened_by_event_id' => $reopenEvent->id,
            // Only one open stage per ticket (ticket_sla_stages_one_open_unique).
            'checkpoint_at' => '2026-08-12T11:00:00Z',
            'checkpoint_event_id' => $reopenEvent->id,
        ]);

        $rows = app(HistoryService::class)->buildTables($ticket->ticket_id)['priority']['ttr'];

        $this->assertCount(3, $rows);
        $this->assertSame([1, 2, 3], array_column($rows, 'stage'));
        $this->assertSame(['168h', '24h', '6h'], array_column($rows, 'sla_priority'));
        $this->assertSame(['---', '12h', '3h'], array_column($rows, 'extra_time'));
        $this->assertSame('VIP SLA - Urgent', $rows[2]['type_priority']);
        $this->assertSame('Pass', $rows[1]['status']);   // High stage checkpointed by the Urgent change
        $this->assertSame('---', $rows[2]['status']);    // current stage still open
    }

    public function test_resuming_to_a_run_status_queues_the_due_date_push_again(): void
    {
        $ticket = $this->ticket('Medium', ttrUsed: 1 * self::H, rtUsed: 1 * self::H);
        $this->changePriority($ticket, 'Medium', 'Urgent', '2026-08-10T09:00:00Z');
        FreshdeskOutboundOperation::query()->update(['state' => 'completed']);

        $event = $this->event($ticket, TicketEvent::EVENT_STATUS_CHANGED, [[
            'field' => 'status', 'old_value' => 'Pending', 'new_value' => 'Open',
        ]], '2026-08-10T10:00:00Z', ['status' => 'Open']);
        $method = new ReflectionMethod(SlaCalculationService::class, 'pushServerOwnedDueOnResume');
        $method->invoke(app(SlaCalculationService::class), $ticket->ticket_id, $event->getFieldChanges(), $event);

        $this->assertSame(1, FreshdeskOutboundOperation::query()
            ->where('operation_type', FreshdeskOutboundService::SYNC_PRIORITY_DUE)
            ->where('state', 'ready')
            ->count());
    }

    public function test_fail_time_keeps_the_extra_time_when_priority_extra_time_is_on(): void
    {
        config(['freshdesk.fail_time_include_priority_extra' => false]);
        $metric = new TicketSlaStageMetric([
            'overdue_at' => '2026-08-10T12:00:00Z',
            'extra_time_granted_seconds' => 3 * self::H,
            'eligibility_status' => 'granted',
        ]);

        $method = new ReflectionMethod(AppTimerSyncService::class, 'resolveFreshdeskFailTime');
        $failTime = $method->invoke(app(AppTimerSyncService::class), $metric);

        $this->assertSame('2026-08-10T12:00:00+00:00', $failTime->toIso8601String());
    }

    public function test_flag_off_keeps_release_one_behaviour(): void
    {
        config(['freshdesk.priority_extra_time_enabled' => false]);
        $ticket = $this->ticket('Medium', ttrUsed: 1 * self::H, rtUsed: 1 * self::H);
        $this->changePriority($ticket, 'Medium', 'Urgent', '2026-08-10T09:00:00Z');

        $ttr = $ticket->getOrCreateTtrMetric()->fresh();
        $this->assertSame(168 * self::H, $ttr->total_seconds);
        $this->assertSame(0, FreshdeskOutboundOperation::query()->count());
    }

    // -----------------------------------------------------------------

    private function changePriority(Ticket $ticket, string $old, string $new, string $at): void
    {
        $event = $this->event($ticket, TicketEvent::EVENT_PRIORITY_CHANGED, [[
            'field' => 'priority',
            'old_value' => $old,
            'new_value' => $new,
        ]], $at, ['priority' => $new]);

        app(PriorityChangedHandler::class)->handle(
            $ticket->ticket_id,
            $event->getTicketData(),
            $event->getFieldChanges(),
            $event
        );
    }

    private function dueDateChanged(Ticket $ticket, string $dueBy, string $at): void
    {
        $event = $this->event($ticket, TicketEvent::EVENT_DUE_DATE_CHANGED, [[
            'field' => 'due_by',
            'old_value' => null,
            'new_value' => $dueBy,
        ]], $at, ['due_by' => $dueBy]);

        app(DueDateChangedHandler::class)->handle(
            $ticket->ticket_id,
            $event->getTicketData(),
            $event->getFieldChanges(),
            $event
        );
    }

    private function runPush(Ticket $ticket): string
    {
        $job = new ExecuteFreshdeskOutboundOperationJob('op', 'lease', 0, 0, 1);
        $method = new ReflectionMethod($job, 'syncPriorityDue');

        return $method->invoke($job, app(FreshdeskApiService::class), $ticket->fresh());
    }

    private function ticket(string $priority, int $ttrUsed, int $rtUsed, ?string $ttrDue = null): Ticket
    {
        $policy = SlaPolicy::query()->where('priority', $priority)->sole();
        $createdAt = '2026-08-10T08:00:00Z';

        $ticket = Ticket::create([
            'ticket_id' => random_int(20000, 90000),
            'status' => 'Open',
            'priority' => $priority,
            'ticket_type' => 'VIP SLA',
            'fd_created_at' => $createdAt,
        ]);

        $ttrDue ??= now()->parse($createdAt)->addSeconds($policy->total_seconds)->toIso8601ZuluString();
        $rtDue = now()->parse($createdAt)->addSeconds($policy->rt_seconds)->toIso8601ZuluString();

        $ticket->getOrCreateTtrMetric()->update([
            'total_seconds' => $policy->total_seconds,
            'used_seconds' => $ttrUsed,
            'processing_mode' => 'priority-driven',
            'original_due_date_ttr' => $ttrDue,
            'latest_due_date_ttr' => $ttrDue,
        ]);
        $ticket->getOrCreateFirstResponseMetric()->update([
            'total_seconds' => $policy->rt_seconds,
            'used_seconds' => $rtUsed,
            'status' => 'running',
            'original_due_date_rt' => $rtDue,
            'latest_due_date_rt' => $rtDue,
        ]);
        foreach (['L1', 'L2', 'L3', 'L4'] as $layer) {
            $field = strtolower($layer).'_seconds';
            $ticket->getOrCreateGroupMetric($layer, null)->update([
                'total_seconds' => $policy->$field,
                'used_seconds' => 0,
            ]);
        }

        $created = $this->event($ticket, TicketEvent::EVENT_TICKET_CREATED, [], $createdAt, ['priority' => $priority]);
        $stage = TicketSlaStage::create([
            'ticket_id' => $ticket->ticket_id,
            'sla_policy_id' => $policy->id,
            'sequence_number' => 1,
            'priority_stage_number' => 1,
            'trigger_type' => 'initial',
            'priority' => $priority,
            'processing_mode' => 'priority-driven',
            'opened_at' => $createdAt,
            'opened_by_event_id' => $created->id,
        ]);
        foreach ([
            ['ttr', $policy->total_seconds, $ttrDue],
            ['rt', $policy->rt_seconds, $rtDue],
        ] as [$type, $goal, $due]) {
            TicketSlaStageMetric::create([
                'ticket_sla_stage_id' => $stage->id,
                'metric_type' => $type,
                'sla_goal_seconds' => $goal,
                'used_before_seconds' => 0,
                'effective_sla_seconds' => $goal,
                'standard_due_at' => $due,
                'adjusted_due_at' => $due,
            ]);
        }

        return $ticket->fresh();
    }

    private function policy(string $priority, int $total, int $rt, array $layerHours): void
    {
        SlaPolicy::create([
            'ticket_type' => 'VIP SLA',
            'priority' => $priority,
            'version' => 1,
            'total_seconds' => $total,
            'l1_seconds' => (int) ($layerHours[0] * self::H),
            'l2_seconds' => (int) ($layerHours[1] * self::H),
            'l3_seconds' => (int) ($layerHours[2] * self::H),
            'l4_seconds' => (int) ($layerHours[3] * self::H),
            'rt_seconds' => $rt,
        ]);
    }

    private function event(Ticket $ticket, string $type, array $changes, string $at, array $ticketData): TicketEvent
    {
        return TicketEvent::create([
            'ticket_id' => $ticket->ticket_id,
            'idempotency_key' => hash('sha256', $ticket->ticket_id.$type.$at),
            'event_type' => $type,
            'event_data' => ['ticket_data' => array_merge(['updated_at' => $at], $ticketData)],
            'field_changes' => $changes,
            'status' => TicketEvent::STATUS_PROCESSING,
            'event_timestamp' => $at,
            'received_at' => $at,
        ]);
    }

    private function stageMetric(Ticket $ticket, string $type): TicketSlaStageMetric
    {
        return TicketSlaStage::query()
            ->where('ticket_id', $ticket->ticket_id)
            ->where('trigger_type', 'priority_change')
            ->sole()
            ->metrics()
            ->where('metric_type', $type)
            ->sole();
    }

    private function layerBudget(Ticket $ticket, string $layer): int
    {
        return (int) $ticket->groupMetrics()->where('layer', $layer)->whereNull('group_id')->value('total_seconds');
    }
}
