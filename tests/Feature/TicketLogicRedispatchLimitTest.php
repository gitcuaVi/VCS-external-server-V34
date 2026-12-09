<?php

namespace Tests\Feature;

use App\Jobs\ProcessTicketEventJob;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketLogicOutbox;
use App\Services\Queue\TicketLogicOutboxDispatcher;
use App\Services\RocketChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A ticket handed out again and again without finishing (worker died, Redis
 * down) is blocked after a limit, so it shows up for an operator instead of
 * looping for ever.
 */
class TicketLogicRedispatchLimitTest extends TestCase
{
    use RefreshDatabase;

    private const TICKET = 96001;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['freshdesk.ticket_logic.max_redispatch' => 3]);
        Ticket::create(['ticket_id' => self::TICKET, 'status' => 'Open', 'priority' => 'High', 'fd_created_at' => '2026-12-09T08:00:00Z']);
        $this->mock(RocketChatService::class)->shouldIgnoreMissing();
    }

    public function test_an_expired_lease_is_handed_out_again_up_to_the_limit(): void
    {
        $outbox = $this->outbox('dispatched', ['visibility_at' => now()->subSecond()]);

        for ($round = 1; $round <= 3; $round++) {
            app(TicketLogicOutboxDispatcher::class)->dispatch(10);
            $outbox = $outbox->fresh();
            $this->assertSame('dispatched', $outbox->state, "round {$round}");
            $this->assertSame($round, $outbox->redispatch_count);
            $outbox->update(['visibility_at' => now()->subSecond()]);
        }

        Queue::assertPushed(ProcessTicketEventJob::class, 3);
    }

    public function test_past_the_limit_the_ticket_is_blocked_and_shows_as_failed_events(): void
    {
        $event = $this->event('queued');
        $outbox = $this->outbox('dispatched', [
            'visibility_at' => now()->subSecond(),
            'redispatch_count' => 3,
        ]);

        app(TicketLogicOutboxDispatcher::class)->dispatch(10);

        Queue::assertNothingPushed();
        $outbox = $outbox->fresh();
        $this->assertSame('blocked', $outbox->state);
        $this->assertNull($outbox->lease_token);
        $this->assertStringContainsString('quá 3 lần', (string) $outbox->last_error);
        $this->assertSame(TicketEvent::STATUS_FAILED, $event->fresh()->status);
    }

    public function test_a_failed_redis_dispatch_counts_and_is_bounded_too(): void
    {
        // Four failed hand-outs so far: one more than the limit of three.
        $outbox = $this->outbox('ready', ['redispatch_count' => 4]);

        app(TicketLogicOutboxDispatcher::class)->dispatch(10);

        Queue::assertNothingPushed();
        $this->assertSame('blocked', $outbox->fresh()->state);
    }

    public function test_a_mass_block_sends_only_a_few_alerts_in_one_run(): void
    {
        $rocket = \Mockery::mock(RocketChatService::class);
        $rocket->shouldReceive('sendSystemErrorAlert')->times(3);
        $this->app->instance(RocketChatService::class, $rocket);

        $this->outbox('dispatched', ['visibility_at' => now()->subSecond(), 'redispatch_count' => 3]);
        foreach ([96002, 96003, 96004, 96005] as $ticketId) {
            Ticket::create(['ticket_id' => $ticketId, 'status' => 'Open', 'priority' => 'High', 'fd_created_at' => '2026-12-09T08:00:00Z']);
            $this->outbox('dispatched', [
                'ticket_id' => $ticketId,
                'visibility_at' => now()->subSecond(),
                'redispatch_count' => 3,
            ]);
        }

        app(TicketLogicOutboxDispatcher::class)->dispatch(10);

        $this->assertSame(5, TicketLogicOutbox::query()->where('state', 'blocked')->count());
    }

    public function test_a_normal_ticket_is_never_counted(): void
    {
        $outbox = $this->outbox('ready');

        app(TicketLogicOutboxDispatcher::class)->dispatch(10);

        $this->assertSame('dispatched', $outbox->fresh()->state);
        $this->assertSame(0, $outbox->fresh()->redispatch_count);
    }

    public function test_replay_is_not_counted_so_long_replays_are_never_cut(): void
    {
        $outbox = $this->outbox('replaying', [
            'dispatch_kind' => 'replay',
            'visibility_at' => now()->subSecond(),
            'redispatch_count' => 3,
        ]);

        app(TicketLogicOutboxDispatcher::class)->dispatch(10);

        $this->assertNotSame('blocked', $outbox->fresh()->state);
        $this->assertSame(3, $outbox->fresh()->redispatch_count);
    }

    public function test_a_new_event_on_a_blocked_ticket_starts_the_count_again(): void
    {
        $outbox = $this->outbox('blocked', ['redispatch_count' => 4]);
        $event = $this->event('pending', ['logic_generation' => null]);

        app(\App\Services\Queue\TicketLogicOutboxService::class)->requestForEvent($event);

        $outbox = $outbox->fresh();
        $this->assertSame('ready', $outbox->state);
        $this->assertSame(0, $outbox->redispatch_count);
    }

    private function outbox(string $state, array $overrides = []): TicketLogicOutbox
    {
        return TicketLogicOutbox::create(array_merge([
            'ticket_id' => self::TICKET,
            'state' => $state,
            'dispatch_kind' => 'normal',
            'requested_generation' => 1,
            'acked_generation' => 0,
            'sync_epoch' => 0,
            'available_at' => now()->subMinute(),
            'lease_token' => in_array($state, ['dispatched', 'replaying'], true) ? (string) Str::uuid() : null,
        ], $overrides));
    }

    private function event(string $status, array $overrides = []): TicketEvent
    {
        return TicketEvent::create(array_merge([
            'ticket_id' => self::TICKET,
            'idempotency_key' => 'redispatch-test:'.Str::uuid(),
            'event_type' => TicketEvent::EVENT_STATUS_CHANGED,
            'event_data' => ['ticket_data' => []],
            'field_changes' => [],
            'status' => $status,
            'event_timestamp' => '2026-12-09T10:00:00Z',
            'received_at' => '2026-12-09T10:00:00Z',
            'logic_generation' => 1,
        ], $overrides));
    }
}
