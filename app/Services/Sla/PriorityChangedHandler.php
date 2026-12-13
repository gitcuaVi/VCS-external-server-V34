<?php

namespace App\Services\Sla;

use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketSlaStage;
use App\Models\TicketSlaStageMetric;
use App\Services\FreshdeskApiService;
use App\Services\Queue\FreshdeskOutboundService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Calculates and stores Release 2 priority stages without applying them to
 * Freshdesk-facing live SLA metrics.
 */
class PriorityChangedHandler
{
    public function __construct(
        private readonly SlaInitializationService $initService,
        private readonly TimelineService $timelineService,
        private readonly SlaStageService $stageService,
        private readonly FreshdeskApiService $freshdeskService
    ) {}

    public function handle(int $ticketId, array $ticketData, array $changes, TicketEvent $event): void
    {
        $priorityChange = collect($changes)->firstWhere('field', 'priority');
        if (! $priorityChange) {
            Log::warning('PriorityChangedHandler: priority change is missing', [
                'ticket_id' => $ticketId,
                'event_id' => $event->id,
            ]);

            return;
        }

        if (TicketSlaStage::query()
            ->where('ticket_id', $ticketId)
            ->where('trigger_type', 'priority_change')
            ->where('opened_by_event_id', $event->id)
            ->exists()) {
            return;
        }

        $ticket = Ticket::query()->where('ticket_id', $ticketId)->firstOrFail();
        $oldPriority = $this->initService->normalizePriority(
            $priorityChange['old_value'] ?? $ticket->priority
        );
        $newPriority = $this->initService->normalizePriority(
            $priorityChange['new_value'] ?? ($ticketData['priority'] ?? $ticket->priority)
        );

        if ($oldPriority === $newPriority) {
            return;
        }

        $this->initService->ensureSlaInitialized($ticket);

        $policy = SlaPolicy::getPolicy((string) $ticket->ticket_type, $newPriority);
        if (! $policy) {
            Log::warning('PriorityChangedHandler: SLA policy is missing', [
                'ticket_id' => $ticketId,
                'priority' => $newPriority,
            ]);

            return;
        }

        $changedAt = $this->resolveChangedAt($event);
        $checkpointedStage = $this->stageService->checkpointOpenStage(
            $ticket,
            $event,
            $changedAt,
            'priority_changed'
        );

        $ttr = $ticket->getOrCreateTtrMetric();
        $rt = $ticket->getOrCreateFirstResponseMetric();
        $processingMode = $ttr->processing_mode === 'due-driven'
            ? 'due-driven'
            : 'priority-driven';

        $stage = TicketSlaStage::create([
            'ticket_id' => $ticket->ticket_id,
            'sla_policy_id' => $policy->id,
            'sequence_number' => ((int) $ticket->slaStages()->max('sequence_number')) + 1,
            'priority_stage_number' => ((int) $ticket->slaStages()->max('priority_stage_number')) + 1,
            'trigger_type' => 'priority_change',
            'priority' => $newPriority,
            'processing_mode' => $processingMode,
            'opened_at' => $changedAt,
            'opened_by_event_id' => $event->id,
        ]);

        if ($processingMode === 'due-driven') {
            $this->storeDueDrivenMetrics($stage, $ticket, $policy);
        } elseif (self::serverOwnsPriorityDeadline()) {
            $this->applyServerOwnedPriorityChange(
                $stage,
                $ticket,
                $checkpointedStage,
                $policy,
                $this->priorityDirection($oldPriority, $newPriority),
                $changedAt,
                $this->isWithinInitialPriorityWindow($ticket, $changedAt),
                $event
            );
        } else {
            $isInitialPriorityAdjustment = $this->isWithinInitialPriorityWindow(
                $ticket,
                $changedAt
            );

            if ($isInitialPriorityAdjustment) {
                Log::info(
                    'PriorityChangedHandler: initial priority adjustment detected',
                    [
                        'ticket_id' => $ticket->ticket_id,
                        'event_id' => $event->id,
                        'old_priority' => $oldPriority,
                        'new_priority' => $newPriority,
                        'ticket_created_at' => $ticket->fd_created_at,
                        'priority_changed_at' => $changedAt->toIso8601String(),
                        'window_seconds' => max(0, (int) config('freshdesk.initial_priority_window_seconds', 30)),
                    ]
                );
            }

            $direction = $this->priorityDirection($oldPriority, $newPriority);
            $this->storeCalculatedMetric(
                $stage,
                $ticket,
                $checkpointedStage,
                'ttr',
                (int) $policy->total_seconds,
                (int) $ttr->used_seconds,
                (int) $ttr->total_seconds,
                $ttr->latest_due_date_ttr ? Carbon::parse($ttr->latest_due_date_ttr) : null,
                $direction,
                $changedAt,
                $isInitialPriorityAdjustment
            );

            if ($rt->hasFirstResponse() || in_array($rt->status, ['ended_replied', 'ended_closed_no_reply'], true)) {
                TicketSlaStageMetric::create([
                    'ticket_sla_stage_id' => $stage->id,
                    'metric_type' => 'rt',
                    'sla_goal_seconds' => (int) $policy->rt_seconds,
                    'used_before_seconds' => (int) $rt->used_seconds,
                    'effective_sla_seconds' => 0,
                    'extra_time_granted_seconds' => 0,
                    'eligibility_status' => 'not_applicable',
                    'old_due_at' => $rt->latest_due_date_rt,
                    'standard_due_at' => $rt->latest_due_date_rt,
                    'adjusted_due_at' => $rt->latest_due_date_rt,
                    'metric_result' => 'not_applicable',
                    'result_reason' => 'first_response_already_completed',
                ]);
            } else {
                $this->storeCalculatedMetric(
                    $stage,
                    $ticket,
                    $checkpointedStage,
                    'rt',
                    (int) $policy->rt_seconds,
                    (int) $rt->used_seconds,
                    (int) $rt->total_seconds,
                    $rt->latest_due_date_rt ? Carbon::parse($rt->latest_due_date_rt) : null,
                    $direction,
                    $changedAt,
                    $isInitialPriorityAdjustment
                );
            }
        }

        $ticket->priority = $newPriority;
        $ticket->save();

        $this->timelineService->appendTicketEventLog(
            $ticket,
            'p',
            $newPriority,
            $changedAt,
            null,
            $event
        );

        Log::info('PriorityChangedHandler: Release 2 calculation stored locally', [
            'ticket_id' => $ticketId,
            'event_id' => $event->id,
            'old_priority' => $oldPriority,
            'new_priority' => $newPriority,
            'processing_mode' => $processingMode,
        ]);
    }

    /**
     * Rebuild the still-open priority stage when a companion Freshdesk SLA
     * webhook supplies the final ticket type after the priority event.
     *
     * Freshdesk can emit priority_changed first and then a system-generated
     * due_date_changed event for the same logical update. That second event is
     * not a business Change Due Date and must not create another SLA stage.
     */
    public function reconcileOpenPriorityStagePolicy(Ticket $ticket, SlaPolicy $policy): ?TicketSlaStage
    {
        $stage = $ticket->slaStages()
            ->whereNull('checkpoint_at')
            ->where('trigger_type', 'priority_change')
            ->with(['metrics', 'openedByEvent'])
            ->latest('sequence_number')
            ->first();

        if (! $stage || $stage->processing_mode !== 'priority-driven') {
            return null;
        }

        $currentPriority = (string) $ticket->priority;
        if ((int) $stage->sla_policy_id === (int) $policy->id
            && $stage->priority === $currentPriority) {
            return $stage;
        }

        $openedEvent = $stage->openedByEvent;
        $priorityChange = collect($openedEvent?->getFieldChanges() ?? [])->firstWhere('field', 'priority');
        $oldPriority = $this->initService->normalizePriority(
            $priorityChange['old_value'] ?? $stage->priority
        );
        $newPriority = $this->initService->normalizePriority($currentPriority);
        $previousStage = $ticket->slaStages()
            ->where('sequence_number', '<', $stage->sequence_number)
            ->with('metrics')
            ->latest('sequence_number')
            ->first();
        $changedAt = Carbon::parse($stage->opened_at);
        $isInitialPriorityAdjustment = $this->isWithinInitialPriorityWindow(
            $ticket,
            $changedAt
        );
        $direction = $this->priorityDirection($oldPriority, $newPriority);
        $ttr = $ticket->getOrCreateTtrMetric();
        $rt = $ticket->getOrCreateFirstResponseMetric();

        $stage->metrics()->delete();
        $stage->update([
            'sla_policy_id' => $policy->id,
            'priority' => $newPriority,
        ]);

        if (self::serverOwnsPriorityDeadline()) {
            // Release 2: rebuild with the BRD calculation, from the previous stage.
            foreach (['ttr' => [$policy->total_seconds, $ttr], 'rt' => [$policy->rt_seconds, $rt]] as $type => [$goal, $live]) {
                if ($type === 'rt' && ($rt->hasFirstResponse()
                    || in_array($rt->status, ['ended_replied', 'ended_closed_no_reply'], true))) {
                    continue;
                }
                $previousMetric = $previousStage?->metrics->firstWhere('metric_type', $type);
                $liveDue = $type === 'ttr' ? $live->latest_due_date_ttr : $live->latest_due_date_rt;
                $this->storeServerOwnedMetric(
                    $stage,
                    $previousStage,
                    $type,
                    (int) $goal,
                    (int) $live->used_seconds,
                    (int) ($previousMetric?->effective_sla_seconds ?: $live->total_seconds),
                    $liveDue ? Carbon::parse($liveDue) : null,
                    $direction,
                    $changedAt,
                    $isInitialPriorityAdjustment
                );
            }

            return $stage->fresh('metrics');
        }

        $this->storeCalculatedMetric(
            $stage,
            $ticket,
            $previousStage,
            'ttr',
            (int) $policy->total_seconds,
            (int) $ttr->used_seconds,
            (int) $ttr->total_seconds,
            $ttr->latest_due_date_ttr ? Carbon::parse($ttr->latest_due_date_ttr) : null,
            $direction,
            $changedAt,
            $isInitialPriorityAdjustment
        );

        if ($rt->hasFirstResponse() || in_array($rt->status, ['ended_replied', 'ended_closed_no_reply'], true)) {
            TicketSlaStageMetric::create([
                'ticket_sla_stage_id' => $stage->id,
                'metric_type' => 'rt',
                'sla_goal_seconds' => (int) $policy->rt_seconds,
                'used_before_seconds' => (int) $rt->used_seconds,
                'effective_sla_seconds' => 0,
                'extra_time_granted_seconds' => 0,
                'eligibility_status' => 'not_applicable',
                'old_due_at' => $rt->latest_due_date_rt,
                'standard_due_at' => $rt->latest_due_date_rt,
                'adjusted_due_at' => $rt->latest_due_date_rt,
                'metric_result' => 'not_applicable',
                'result_reason' => 'first_response_already_completed',
            ]);
        } else {
            $this->storeCalculatedMetric(
                $stage,
                $ticket,
                $previousStage,
                'rt',
                (int) $policy->rt_seconds,
                (int) $rt->used_seconds,
                (int) $rt->total_seconds,
                $rt->latest_due_date_rt ? Carbon::parse($rt->latest_due_date_rt) : null,
                $direction,
                $changedAt,
                $isInitialPriorityAdjustment
            );
        }

        Log::info('PriorityChangedHandler: reconciled open priority stage policy', [
            'ticket_id' => $ticket->ticket_id,
            'stage_id' => $stage->id,
            'priority' => $newPriority,
            'sla_policy_id' => $policy->id,
        ]);

        return $stage->fresh('metrics');
    }

    /**
     * Release 2 switch: the server, not Freshdesk, decides the Due Date of a
     * priority-driven ticket after a Priority change (BR-PRI-03).
     */
    public static function serverOwnsPriorityDeadline(): bool
    {
        return (bool) config('freshdesk.priority_extra_time_enabled');
    }

    /**
     * A ticket has a server-owned priority deadline in Release 2 once any
     * priority_change stage has been evaluated by PriorityStageCalculator
     * (UC-1..UC-4 or initial). Its SLA and Due Date live in the server DB and
     * cf_timer_history without pushing due_by back to Freshdesk, so Freshdesk's
     * own due_date_changed recalculations must not overwrite them.
     */
    public static function ticketHasServerOwnedDeadline(Ticket $ticket): bool
    {
        if (! self::serverOwnsPriorityDeadline()) {
            return false;
        }

        return TicketSlaStageMetric::query()
            ->where(function ($query): void {
                $query->where(function ($granted): void {
                    $granted->where('extra_time_granted_seconds', '>', 0)
                        ->where('eligibility_status', PriorityStageCalculator::ELIGIBILITY_GRANTED);
                })->orWhere(function ($scenario): void {
                    foreach ([
                        PriorityStageCalculator::SCENARIO_INITIAL,
                        PriorityStageCalculator::SCENARIO_UPGRADE_PASS,
                        PriorityStageCalculator::SCENARIO_UPGRADE_FAIL,
                        PriorityStageCalculator::SCENARIO_DOWNGRADE_PASS,
                        PriorityStageCalculator::SCENARIO_DOWNGRADE_FAIL,
                    ] as $code) {
                        $scenario->orWhere('result_reason', 'like', $code.':%');
                    }
                });
            })
            ->whereHas('stage', fn ($query) => $query
                ->where('ticket_id', $ticket->ticket_id)
                ->where('trigger_type', 'priority_change')
                ->where('processing_mode', 'priority-driven'))
            ->exists();
    }

    /**
     * Push the server Due Date to Freshdesk. The operation reads the latest DB
     * value when it runs, so only the newest one per ticket is kept.
     */
    public function enqueuePriorityDuePush(int $ticketId, string $reason, string $sourceKey): void
    {
        app(FreshdeskOutboundService::class)->enqueueCommand(
            $ticketId,
            FreshdeskOutboundService::SYNC_PRIORITY_DUE,
            "priority-due:{$ticketId}:{$sourceKey}",
            ['reason' => $reason]
        );
    }

    /**
     * BRD V.4 steps 2-5 for a priority-driven ticket: decide the scenario
     * (UC-1..UC-4) per metric, store the stage, apply SLA and Due Date to the
     * live metrics, set Layer budgets and push the Due Date to Freshdesk.
     */
    private function applyServerOwnedPriorityChange(
        TicketSlaStage $stage,
        Ticket $ticket,
        ?TicketSlaStage $previousStage,
        SlaPolicy $policy,
        string $direction,
        Carbon $changedAt,
        bool $isInitial,
        TicketEvent $event
    ): void {
        $ttr = $ticket->getOrCreateTtrMetric();
        $rt = $ticket->getOrCreateFirstResponseMetric();

        $ttrResult = $this->storeServerOwnedMetric(
            $stage,
            $previousStage,
            'ttr',
            (int) $policy->total_seconds,
            (int) $ttr->used_seconds,
            (int) $ttr->total_seconds,
            $ttr->latest_due_date_ttr ? Carbon::parse($ttr->latest_due_date_ttr) : null,
            $direction,
            $changedAt,
            $isInitial
        );
        $rtResult = null;
        if ($rt->hasFirstResponse() || in_array($rt->status, ['ended_replied', 'ended_closed_no_reply'], true)) {
            // BR-STA-03: a finished first response is never recalculated.
            TicketSlaStageMetric::create([
                'ticket_sla_stage_id' => $stage->id,
                'metric_type' => 'rt',
                'sla_goal_seconds' => (int) $policy->rt_seconds,
                'used_before_seconds' => (int) $rt->used_seconds,
                'effective_sla_seconds' => 0,
                'extra_time_granted_seconds' => 0,
                'eligibility_status' => 'not_applicable',
                'old_due_at' => $rt->latest_due_date_rt,
                'standard_due_at' => $rt->latest_due_date_rt,
                'adjusted_due_at' => $rt->latest_due_date_rt,
                'metric_result' => 'not_applicable',
                'result_reason' => 'first_response_already_completed',
            ]);
        } else {
            // CAL-STAGE-DUE: RT uses its own goal, never the TTR SLA.
            $rtResult = $this->storeServerOwnedMetric(
                $stage,
                $previousStage,
                'rt',
                (int) $policy->rt_seconds,
                (int) $rt->used_seconds,
                (int) $rt->total_seconds,
                $rt->latest_due_date_rt ? Carbon::parse($rt->latest_due_date_rt) : null,
                $direction,
                $changedAt,
                $isInitial
            );
        }

        // Apply the BR-PRI-03 SLA, Due Date and Layer budget decision locally in
        // the server DB (and cf_timer_history via sync_sla). Freshdesk's native
        // due_by is intentionally left untouched to avoid past-due API rejections
        // and disrupting Freshdesk's native SLA behaviour.
        $ttr->total_seconds = $ttrResult['effective_sla'];
        $ttr->latest_due_date_ttr = $ttrResult['due_at'];
        $ttr->save();

        if ($rtResult) {
            $rt->total_seconds = $rtResult['effective_sla'];
            $rt->latest_due_date_rt = $rtResult['due_at'];
            $rt->save();
        }

        // BR-PRI-03 note: Layer budgets follow the new priority only for a
        // downgrade whose previous stage passed (and the initial priority).
        if ($ttrResult['reset_layer_budgets']) {
            app(TimerService::class)->recalculateGroupMetrics(
                $ticket,
                [
                    'L1' => (int) $policy->l1_seconds,
                    'L2' => (int) $policy->l2_seconds,
                    'L3' => (int) $policy->l3_seconds,
                    'L4' => (int) $policy->l4_seconds,
                ],
                $changedAt
            );
        }

        Log::info('PriorityChangedHandler: server-owned priority SLA applied', [
            'ticket_id' => $ticket->ticket_id,
            'event_id' => $event->id,
            'scenario' => $ttrResult['scenario'],
            'extra_time_seconds' => $ttrResult['extra_time'],
            'effective_sla_seconds' => $ttrResult['effective_sla'],
            'due_at' => $ttrResult['due_at']->toIso8601String(),
            'layer_budgets_reset' => $ttrResult['reset_layer_budgets'],
        ]);
    }

    /**
     * @return array<string, mixed> PriorityStageCalculator result
     */
    private function storeServerOwnedMetric(
        TicketSlaStage $stage,
        ?TicketSlaStage $previousStage,
        string $metricType,
        int $newGoal,
        int $usedNow,
        int $previousEffective,
        ?Carbon $previousDue,
        string $direction,
        Carbon $changedAt,
        bool $isInitial
    ): array {
        // BRD V.4 step 2: the stage just checkpointed decides Pass/Fail.
        $previousMetric = $previousStage?->metrics->firstWhere('metric_type', $metricType);
        $previousFailed = $previousMetric?->metric_result === 'fail';

        $result = app(PriorityStageCalculator::class)->calculate(
            $direction,
            $isInitial,
            $newGoal,
            $usedNow,
            $previousEffective,
            $previousFailed,
            $previousDue,
            $changedAt
        );

        TicketSlaStageMetric::create([
            'ticket_sla_stage_id' => $stage->id,
            'metric_type' => $metricType,
            'sla_goal_seconds' => $newGoal,
            'used_before_seconds' => max(0, $usedNow),
            'effective_sla_seconds' => $result['effective_sla'],
            'extra_time_granted_seconds' => $result['extra_time'],
            'eligibility_status' => $result['eligibility'],
            'old_due_at' => $previousDue,
            'standard_due_at' => $result['standard_due_at'],
            'adjusted_due_at' => $result['due_at'],
            'metric_result' => 'pending',
            'result_reason' => $result['scenario'].':'.$result['reason'],
        ]);

        return $result;
    }

    private function storeCalculatedMetric(
        TicketSlaStage $stage,
        Ticket $ticket,
        ?TicketSlaStage $checkpointedStage,
        string $metricType,
        int $newGoal,
        int $usedNow,
        int $liveTotal,
        ?Carbon $liveDue,
        string $direction,
        Carbon $changedAt,
        bool $isInitialPriorityAdjustment
    ): void {
        $previousMetric = $checkpointedStage?->metrics->firstWhere('metric_type', $metricType);
        $previousRemaining = $previousMetric
            ? max(
                0,
                (int) $previousMetric->effective_sla_seconds
                    - max(0, $usedNow - (int) $previousMetric->used_before_seconds)
            )
            : max(0, $liveTotal - $usedNow);

        $failedMetric = $this->firstFailedMetric($ticket, $metricType);
        $wasFailed = $failedMetric !== null;
        $baseRemaining = max(0, $newGoal - $usedNow);
        $extraTime = 0;
        $eligibility = 'not_applicable';
        $reason = $direction.'_priority';

        if ($direction === 'upgrade') {
            if ($wasFailed) {
                $eligibility = 'ineligible';
                $reason = 'overdue_before_priority_change';
            } elseif ($previousRemaining === 0) {
                $eligibility = 'ineligible';
                $reason = 'no_remaining_time_before_priority_change';
            } elseif ($isInitialPriorityAdjustment) {
                $eligibility = 'ineligible';
                $reason = 'priority_adjusted_during_initial_window';
            } else {
                $eligibility = 'eligible';
                $extraTime = min($previousRemaining, intdiv($newGoal, 2));
                $reason = 'upgrade_extra_time_eligible';
            }
        } elseif ($direction === 'downgrade' && $wasFailed) {
            $reason = 'overdue_before_priority_change';
        }

        $standardDue = $changedAt->copy()->addSeconds($baseRemaining);
        $adjustedDue = $wasFailed
            ? ($failedMetric->adjusted_due_at
                ? Carbon::parse($failedMetric->adjusted_due_at)
                : ($liveDue?->copy() ?? $standardDue->copy()))
            : $changedAt->copy()->addSeconds($baseRemaining + $extraTime);

        TicketSlaStageMetric::create([
            'ticket_sla_stage_id' => $stage->id,
            'metric_type' => $metricType,
            'sla_goal_seconds' => $newGoal,
            'used_before_seconds' => max(0, $usedNow),
            'effective_sla_seconds' => $wasFailed ? 0 : $baseRemaining + $extraTime,
            'extra_time_granted_seconds' => $extraTime,
            'eligibility_status' => $eligibility,
            'old_due_at' => $previousMetric?->adjusted_due_at ?? $liveDue,
            'standard_due_at' => $standardDue,
            'adjusted_due_at' => $adjustedDue,
            'metric_result' => $wasFailed ? 'fail' : 'pending',
            'result_reason' => $reason,
            'overdue_at' => $wasFailed ? $failedMetric->overdue_at : null,
            'overdue_owner_group_id' => $wasFailed ? $failedMetric->overdue_owner_group_id : null,
        ]);
    }

    private function storeDueDrivenMetrics(TicketSlaStage $stage, Ticket $ticket, SlaPolicy $policy): void
    {
        $ttr = $ticket->getOrCreateTtrMetric();
        $rt = $ticket->getOrCreateFirstResponseMetric();

        foreach ([
            [
                'type' => 'ttr',
                'goal' => (int) $policy->total_seconds,
                'used' => (int) $ttr->used_seconds,
                'effective' => max(0, (int) $ttr->total_seconds - (int) $ttr->used_seconds),
                'due' => $ttr->latest_due_date_ttr,
                'result' => 'pending',
                'reason' => 'due_driven_priority_is_informational',
            ],
            [
                'type' => 'rt',
                'goal' => (int) $policy->rt_seconds,
                'used' => (int) $rt->used_seconds,
                'effective' => max(0, (int) $rt->total_seconds - (int) $rt->used_seconds),
                'due' => $rt->latest_due_date_rt,
                'result' => $rt->hasFirstResponse() ? 'not_applicable' : 'pending',
                'reason' => $rt->hasFirstResponse()
                    ? 'first_response_already_completed'
                    : 'due_driven_priority_is_informational',
            ],
        ] as $metric) {
            TicketSlaStageMetric::create([
                'ticket_sla_stage_id' => $stage->id,
                'metric_type' => $metric['type'],
                'sla_goal_seconds' => $metric['goal'],
                'used_before_seconds' => $metric['used'],
                'effective_sla_seconds' => $metric['effective'],
                'extra_time_granted_seconds' => 0,
                'eligibility_status' => 'not_applicable',
                'old_due_at' => $metric['due'],
                'standard_due_at' => $metric['due'],
                'adjusted_due_at' => $metric['due'],
                'metric_result' => $metric['result'],
                'result_reason' => $metric['reason'],
            ]);
        }
    }

    private function firstFailedMetric(Ticket $ticket, string $metricType): ?TicketSlaStageMetric
    {
        return TicketSlaStageMetric::query()
            ->whereHas('stage', fn ($query) => $query->where('ticket_id', $ticket->ticket_id))
            ->where('metric_type', $metricType)
            ->where('metric_result', 'fail')
            ->orderBy('overdue_at')
            ->orderBy('id')
            ->first();
    }

    private function priorityDirection(string $oldPriority, string $newPriority): string
    {
        $weights = config('freshdesk.priority_weight', []);
        $oldWeight = (int) ($weights[$oldPriority] ?? 0);
        $newWeight = (int) ($weights[$newPriority] ?? 0);

        return $newWeight > $oldWeight
            ? 'upgrade'
            : ($newWeight < $oldWeight ? 'downgrade' : 'unchanged');
    }

    private function resolveChangedAt(TicketEvent $event): Carbon
    {
        return $event->occurredAt();
    }

    private function isWithinInitialPriorityWindow(
        Ticket $ticket,
        Carbon $changedAt
    ): bool {
        if (! $ticket->fd_created_at) {
            return false;
        }

        $windowSeconds = max(
            0,
            (int) config(
                'freshdesk.initial_priority_window_seconds',
                30
            )
        );

        $createdAt = Carbon::parse($ticket->fd_created_at);
        $windowEndsAt = $createdAt->copy()->addSeconds($windowSeconds);

        return $changedAt->greaterThanOrEqualTo($createdAt)
            && $changedAt->lessThanOrEqualTo($windowEndsAt);
    }
}
