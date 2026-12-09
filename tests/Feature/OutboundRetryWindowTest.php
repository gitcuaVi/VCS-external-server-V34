<?php

namespace Tests\Feature;

use App\Jobs\ExecuteFreshdeskOutboundOperationJob;
use App\Models\FreshdeskOutboundOperation;
use App\Services\Queue\FreshdeskOutboundDispatcher;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Every way an outbound operation returns to the queue (rate limit, busy
 * ticket, Redis failure, expired lease) goes through the dispatcher, so the
 * retry window is enforced there: no operation waits for ever.
 */
class OutboundRetryWindowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-09 12:00:00');
        Queue::fake();
        config(['freshdesk.outbound_retry.window_hours' => 4]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_waiting_operation_inside_the_window_is_sent(): void
    {
        $operation = $this->operation('ready', ageHours: 1);

        app(FreshdeskOutboundDispatcher::class)->dispatch(10);

        Queue::assertPushed(ExecuteFreshdeskOutboundOperationJob::class);
        $this->assertSame('dispatched', $operation->fresh()->state);
    }

    public function test_an_operation_still_waiting_after_the_window_stops_as_failed(): void
    {
        $operation = $this->operation('ready', ageHours: 5, lastError: 'Freshdesk API rate limit');

        app(FreshdeskOutboundDispatcher::class)->dispatch(10);

        Queue::assertNothingPushed();
        $operation = $operation->fresh();
        $this->assertSame('failed', $operation->state);
        $this->assertNotNull($operation->completed_at);
        $this->assertStringContainsString('4 giờ', (string) $operation->last_error);
        $this->assertStringContainsString('rate limit', (string) $operation->last_error);
    }

    public function test_an_operation_whose_lease_keeps_expiring_also_stops_after_the_window(): void
    {
        $operation = $this->operation('processing', ageHours: 6, extra: [
            'lease_token' => (string) Str::uuid(),
            'visibility_at' => now()->subMinute(),
        ]);

        app(FreshdeskOutboundDispatcher::class)->dispatch(10);

        Queue::assertNothingPushed();
        $operation = $operation->fresh();
        $this->assertSame('failed', $operation->state);
        $this->assertNull($operation->lease_token);
    }

    public function test_the_window_follows_the_setting(): void
    {
        config(['freshdesk.outbound_retry.window_hours' => 8]);
        $operation = $this->operation('ready', ageHours: 5);

        app(FreshdeskOutboundDispatcher::class)->dispatch(10);

        $this->assertSame('dispatched', $operation->fresh()->state);
    }

    private function operation(string $state, int $ageHours, ?string $lastError = null, array $extra = []): FreshdeskOutboundOperation
    {
        $operation = FreshdeskOutboundOperation::create(array_merge([
            'operation_id' => (string) Str::uuid(),
            'idempotency_key' => 'sync_sla:window-test:'.Str::uuid(),
            'ticket_id' => 95001,
            'operation_type' => 'sync_sla',
            'coalesce_key' => 'sync_sla',
            'generation' => 0,
            'sync_epoch' => 0,
            'operation_version' => 1,
            'payload' => [],
            'state' => $state,
            'attempt_count' => 3,
            'available_at' => now()->subMinute(),
            'last_error' => $lastError,
        ], $extra));
        FreshdeskOutboundOperation::query()->whereKey($operation->operation_id)
            ->update(['created_at' => now()->subHours($ageHours)]);

        return $operation->fresh();
    }
}
