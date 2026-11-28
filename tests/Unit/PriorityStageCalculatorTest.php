<?php

namespace Tests\Unit;

use App\Services\Sla\PriorityStageCalculator;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * BRD BR-PRI-03 with VIP SLA: Medium = 168h, Urgent = 6h, High = 24h.
 */
class PriorityStageCalculatorTest extends TestCase
{
    private const H = 3600;

    private PriorityStageCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new PriorityStageCalculator;
    }

    public function test_uc1_upgrade_after_one_hour_keeps_only_the_extra_time(): void
    {
        // Created 08:00, worked 1h, Medium -> Urgent at 09:00.
        $result = $this->calculate('upgrade', newGoal: 6 * self::H, used: 1 * self::H, previousEffective: 168 * self::H, at: '09:00');

        $this->assertSame(PriorityStageCalculator::SCENARIO_UPGRADE_PASS, $result['scenario']);
        $this->assertSame(3 * self::H, $result['extra_time']);         // min(167h, 50% x 6h)
        $this->assertSame(4 * self::H, $result['effective_sla']);      // used 1h + extra 3h
        $this->assertSame('12:00', $result['due_at']->format('H:i'));  // 09:00 + 3h
        $this->assertSame(PriorityStageCalculator::ELIGIBILITY_GRANTED, $result['eligibility']);
        $this->assertFalse($result['reset_layer_budgets']);
    }

    public function test_uc1_extra_time_is_capped_by_the_previous_remaining_time(): void
    {
        $result = $this->calculate('upgrade', newGoal: 6 * self::H, used: 166 * self::H, previousEffective: 168 * self::H, at: '09:00');

        $this->assertSame(2 * self::H, $result['extra_time']);         // min(2h, 3h)
        $this->assertSame(168 * self::H, $result['effective_sla']);
        $this->assertSame('11:00', $result['due_at']->format('H:i'));
    }

    public function test_due_date_adds_back_waiting_time_already_spent(): void
    {
        // Created 08:00, Waiting 08:10-10:10, change at 10:20 with 20 minutes used.
        $result = $this->calculate('upgrade', newGoal: 6 * self::H, used: 20 * 60, previousEffective: 168 * self::H, at: '10:20');

        $this->assertSame(3 * self::H + 20 * 60, $result['effective_sla']);
        $this->assertSame('13:20', $result['due_at']->format('H:i'));  // not 11:20
    }

    public function test_uc2_upgrade_after_overdue_grants_nothing_and_keeps_the_old_due(): void
    {
        $result = $this->calculate(
            'upgrade', newGoal: 6 * self::H, used: 30 * self::H, previousEffective: 24 * self::H,
            at: '09:00', previousDue: '2026-08-11T08:00:00Z'
        );

        $this->assertSame(PriorityStageCalculator::SCENARIO_UPGRADE_FAIL, $result['scenario']);
        $this->assertSame(0, $result['extra_time']);
        $this->assertSame(24 * self::H, $result['effective_sla']);
        $this->assertSame('2026-08-11T08:00:00+00:00', $result['due_at']->toIso8601String());
        $this->assertSame('ineligible', $result['eligibility']);
        $this->assertTrue($result['previous_failed']);
        $this->assertFalse($result['reset_layer_budgets']);
    }

    public function test_previous_stage_recorded_as_fail_is_treated_as_overdue(): void
    {
        $result = $this->calculate('upgrade', newGoal: 6 * self::H, used: 1 * self::H, previousEffective: 168 * self::H, at: '09:00', previousFailed: true);

        $this->assertSame(PriorityStageCalculator::SCENARIO_UPGRADE_FAIL, $result['scenario']);
        $this->assertSame(0, $result['extra_time']);
    }

    public function test_uc3_downgrade_applies_the_new_standard_sla_and_resets_layers(): void
    {
        // Urgent 6h -> High 24h after 1h.
        $result = $this->calculate('downgrade', newGoal: 24 * self::H, used: 1 * self::H, previousEffective: 6 * self::H, at: '09:00');

        $this->assertSame(PriorityStageCalculator::SCENARIO_DOWNGRADE_PASS, $result['scenario']);
        $this->assertSame(0, $result['extra_time']);
        $this->assertSame(24 * self::H, $result['effective_sla']);
        $this->assertSame('2026-08-11T08:00:00+00:00', $result['due_at']->toIso8601String()); // 09:00 + 23h
        $this->assertTrue($result['reset_layer_budgets']);
    }

    public function test_uc4_downgrade_after_overdue_applies_new_sla_but_keeps_layers(): void
    {
        $result = $this->calculate('downgrade', newGoal: 24 * self::H, used: 7 * self::H, previousEffective: 6 * self::H, at: '09:00');

        $this->assertSame(PriorityStageCalculator::SCENARIO_DOWNGRADE_FAIL, $result['scenario']);
        $this->assertSame(24 * self::H, $result['effective_sla']);
        $this->assertTrue($result['previous_failed']);
        $this->assertSame('2026-08-11T02:00:00+00:00', $result['due_at']->toIso8601String()); // 09:00 + 17h
        $this->assertFalse($result['reset_layer_budgets']);
    }

    public function test_change_within_initial_window_is_the_initial_priority(): void
    {
        $result = $this->calculate('upgrade', newGoal: 6 * self::H, used: 10, previousEffective: 168 * self::H, at: '08:00', initial: true);

        $this->assertSame(PriorityStageCalculator::SCENARIO_INITIAL, $result['scenario']);
        $this->assertSame(0, $result['extra_time']);
        $this->assertSame(6 * self::H, $result['effective_sla']);
        $this->assertTrue($result['reset_layer_budgets']);
    }

    private function calculate(
        string $direction,
        int $newGoal,
        int $used,
        int $previousEffective,
        string $at,
        bool $previousFailed = false,
        ?string $previousDue = null,
        bool $initial = false
    ): array {
        return $this->calculator->calculate(
            $direction,
            $initial,
            $newGoal,
            $used,
            $previousEffective,
            $previousFailed,
            $previousDue ? Carbon::parse($previousDue) : null,
            Carbon::parse("2026-08-10T{$at}:00Z")
        );
    }
}
