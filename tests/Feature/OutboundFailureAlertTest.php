<?php

namespace Tests\Feature;

use App\Jobs\ExecuteFreshdeskOutboundOperationJob;
use App\Models\FreshdeskOutboundOperation;
use App\Services\FreshdeskApiService;
use App\Services\Queue\FreshdeskOutboundService;
use App\Services\RocketChatService;
use App\Services\Sla\AppTimerSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * A priority Due Date push that fails for good must raise a Rocket.Chat alert;
 * other failed operations keep their log-only behaviour.
 */
class OutboundFailureAlertTest extends TestCase
{
    use RefreshDatabase;

    private const TICKET_ID = 880001;

    public function test_a_failed_priority_due_push_raises_a_system_alert(): void
    {
        $this->mock(RocketChatService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('sendSystemErrorAlert')
                ->once()
                ->withArgs(fn ($exception, $ticketId, $task): bool => $ticketId === self::TICKET_ID
                    && $task === FreshdeskOutboundService::SYNC_PRIORITY_DUE)
                ->andReturnTrue();
        });

        $operation = $this->runFailingOperation(FreshdeskOutboundService::SYNC_PRIORITY_DUE);

        $this->assertSame('failed', $operation->fresh()->state);
    }

    public function test_other_failed_operations_raise_no_alert(): void
    {
        $this->mock(RocketChatService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('sendSystemErrorAlert');
        });

        $operation = $this->runFailingOperation('sync_sla');

        $this->assertSame('failed', $operation->fresh()->state);
    }

    /** The ticket is not tracked, so the operation fails permanently. */
    private function runFailingOperation(string $type): FreshdeskOutboundOperation
    {
        $lease = (string) Str::uuid();
        $operation = new FreshdeskOutboundOperation;
        $operation->forceFill([
            'operation_id' => (string) Str::uuid(),
            'idempotency_key' => 'test:'.Str::uuid(),
            'ticket_id' => self::TICKET_ID,
            'operation_type' => $type,
            'coalesce_key' => $type,
            'generation' => 0,
            'sync_epoch' => 0,
            'operation_version' => 1,
            'state' => 'dispatched',
            'lease_token' => $lease,
            'available_at' => now(),
        ])->save();

        (new ExecuteFreshdeskOutboundOperationJob($operation->operation_id, $lease, 0, 0, 1))
            ->handle(app(AppTimerSyncService::class), app(FreshdeskApiService::class));

        return $operation;
    }
}
