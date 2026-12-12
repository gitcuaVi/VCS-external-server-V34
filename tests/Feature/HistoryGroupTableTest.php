<?php

namespace Tests\Feature;

use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketHistory;
use App\Services\Sla\HistoryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Group tab of the SLA Timeline History (UI-03), replaying ticket #20177 from
 * UAT: L1 -> L3, resolved, closed, then two reopens back to L1.
 */
class HistoryGroupTableTest extends TestCase
{
    use RefreshDatabase;

    private const L1 = 'L1 CSKH';

    private const L3 = 'L3 Data Security';

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ticket = Ticket::create([
            'ticket_id' => 20177,
            'subject' => 'E2',
            'status' => 'Processing',
            'priority' => 'Medium',
            'fd_created_at' => '2026-12-01T07:16:00Z',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_reopen_that_changes_status_and_group_together_shows_the_group_change(): void
    {
        $rows = $this->replayTicket20177();

        $reopen = $rows[5];
        $this->assertSame('15:25 01/12/2026', $reopen['from_time']);
        $this->assertSame('Update Group', $reopen['event']);
        $this->assertSame(self::L3.' -> '.self::L1, $reopen['from_to']);
        $this->assertSame(self::L1, $reopen['active_group']);
        $this->assertSame('Processing', $reopen['status']);
    }

    public function test_active_group_is_the_group_during_the_row(): void
    {
        $rows = $this->replayTicket20177();

        // 15:18 -> 15:20 is still L1; the move to L3 starts the next row.
        $this->assertSame(['15:18 01/12/2026', 'Status Change', self::L1, self::L1.' -> '.self::L1],
            [$rows[1]['from_time'], $rows[1]['event'], $rows[1]['active_group'], $rows[1]['from_to']]);
        $this->assertSame(['15:20 01/12/2026', 'Update Group', self::L3, self::L1.' -> '.self::L3],
            [$rows[2]['from_time'], $rows[2]['event'], $rows[2]['active_group'], $rows[2]['from_to']]);
    }

    public function test_rows_cover_the_timeline_without_gaps_and_keep_durations(): void
    {
        $rows = $this->replayTicket20177();

        $this->assertCount(8, $rows);
        $this->assertSame('New assign', $rows[0]['event']);
        $this->assertSame('Unassigned -> '.self::L1, $rows[0]['from_to']);
        $this->assertSame('1h 1m 37s', $rows[0]['duration']);
        $this->assertSame('3m 37s', $rows[5]['duration']);
        for ($i = 1; $i < count($rows); $i++) {
            $this->assertSame($rows[$i - 1]['to_time'], $rows[$i]['from_time']);
        }
        // The last row is the open period: no end time yet.
        $this->assertSame('---', $rows[7]['to_time']);
    }

    public function test_time_type_follows_the_brd_run_pause_end_status_classes(): void
    {
        $rows = $this->replayTicket20177();

        $this->assertSame(
            ['Run Status', 'Run Status', 'Run Status', 'End Status', 'End Status', 'Run Status', 'End Status', 'Run Status'],
            array_column($rows, 'time_type')
        );
    }

    public function test_pending_and_waiting_rows_are_pause_status(): void
    {
        $this->log('c', '1', '2026-12-01T01:00:00Z');
        $this->log('g', self::L1, '2026-12-01T01:00:00Z');
        $this->log('s', 'O', '2026-12-01T01:00:00Z');
        $this->log('s', 'P', '2026-12-01T01:10:00Z');
        $this->log('s', 'Wfc', '2026-12-01T01:20:00Z');
        Carbon::setTestNow('2026-12-01T01:30:00Z');

        $rows = $this->groupRows();

        $this->assertSame(['Run Status', 'Pause Status', 'Pause Status'], array_column($rows, 'time_type'));
        $this->assertSame(['Open', 'Pending', 'Waiting For Customer'], array_column($rows, 'status'));
    }

    private function replayTicket20177(): array
    {
        $this->log('c', '1', '2026-12-01T07:16:23Z');
        $this->log('g', self::L1, '2026-12-01T07:16:23Z');
        $this->log('s', 'O', '2026-12-01T07:16:23Z');
        $this->log('s', 'Pr', '2026-12-01T08:18:00Z');
        $this->log('g', self::L3, '2026-12-01T08:20:00Z');
        $this->log('s', 'R', '2026-12-01T08:21:00Z');
        $this->log('s', 'C', '2026-12-01T08:22:00Z');
        // Reopen 1: one Freshdesk update sets Processing and L1 at the same second.
        $this->log('s', 'Pr', '2026-12-01T08:25:00Z');
        $this->log('g', self::L1, '2026-12-01T08:25:00Z');
        $this->log('s', 'C', '2026-12-01T08:28:37Z');
        // Reopen 2: already L1, so only the status changes.
        $this->log('s', 'Pr', '2026-12-01T08:30:00Z');
        Carbon::setTestNow('2026-12-01T12:17:00Z');

        return $this->groupRows();
    }

    private function groupRows(): array
    {
        return app(HistoryService::class)->buildTables($this->ticket->ticket_id)['group'];
    }

    private function log(string $key, string $value, string $at): void
    {
        $event = TicketEvent::create([
            'ticket_id' => $this->ticket->ticket_id,
            'idempotency_key' => hash('sha256', $key.$value.$at),
            'event_type' => TicketEvent::EVENT_STATUS_CHANGED,
            'event_data' => [],
            'field_changes' => [],
            'status' => TicketEvent::STATUS_PROCESSED,
            'event_timestamp' => $at,
            'received_at' => $at,
        ]);

        TicketHistory::create([
            'ticket_id' => $this->ticket->ticket_id,
            'ticket_event_id' => $event->id,
            'event_key' => $key,
            'event_value' => $value,
            'occurred_at' => $at,
        ]);
    }
}
