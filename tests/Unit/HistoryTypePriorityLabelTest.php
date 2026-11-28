<?php

namespace Tests\Unit;

use App\Models\Ticket;
use App\Services\Sla\HistoryService;
use Tests\TestCase;

class HistoryTypePriorityLabelTest extends TestCase
{
    public function test_label_uses_the_ticket_type(): void
    {
        $this->assertSame('VVIP SLA - High', $this->label('VVIP SLA'));
    }

    public function test_ticket_without_type_shows_the_default_sla_policy_type(): void
    {
        // Tickets created without a Freshdesk Type are timed with the default policy.
        $this->assertSame('VIP SLA - High', $this->label(null));
        $this->assertSame('VIP SLA - High', $this->label(''));
    }

    private function label(?string $ticketType): string
    {
        $ticket = new Ticket(['ticket_type' => $ticketType]);
        $stage = (object) [
            'priority_stage_number' => 1,
            'priority' => 'High',
            'metrics' => collect(),
            'opened_at' => null,
            'checkpoint_at' => null,
        ];

        $method = new \ReflectionMethod(HistoryService::class, 'formatPriorityStages');
        $rows = $method->invoke(app(HistoryService::class), $ticket, collect([$stage]), 'ttr');

        return $rows[0]['type_priority'];
    }
}
