<?php

namespace App\Services\Sla;

use Carbon\Carbon;

/**
 * BRD BR-PRI-03 / CAL-EXTRA-TIME / CAL-EFFECTIVE-SLA / CAL-STAGE-DUE for one
 * metric (TTR or RT). Pure: no database access.
 *
 * All durations are working seconds (Waiting/Pending/End excluded). Effective
 * SLA is cumulative from ticket creation, like the stored metric totals.
 *
 * The Due Date is "created + effective SLA" in the BRD. Time already spent in
 * Waiting/Pending/End is added back (BR-MOD-03), which equals
 * "changed at + (effective SLA - used)".
 */
class PriorityStageCalculator
{
    public const SCENARIO_INITIAL = 'initial';

    public const SCENARIO_UPGRADE_PASS = 'UC-1';

    public const SCENARIO_UPGRADE_FAIL = 'UC-2';

    public const SCENARIO_DOWNGRADE_PASS = 'UC-3';

    public const SCENARIO_DOWNGRADE_FAIL = 'UC-4';

    /**
     * eligibility_status of a stage that really granted extra time. Stage
     * checkpoints never rewrite it and the Release 1 calculation never writes
     * it, so it marks tickets whose Due Date the server owns.
     */
    public const ELIGIBILITY_GRANTED = 'granted';

    /**
     * @param  string  $direction  upgrade | downgrade | unchanged
     * @param  bool  $isInitial  priority set right after creation (initial priority window)
     * @param  int  $newGoal  SLA goal of the new priority, seconds
     * @param  int  $usedNow  used working seconds at the change
     * @param  int  $previousEffective  effective SLA of the previous stage, seconds
     * @param  bool  $previousStageFailed  previous stage already recorded as Fail
     * @param  Carbon|null  $previousDue  Due Date in force before the change
     * @return array{
     *     scenario: string,
     *     extra_time: int,
     *     effective_sla: int,
     *     due_at: Carbon,
     *     standard_due_at: Carbon,
     *     previous_remaining: int,
     *     previous_failed: bool,
     *     eligibility: string,
     *     reason: string,
     *     reset_layer_budgets: bool
     * }
     */
    public function calculate(
        string $direction,
        bool $isInitial,
        int $newGoal,
        int $usedNow,
        int $previousEffective,
        bool $previousStageFailed,
        ?Carbon $previousDue,
        Carbon $changedAt
    ): array {
        $newGoal = max(0, $newGoal);
        $usedNow = max(0, $usedNow);
        $previousRemaining = $previousEffective - $usedNow;
        $previousFailed = $previousStageFailed || $previousRemaining <= 0;
        $standardDue = $this->dueFrom($changedAt, $newGoal - $usedNow);

        if ($isInitial) {
            return $this->result(
                self::SCENARIO_INITIAL, 0, $newGoal, $standardDue, $standardDue,
                $previousRemaining, $previousFailed, 'not_applicable',
                'priority_adjusted_during_initial_window', true
            );
        }

        if ($direction === 'upgrade' && ! $previousFailed) {
            // CAL-EXTRA-TIME: min(remaining of previous stage, 50% of new goal).
            $extra = min($previousRemaining, intdiv($newGoal, 2));

            return $this->result(
                self::SCENARIO_UPGRADE_PASS, $extra, $usedNow + $extra,
                $this->dueFrom($changedAt, $extra), $standardDue,
                $previousRemaining, false,
                $extra > 0 ? self::ELIGIBILITY_GRANTED : 'eligible',
                'upgrade_extra_time_granted', false
            );
        }

        if ($direction === 'upgrade') {
            // No extra time; the previous Due Date and effective SLA stay.
            $keptDue = $previousDue?->copy()
                ?? $this->dueFrom($changedAt, $previousEffective - $usedNow);

            return $this->result(
                self::SCENARIO_UPGRADE_FAIL, 0, max(0, $previousEffective), $keptDue,
                $standardDue, $previousRemaining, true, 'ineligible',
                'overdue_before_priority_change', false
            );
        }

        // Downgrade (and an unranked priority) applies the new standard SLA.
        // Layer budgets follow the new priority only when the previous stage passed.
        return $this->result(
            $previousFailed ? self::SCENARIO_DOWNGRADE_FAIL : self::SCENARIO_DOWNGRADE_PASS,
            0, $newGoal, $standardDue, $standardDue, $previousRemaining, $previousFailed,
            'not_applicable',
            $previousFailed ? 'downgrade_after_overdue' : 'downgrade_priority',
            ! $previousFailed
        );
    }

    private function dueFrom(Carbon $changedAt, int $remainingSeconds): Carbon
    {
        return $changedAt->copy()->addSeconds($remainingSeconds);
    }

    private function result(
        string $scenario,
        int $extra,
        int $effective,
        Carbon $due,
        Carbon $standardDue,
        int $previousRemaining,
        bool $previousFailed,
        string $eligibility,
        string $reason,
        bool $resetLayers
    ): array {
        return [
            'scenario' => $scenario,
            'extra_time' => max(0, $extra),
            'effective_sla' => max(0, $effective),
            'due_at' => $due,
            'standard_due_at' => $standardDue,
            'previous_remaining' => $previousRemaining,
            'previous_failed' => $previousFailed,
            'eligibility' => $eligibility,
            'reason' => $reason,
            'reset_layer_budgets' => $resetLayers,
        ];
    }
}
