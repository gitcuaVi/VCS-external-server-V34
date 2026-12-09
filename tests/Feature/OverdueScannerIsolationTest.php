<?php

namespace Tests\Feature;

use App\Models\FreshdeskOutboundOperation;
use App\Models\Ticket;
use App\Services\Sla\OverdueSyncScanner;
use App\Services\Sla\SlaComplianceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/**
 * One ticket that makes the overdue scan throw must not stop the scan for the
 * others. Without isolation the same ticket would be first in line every
 * minute and no ticket would ever get its overdue sync.
 */
class OverdueScannerIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const BAD_TICKET = 93002;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-01 10:00:00');
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_failing_ticket_does_not_stop_the_ttr_scan_for_the_others(): void
    {
        foreach ([93001, self::BAD_TICKET, 93003] as $ticketId) {
            $this->overdueTtrTicket($ticketId);
        }
        $this->compliance(failFor: self::BAD_TICKET);

        $result = app(OverdueSyncScanner::class)->scan(500, Carbon::now());

        $this->assertSame(2, $result['ttr']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame([93001, 93003], $this->queuedTicketIds());
    }

    public function test_the_first_response_scan_is_isolated_too(): void
    {
        foreach ([93001, self::BAD_TICKET, 93003] as $ticketId) {
            $this->overdueRtTicket($ticketId);
        }
        $this->compliance(failFor: self::BAD_TICKET);

        $result = app(OverdueSyncScanner::class)->scan(500, Carbon::now());

        $this->assertSame(2, $result['rt']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame([93001, 93003], $this->queuedTicketIds());
    }

    public function test_the_failed_ticket_is_tried_again_next_scan_but_logged_once_per_ten_minutes(): void
    {
        $this->overdueTtrTicket(self::BAD_TICKET);
        $this->compliance(failFor: self::BAD_TICKET);
        Log::spy();

        $scanner = app(OverdueSyncScanner::class);
        $first = $scanner->scan(500, Carbon::now());
        $second = $scanner->scan(500, Carbon::now());

        $this->assertSame(1, $first['failed']);
        $this->assertSame(1, $second['failed'], 'the ticket stays a candidate and is retried');
        $this->assertSame([], $this->queuedTicketIds());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'skipped')
                && ($context['ticket_id'] ?? null) === self::BAD_TICKET)
            ->once();

        Carbon::setTestNow('2026-09-01 10:11:00');
        $scanner->scan(500, Carbon::now());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'skipped')
                && ($context['ticket_id'] ?? null) === self::BAD_TICKET)
            ->twice();
    }

    public function test_a_scan_without_failures_reports_none(): void
    {
        $this->overdueTtrTicket(93001);

        $result = app(OverdueSyncScanner::class)->scan(500, Carbon::now());

        $this->assertSame(1, $result['ttr']);
        $this->assertSame(0, $result['rt']);
        $this->assertSame(0, $result['failed']);
        $this->assertSame([93001], $this->queuedTicketIds());
    }

    public function test_a_failed_ticket_leaves_no_half_written_state_behind(): void
    {
        $this->overdueTtrTicket(self::BAD_TICKET);
        $this->compliance(failFor: self::BAD_TICKET);

        app(OverdueSyncScanner::class)->scan(500, Carbon::now());

        $this->assertSame(0, FreshdeskOutboundOperation::query()->count());
    }

    /** Fails recordScannerViolation for one ticket; every other call does nothing. */
    private function compliance(int $failFor): void
    {
        $this->partialMock(SlaComplianceService::class, function ($mock) use ($failFor): void {
            $mock->shouldReceive('recordScannerViolation')->andReturnUsing(
                function (Ticket $ticket) use ($failFor): void {
                    if ((int) $ticket->ticket_id === $failFor) {
                        throw new RuntimeException('boom');
                    }
                }
            );
        });
    }

    private function overdueTtrTicket(int $ticketId): void
    {
        $ticket = $this->ticket($ticketId);
        $ticket->getOrCreateTtrMetric()->update([
            'processing_mode' => 'priority-driven',
            'latest_due_date_ttr' => '2026-09-01 09:00:00',
        ]);
    }

    private function overdueRtTicket(int $ticketId): void
    {
        $ticket = $this->ticket($ticketId);
        $ticket->getOrCreateFirstResponseMetric()->update([
            'status' => 'running',
            'first_response_at' => null,
            'total_seconds' => 3600,
            'latest_due_date_rt' => '2026-09-01 09:00:00',
        ]);
    }

    private function ticket(int $ticketId): Ticket
    {
        return Ticket::create([
            'ticket_id' => $ticketId,
            'status' => 'Open',
            'priority' => 'High',
            'fd_created_at' => '2026-09-01 08:00:00',
        ]);
    }

    /** @return list<int> */
    private function queuedTicketIds(): array
    {
        return FreshdeskOutboundOperation::query()
            ->where('operation_type', 'sync_sla')
            ->orderBy('ticket_id')
            ->pluck('ticket_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
}
