<?php

namespace Tests\Feature;

use App\Exceptions\FreshdeskApiRateLimitExceededException;
use App\Jobs\ExecuteFreshdeskOutboundOperationJob;
use App\Models\FreshdeskGroup;
use App\Models\FreshdeskOutboundOperation;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketSlaStage;
use App\Models\TicketSlaStageMetric;
use App\Services\FreshdeskApiRateLimiter;
use App\Services\FreshdeskApiService;
use App\Services\Sla\AppTimerSyncService;
use App\Services\Sla\ReopenLifecycleService;
use App\Services\Sla\RequesterRepliedHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Release 2, REOPEN_LIFECYCLE_ENABLED = true (BRD BR-REO-01/02, V.7, V.8).
 * Ticket resolved 2026-08-01 10:00, closed 2026-08-02 10:00; threshold 7 days.
 */
class ReopenLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const L1_GROUP_ID = 5001;

    private const REQUESTER_ID = 777001;

    /** @var callable(Request): mixed */
    private $freshdesk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freshdesk = fn (Request $request) => Http::response(['success' => true, 'tags' => []], 200);

        config([
            'freshdesk.reopen_lifecycle_enabled' => true,
            'freshdesk.reopen_threshold_minutes' => 7 * 24 * 60,
            'freshdesk.reopen_group_id' => null,
            'freshdesk.domain' => 'qa.freshdesk.test',
            'freshdesk.api_key' => 'qa-key',
        ]);
        // One stub for the whole test; a test swaps $this->freshdesk to script responses.
        Http::fake(fn (Request $request) => ($this->freshdesk)($request));

        FreshdeskGroup::create([
            'group_id' => (string) self::L1_GROUP_ID,
            'name' => 'L1 CSKH',
            'main_layer' => 'L1',
            'is_active' => true,
            'is_default_assignment' => true,
        ]);
    }

    public function test_reply_within_seven_days_reopens_the_same_ticket(): void
    {
        $ticket = $this->closedTicket();

        $action = $this->reply($ticket, '2026-08-05T10:00:00Z');   // 3 days after Closed

        $this->assertSame(ReopenLifecycleService::ACTION_REOPEN, $action);

        $operation = FreshdeskOutboundOperation::query()->where('operation_type', 'reopen_ticket')->sole();
        $this->assertSame(7, $operation->payload['status']);                       // Processing
        $this->assertSame(self::L1_GROUP_ID, $operation->payload['group_id']);
        $this->assertSame(1, $operation->payload['reopen_number']);
        $this->assertSame(3 * 86400, $operation->payload['elapsed_seconds']);

        $stage = TicketSlaStage::query()->where('trigger_type', 'reopen')->with('metrics')->sole();
        $this->assertNull($stage->priority_stage_number);
        $this->assertSame('not_applicable', $stage->metrics->firstWhere('metric_type', 'rt')->metric_result);
        $this->assertSame('2026-08-05T10:00:00+00:00', $ticket->fresh()->reopened_at->toIso8601String());

        $initial = TicketSlaStage::query()->where('trigger_type', 'initial')->sole();
        $this->assertNotNull($initial->checkpoint_at);
    }

    public function test_elapsed_time_counts_from_resolved_when_the_ticket_is_resolved(): void
    {
        $ticket = $this->resolvedTicket();

        // 7 days + 1 hour after Resolved -> beyond the threshold.
        $action = $this->reply($ticket, '2026-08-08T11:00:00Z');

        $this->assertSame(ReopenLifecycleService::ACTION_FOLLOWUP, $action);
    }

    public function test_freshdesk_auto_reopen_just_before_the_reply_still_counts_as_a_reply_on_a_closed_ticket(): void
    {
        $ticket = $this->closedTicket();
        $this->statusEvent($ticket, 'Closed', 'Open', '2026-08-05T09:59:55Z');
        $ticket->update(['status' => 'Open']);

        $decision = app(ReopenLifecycleService::class)->decide($ticket->fresh(), $this->replyEvent($ticket, '2026-08-05T10:00:00Z'));

        $this->assertSame(ReopenLifecycleService::ACTION_REOPEN, $decision['action']);
        $this->assertTrue($decision['freshdesk_reopened']);
        $this->assertSame('Closed', $decision['ended_status']);
    }

    public function test_reply_after_seven_days_requests_a_new_ticket_in_l1(): void
    {
        $ticket = $this->closedTicket();

        $action = $this->reply($ticket, '2026-08-10T10:00:01Z');   // 8 days after Closed

        $this->assertSame(ReopenLifecycleService::ACTION_FOLLOWUP, $action);
        $operation = FreshdeskOutboundOperation::query()->where('operation_type', 'create_followup_ticket')->sole();
        $create = $operation->payload['create_payload'];
        $this->assertSame('Login error', $create['subject']);
        $this->assertSame(self::REQUESTER_ID, $create['requester_id']);
        // Freshdesk applies its own default status and priority to the new ticket.
        $this->assertArrayNotHasKey('status', $create);
        $this->assertArrayNotHasKey('priority', $create);
        $this->assertSame(self::L1_GROUP_ID, $create['group_id']);
        $this->assertSame(['subject', 'requester_id', 'group_id'], array_keys($create));
        $this->assertStringContainsString('#'.$ticket->ticket_id, $operation->payload['note_body']);
        // The note names the 7-day rule, not the 8 days that really passed.
        $this->assertStringContainsString('sau 7 ngày', $operation->payload['note_body']);
        $this->assertNull($operation->payload['restore_status']);
        $this->assertSame(0, TicketSlaStage::query()->where('trigger_type', 'reopen')->count());
    }

    public function test_after_seven_days_a_freshdesk_auto_reopen_is_put_back_to_closed(): void
    {
        $ticket = $this->closedTicket();
        $this->statusEvent($ticket, 'Closed', 'Open', '2026-08-10T10:00:03Z');

        $this->reply($ticket, '2026-08-10T10:00:01Z');

        $operation = FreshdeskOutboundOperation::query()->where('operation_type', 'create_followup_ticket')->sole();
        $this->assertSame(5, $operation->payload['restore_status']);                // Closed
    }

    public function test_reply_on_a_running_ticket_does_nothing(): void
    {
        $ticket = $this->closedTicket();
        // Agent reopened it a day earlier.
        $this->statusEvent($ticket, 'Closed', 'Open', '2026-08-04T10:00:00Z');
        $ticket->update(['status' => 'Open']);

        $this->assertSame(ReopenLifecycleService::ACTION_NONE, $this->reply($ticket->fresh(), '2026-08-05T10:00:00Z'));
        $this->assertSame(0, FreshdeskOutboundOperation::query()->count());
    }

    public function test_two_replies_before_the_reopen_takes_effect_reopen_only_once(): void
    {
        $ticket = $this->closedTicket();

        $this->reply($ticket, '2026-08-05T10:00:00Z');
        $second = $this->reply($ticket->fresh(), '2026-08-05T10:00:30Z');

        $this->assertSame(ReopenLifecycleService::ACTION_NONE, $second);
        $this->assertSame(1, TicketSlaStage::query()->where('trigger_type', 'reopen')->count());
        $this->assertSame(1, FreshdeskOutboundOperation::query()->where('operation_type', 'reopen_ticket')->count());
    }

    public function test_each_reply_after_seven_days_creates_its_own_new_ticket(): void
    {
        $ticket = $this->closedTicket();

        $first = $this->reply($ticket, '2026-08-10T10:00:01Z');
        $second = $this->reply($ticket->fresh(), '2026-08-10T10:05:00Z');

        $this->assertSame(ReopenLifecycleService::ACTION_FOLLOWUP, $first);
        $this->assertSame(ReopenLifecycleService::ACTION_FOLLOWUP, $second);
        $this->assertSame(2, FreshdeskOutboundOperation::query()->where('operation_type', 'create_followup_ticket')->count());
        $this->assertSame(0, FreshdeskOutboundOperation::query()->where('operation_type', 'reopen_ticket')->count());
    }

    public function test_the_same_reply_after_seven_days_creates_only_one_new_ticket(): void
    {
        $ticket = $this->closedTicket();
        $event = $this->replyEvent($ticket, '2026-08-10T10:00:01Z');
        $service = app(ReopenLifecycleService::class);

        $service->handleRequesterReply($ticket, $event);
        $repeat = $service->handleRequesterReply($ticket->fresh(), $event);

        $this->assertSame(ReopenLifecycleService::ACTION_NONE, $repeat);
        $this->assertSame(1, FreshdeskOutboundOperation::query()->where('operation_type', 'create_followup_ticket')->count());
    }

    public function test_the_same_reply_event_is_handled_once(): void
    {
        $ticket = $this->closedTicket();
        $event = $this->replyEvent($ticket, '2026-08-05T10:00:00Z');

        app(RequesterRepliedHandler::class)->handle($ticket->ticket_id, [], $event);
        app(RequesterRepliedHandler::class)->handle($ticket->ticket_id, [], $event);

        $this->assertSame(1, FreshdeskOutboundOperation::query()->count());
    }

    public function test_second_reopen_counts_from_the_latest_close_and_numbers_two(): void
    {
        $ticket = $this->closedTicket();
        $this->reply($ticket, '2026-08-05T10:00:00Z');

        // Freshdesk: Closed -> Processing (the reopen), then closed again on 08-20.
        $this->statusEvent($ticket, 'Closed', 'Processing', '2026-08-05T10:00:05Z');
        $this->statusEvent($ticket, 'Processing', 'Closed', '2026-08-20T10:00:00Z');
        $ticket->update(['status' => 'Closed']);

        // 2 days after the second close; 18 days after the first one.
        $this->reply($ticket->fresh(), '2026-08-22T10:00:00Z');

        $operations = FreshdeskOutboundOperation::query()->where('operation_type', 'reopen_ticket')->orderBy('created_at')->get();
        $this->assertCount(2, $operations);
        $this->assertSame(2, $operations->last()->payload['reopen_number']);
        $this->assertSame(2 * 86400, $operations->last()->payload['elapsed_seconds']);
    }

    public function test_flag_off_keeps_release_one_behaviour(): void
    {
        config(['freshdesk.reopen_lifecycle_enabled' => false]);
        $ticket = $this->closedTicket();

        $this->assertSame(ReopenLifecycleService::ACTION_NONE, $this->reply($ticket, '2026-08-05T10:00:00Z'));
        $this->assertSame(0, FreshdeskOutboundOperation::query()->count());
    }

    public function test_reopen_operation_sets_processing_group_and_reopened_tag(): void
    {
        $ticket = $this->closedTicket();
        $this->reply($ticket, '2026-08-05T10:00:00Z');
        $this->freshdesk = fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['id' => 1, 'tags' => ['vip']], 200)
            : Http::response(['success' => true], 200);

        $this->runOperation('reopen_ticket', 'reopenTicket');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request['status'] === 7
            && $request['group_id'] === self::L1_GROUP_ID
            && in_array('Reopened (1)', $request['tags'], true)
            && in_array('vip', $request['tags'], true));
    }

    public function test_followup_operation_creates_the_ticket_adds_the_note_and_restores_the_old_status(): void
    {
        $ticket = $this->closedTicket();
        $this->statusEvent($ticket, 'Closed', 'Open', '2026-08-10T10:00:03Z');
        $this->reply($ticket, '2026-08-10T10:00:01Z');
        $newTicket = Ticket::create([
            'ticket_id' => 99001,
            'status' => 'Open',
            'priority' => 'Medium',
            'fd_created_at' => '2026-08-10T10:00:10Z',
        ]);

        $this->freshdesk = function (Request $request) {
            if ($request->method() === 'GET') {
                return Http::response(['results' => [], 'total' => 0], 200);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/api/v2/tickets')) {
                return Http::response(['id' => 99001], 201);
            }

            return Http::response(['success' => true], 200);
        };

        $remote = $this->runOperation('create_followup_ticket', 'createFollowupTicket');

        $this->assertSame('99001', $remote);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/v2/tickets')
            && $request['requester_id'] === self::REQUESTER_ID);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/tickets/99001/notes')
            && $request['private'] === true);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/tickets/'.$ticket->ticket_id)
            && $request['status'] === 5);
        $this->assertSame($ticket->ticket_id, (int) $newTicket->fresh()->source_ticket_id);
        $this->assertSame(ReopenLifecycleService::CREATION_REASON, $newTicket->fresh()->creation_reason);
    }

    public function test_reopen_operation_adds_no_operation_tag_and_removes_old_ones(): void
    {
        $ticket = $this->closedTicket();
        $this->reply($ticket, '2026-08-05T10:00:00Z');
        $this->freshdesk = fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['id' => 1, 'tags' => ['vip', 'v34op-0123456789abcdef0123']], 200)
            : Http::response(['success' => true], 200);

        $this->runOperation('reopen_ticket', 'reopenTicket');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request['tags'] === ['vip', 'Reopened (1)']);
    }

    public function test_reopen_operation_sends_nothing_when_the_reopened_tag_is_already_there(): void
    {
        $ticket = $this->closedTicket();
        $this->reply($ticket, '2026-08-05T10:00:00Z');
        $this->freshdesk = fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['id' => 1, 'tags' => ['vip', 'Reopened (1)']], 200)
            : Http::response(['success' => true], 200);

        $this->runOperation('reopen_ticket', 'reopenTicket');

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
    }

    public function test_followup_operation_saves_the_new_ticket_id_and_puts_no_tag_on_it(): void
    {
        $ticket = $this->closedTicket();
        $this->statusEvent($ticket, 'Closed', 'Open', '2026-08-10T10:00:03Z');
        $this->reply($ticket, '2026-08-10T10:00:01Z');
        $operation = FreshdeskOutboundOperation::query()->where('operation_type', 'create_followup_ticket')->sole();

        $this->freshdesk = fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/api/v2/tickets')
            ? Http::response(['id' => 99001], 201)
            : Http::response(['success' => true], 200);

        $remote = $this->runClaimedOperation($operation, 'createFollowupTicket');

        $this->assertSame('99001', $remote);
        $this->assertSame('99001', $operation->fresh()->remote_id);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/v2/tickets')
            && ! isset($request['tags']));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/search/tickets'));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/tickets/99001'));
    }

    public function test_followup_with_a_lost_response_stops_for_a_manual_check_and_never_posts_twice(): void
    {
        $ticket = $this->closedTicket();
        $this->statusEvent($ticket, 'Closed', 'Open', '2026-08-10T10:00:03Z');
        $this->reply($ticket, '2026-08-10T10:00:01Z');
        $operation = FreshdeskOutboundOperation::query()->where('operation_type', 'create_followup_ticket')->sole();

        $posts = 0;
        $this->freshdesk = function (Request $request) use (&$posts) {
            if ($request->method() === 'POST') {
                $posts++;
            }

            throw new \Illuminate\Http\Client\ConnectionException('timeout');
        };

        $lease = (string) Str::uuid();
        $operation->update(['state' => 'dispatched', 'lease_token' => $lease]);
        (new ExecuteFreshdeskOutboundOperationJob(
            $operation->operation_id,
            $lease,
            (int) $operation->generation,
            (int) $operation->sync_epoch,
            (int) $operation->operation_version
        ))->handle(app(AppTimerSyncService::class), app(FreshdeskApiService::class));

        $operation = $operation->fresh();
        $this->assertSame('failed', $operation->state);
        $this->assertStringContainsString('Kiểm tra trên Freshdesk', (string) $operation->last_error);
        $this->assertSame(1, $posts);
    }

    public function test_followup_retry_with_a_saved_ticket_id_never_creates_a_second_ticket(): void
    {
        $ticket = $this->closedTicket();
        $this->statusEvent($ticket, 'Closed', 'Open', '2026-08-10T10:00:03Z');
        $this->reply($ticket, '2026-08-10T10:00:01Z');
        $operation = FreshdeskOutboundOperation::query()->where('operation_type', 'create_followup_ticket')->sole();
        $operation->update(['remote_id' => '99001']);

        $this->freshdesk = fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['id' => 99001, 'tags' => ['L1', 'v34op-0123456789abcdef0123']], 200)
            : Http::response(['success' => true], 200);

        $remote = $this->runClaimedOperation($operation, 'createFollowupTicket');

        $this->assertSame('99001', $remote);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/search/tickets'));
    }

    public function test_followup_retry_after_a_rate_limit_on_the_link_note_still_finishes_the_ticket(): void
    {
        $ticket = $this->closedTicket();
        $this->statusEvent($ticket, 'Closed', 'Open', '2026-08-10T10:00:03Z');
        $this->reply($ticket, '2026-08-10T10:00:01Z');
        $newTicket = Ticket::create([
            'ticket_id' => 99001,
            'status' => 'Open',
            'priority' => 'Medium',
            'fd_created_at' => '2026-08-10T10:00:10Z',
        ]);
        $operation = FreshdeskOutboundOperation::query()->where('operation_type', 'create_followup_ticket')->sole();

        $this->freshdesk = function (Request $request) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/search/tickets')) {
                return Http::response(['results' => [], 'total' => 0], 200);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/api/v2/tickets')) {
                return Http::response(['id' => 99001], 201);
            }

            return Http::response(['id' => 99001, 'tags' => [], 'success' => true], 200);
        };

        // The global token bucket is empty exactly when the link note is added.
        $this->app->singleton(FreshdeskApiRateLimiter::class, fn () => new class extends FreshdeskApiRateLimiter
        {
            public int $noteAttempts = 0;

            public function __construct() {}

            public function acquire(string $action): void
            {
                if ($action === 'add_ticket_note' && $this->noteAttempts++ === 0) {
                    throw new FreshdeskApiRateLimitExceededException(5, 50, 60, $action);
                }
            }
        });

        try {
            $this->runClaimedOperation($operation, 'createFollowupTicket');
            $this->fail('The first run should stop on the rate limit.');
        } catch (FreshdeskApiRateLimitExceededException) {
            // The worker puts the operation back to ready and retries it.
        }

        $this->runClaimedOperation($operation->fresh(), 'createFollowupTicket');

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/tickets/99001/notes'));
        $this->assertSame($ticket->ticket_id, (int) $newTicket->fresh()->source_ticket_id);
        $this->assertFalse($operation->fresh()->payload['finish_pending']);
    }

    public function test_followup_with_a_failed_link_note_retries_without_creating_a_second_ticket(): void
    {
        $ticket = $this->closedTicket();
        $this->statusEvent($ticket, 'Closed', 'Open', '2026-08-10T10:00:03Z');
        $this->reply($ticket, '2026-08-10T10:00:01Z');
        $newTicket = Ticket::create([
            'ticket_id' => 99001,
            'status' => 'Open',
            'priority' => 'Medium',
            'fd_created_at' => '2026-08-10T10:00:10Z',
        ]);
        $operation = FreshdeskOutboundOperation::query()->where('operation_type', 'create_followup_ticket')->sole();

        $this->freshdesk = function (Request $request) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/search/tickets')) {
                return Http::response(['results' => [], 'total' => 0], 200);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/api/v2/tickets')) {
                return Http::response(['id' => 99001], 201);
            }
            if (str_ends_with($request->url(), '/tickets/99001/notes')) {
                return Http::response(['message' => 'server error'], 500);
            }

            return Http::response(['id' => 99001, 'tags' => [], 'success' => true], 200);
        };

        $lease = (string) Str::uuid();
        $operation->update(['state' => 'dispatched', 'lease_token' => $lease]);
        (new ExecuteFreshdeskOutboundOperationJob(
            $operation->operation_id,
            $lease,
            (int) $operation->generation,
            (int) $operation->sync_epoch,
            (int) $operation->operation_version
        ))->handle(app(AppTimerSyncService::class), app(FreshdeskApiService::class));

        // The ticket exists and is linked, but the note failed: the operation waits for a retry.
        $operation = $operation->fresh();
        $this->assertSame('ready', $operation->state);
        $this->assertSame('99001', $operation->remote_id);
        $this->assertStringContainsString('99001', (string) $operation->last_error);
        $this->assertTrue($operation->payload['finish_pending']);
        $this->assertArrayNotHasKey('link_note_added', $operation->payload);
        $this->assertSame($ticket->ticket_id, (int) $newTicket->fresh()->source_ticket_id);

        // The note works on the next run; the ticket is not created again.
        $this->freshdesk = fn (Request $request) => Http::response(['id' => 99001, 'success' => true], 200);
        $this->runClaimedOperation($operation, 'createFollowupTicket');

        $operation = $operation->fresh();
        $this->assertTrue($operation->payload['link_note_added']);
        $this->assertFalse($operation->payload['finish_pending']);
        $this->assertSame(1, collect(Http::recorded())->filter(
            fn (array $pair): bool => $pair[0]->method() === 'POST' && str_ends_with($pair[0]->url(), '/api/v2/tickets')
        )->count());
    }

    public function test_followup_retry_after_a_rate_limit_on_the_old_ticket_update_does_not_repeat_the_note(): void
    {
        $ticket = $this->closedTicket();
        $this->statusEvent($ticket, 'Closed', 'Open', '2026-08-10T10:00:03Z');
        $this->reply($ticket, '2026-08-10T10:00:01Z');
        $newTicket = Ticket::create([
            'ticket_id' => 99001,
            'status' => 'Open',
            'priority' => 'Medium',
            'fd_created_at' => '2026-08-10T10:00:10Z',
        ]);
        $operation = FreshdeskOutboundOperation::query()->where('operation_type', 'create_followup_ticket')->sole();
        // Freshdesk reopened the old ticket, so the finishing steps also put it back.
        $operation->update(['payload' => [...$operation->payload, 'restore_status' => 5]]);

        $this->freshdesk = function (Request $request) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/search/tickets')) {
                return Http::response(['results' => [], 'total' => 0], 200);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/api/v2/tickets')) {
                return Http::response(['id' => 99001], 201);
            }

            return Http::response(['id' => 99001, 'tags' => [], 'success' => true], 200);
        };

        // The bucket runs dry on the first old-ticket update, after the note went out.
        $this->app->singleton(FreshdeskApiRateLimiter::class, fn () => new class extends FreshdeskApiRateLimiter
        {
            public int $updateAttempts = 0;

            public function __construct() {}

            public function acquire(string $action): void
            {
                if ($action === 'update_ticket' && $this->updateAttempts++ === 0) {
                    throw new FreshdeskApiRateLimitExceededException(5, 50, 60, $action);
                }
            }
        });

        try {
            $this->runClaimedOperation($operation->fresh(), 'createFollowupTicket');
            $this->fail('The first run should stop on the rate limit.');
        } catch (FreshdeskApiRateLimitExceededException) {
            // The worker puts the operation back to ready and retries it.
        }

        $this->runClaimedOperation($operation->fresh(), 'createFollowupTicket');

        $notes = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/tickets/99001/notes'));
        $this->assertCount(1, $notes);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/tickets/'.$ticket->ticket_id)
            && $request['status'] === 5);
        $this->assertSame($ticket->ticket_id, (int) $newTicket->fresh()->source_ticket_id);
    }

    // -----------------------------------------------------------------

    /** Run a job step while the job holds the operation's lease, as the worker does. */
    private function runClaimedOperation(FreshdeskOutboundOperation $operation, string $method): string
    {
        $lease = (string) Str::uuid();
        $operation->update(['state' => 'processing', 'lease_token' => $lease]);
        $operation = $operation->fresh();
        $job = new ExecuteFreshdeskOutboundOperationJob(
            $operation->operation_id,
            $lease,
            (int) $operation->generation,
            (int) $operation->sync_epoch,
            (int) $operation->operation_version
        );

        return (new ReflectionMethod($job, $method))->invoke($job, app(FreshdeskApiService::class), $operation);
    }

    private function reply(Ticket $ticket, string $at): string
    {
        return app(ReopenLifecycleService::class)->handleRequesterReply($ticket, $this->replyEvent($ticket, $at));
    }

    private function runOperation(string $type, string $method): string
    {
        $operation = FreshdeskOutboundOperation::query()->where('operation_type', $type)->sole();
        $job = new ExecuteFreshdeskOutboundOperationJob($operation->operation_id, 'lease', 0, 0, 1);

        return (new ReflectionMethod($job, $method))->invoke($job, app(FreshdeskApiService::class), $operation);
    }

    private function closedTicket(): Ticket
    {
        $ticket = $this->baseTicket('Closed');
        $this->statusEvent($ticket, 'Open', 'Resolved', '2026-08-01T10:00:00Z');
        $this->statusEvent($ticket, 'Resolved', 'Closed', '2026-08-02T10:00:00Z');

        return $ticket;
    }

    private function resolvedTicket(): Ticket
    {
        $ticket = $this->baseTicket('Resolved');
        $this->statusEvent($ticket, 'Open', 'Resolved', '2026-08-01T10:00:00Z');

        return $ticket;
    }

    private function baseTicket(string $status): Ticket
    {
        $policy = SlaPolicy::create([
            'ticket_type' => 'VIP SLA',
            'priority' => 'Medium',
            'version' => 1,
            'total_seconds' => 168 * 3600,
            'l1_seconds' => 4 * 3600,
            'l2_seconds' => 49 * 3600,
            'l3_seconds' => 66 * 3600,
            'l4_seconds' => 49 * 3600,
            'rt_seconds' => 4 * 3600,
        ]);

        $ticket = Ticket::create([
            'ticket_id' => random_int(20000, 90000),
            'subject' => 'Login error',
            'status' => $status,
            'priority' => 'Medium',
            'ticket_type' => 'VIP SLA',
            'requester_id' => self::REQUESTER_ID,
            'fd_created_at' => '2026-07-31T08:00:00Z',
            'resolved_at' => '2026-08-01T10:00:00Z',
            'closed_at' => $status === 'Closed' ? '2026-08-02T10:00:00Z' : null,
        ]);
        $ticket->getOrCreateTtrMetric()->update([
            'total_seconds' => 168 * 3600,
            'used_seconds' => 20 * 3600,
            'processing_mode' => 'priority-driven',
            'latest_due_date_ttr' => '2026-08-07T08:00:00Z',
        ]);
        $ticket->getOrCreateFirstResponseMetric()->update([
            'total_seconds' => 4 * 3600,
            'used_seconds' => 3600,
            'status' => 'ended_replied',
            'first_response_at' => '2026-07-31T09:00:00Z',
        ]);

        $created = $this->event($ticket, TicketEvent::EVENT_TICKET_CREATED, [], '2026-07-31T08:00:00Z');
        $stage = TicketSlaStage::create([
            'ticket_id' => $ticket->ticket_id,
            'sla_policy_id' => $policy->id,
            'sequence_number' => 1,
            'priority_stage_number' => 1,
            'trigger_type' => 'initial',
            'priority' => 'Medium',
            'processing_mode' => 'priority-driven',
            'opened_at' => '2026-07-31T08:00:00Z',
            'opened_by_event_id' => $created->id,
        ]);
        TicketSlaStageMetric::create([
            'ticket_sla_stage_id' => $stage->id,
            'metric_type' => 'ttr',
            'sla_goal_seconds' => 168 * 3600,
            'used_before_seconds' => 0,
            'effective_sla_seconds' => 168 * 3600,
            'standard_due_at' => '2026-08-07T08:00:00Z',
            'adjusted_due_at' => '2026-08-07T08:00:00Z',
        ]);

        return $ticket;
    }

    private function statusEvent(Ticket $ticket, string $old, string $new, string $at): TicketEvent
    {
        return $this->event($ticket, TicketEvent::EVENT_STATUS_CHANGED, [[
            'field' => 'status',
            'old_value' => $old,
            'new_value' => $new,
        ]], $at);
    }

    private function replyEvent(Ticket $ticket, string $at): TicketEvent
    {
        return TicketEvent::create([
            'ticket_id' => $ticket->ticket_id,
            'idempotency_key' => hash('sha256', $ticket->ticket_id.'reply'.$at),
            'event_type' => TicketEvent::EVENT_REQUESTER_REPLIED,
            'event_data' => ['conversation_data' => ['actor_id' => self::REQUESTER_ID, 'actor_type' => 'requester', 'updated_at' => $at]],
            'field_changes' => [],
            'status' => TicketEvent::STATUS_PROCESSING,
            'event_timestamp' => $at,
            'received_at' => $at,
        ]);
    }

    private function event(Ticket $ticket, string $type, array $changes, string $at): TicketEvent
    {
        return TicketEvent::create([
            'ticket_id' => $ticket->ticket_id,
            'idempotency_key' => hash('sha256', $ticket->ticket_id.$type.$at.json_encode($changes)),
            'event_type' => $type,
            'event_data' => ['ticket_data' => ['updated_at' => $at]],
            'field_changes' => $changes,
            'status' => TicketEvent::STATUS_PROCESSED,
            'event_timestamp' => $at,
            'received_at' => $at,
        ]);
    }
}
