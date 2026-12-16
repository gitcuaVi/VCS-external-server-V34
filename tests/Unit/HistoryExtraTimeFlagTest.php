<?php

namespace Tests\Unit;

use App\Models\Ticket;
use App\Services\Sla\HistoryService;
use Tests\TestCase;

class HistoryExtraTimeFlagTest extends TestCase
{
    private const TWO_HOURS = 7200;

    public function test_extra_time_is_shown_when_the_priority_extra_time_flag_is_on(): void
    {
        config(['freshdesk.priority_extra_time_enabled' => true]);

        $this->assertSame('2h', $this->extraTimeCell(self::TWO_HOURS));
    }

    public function test_extra_time_is_hidden_when_the_priority_extra_time_flag_is_off(): void
    {
        config(['freshdesk.priority_extra_time_enabled' => false]);

        $this->assertSame('---', $this->extraTimeCell(self::TWO_HOURS));
    }

    public function test_zero_extra_time_stays_hidden_when_the_flag_is_on(): void
    {
        config(['freshdesk.priority_extra_time_enabled' => true]);

        $this->assertSame('---', $this->extraTimeCell(0));
    }

    private function extraTimeCell(int $grantedSeconds): string
    {
        $stage = (object) [
            'priority_stage_number' => 2,
            'priority' => 'High',
            'metrics' => collect([(object) [
                'metric_type' => 'ttr',
                'sla_goal_seconds' => 6 * 3600,
                'used_at_checkpoint_seconds' => null,
                'used_before_seconds' => 3600,
                'extra_time_granted_seconds' => $grantedSeconds,
                'metric_result' => 'pending',
            ]]),
            'opened_at' => null,
            'checkpoint_at' => null,
        ];

        $method = new \ReflectionMethod(HistoryService::class, 'formatPriorityStages');
        $rows = $method->invoke(
            app(HistoryService::class),
            new Ticket(['ticket_type' => 'VIP SLA']),
            collect([$stage]),
            'ttr'
        );

        return $rows[0]['extra_time'];
    }
}
