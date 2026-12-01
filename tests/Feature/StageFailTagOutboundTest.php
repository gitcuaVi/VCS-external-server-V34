<?php

namespace Tests\Feature;

use App\Exceptions\FreshdeskApiRateLimitExceededException;
use App\Exceptions\FreshdeskPermanentApiException;
use App\Jobs\ExecuteFreshdeskOutboundOperationJob;
use App\Models\FreshdeskOutboundOperation;
use App\Models\Ticket;
use App\Services\FreshdeskApiService;
use App\Services\Queue\FreshdeskOutboundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * has_stage_fail_SLA is sent through the outbound queue, so a Freshdesk
 * error (rate limit, timeout) can no longer fail the SLA event (ticket 90446).
 */
class StageFailTagOutboundTest extends TestCase
{
    use RefreshDatabase;

    public function test_enqueue_add_tag_is_idempotent_per_source(): void
    {
        $ticket = $this->ticket();
        $outbound = app(FreshdeskOutboundService::class);

        $outbound->enqueueAddTag($ticket->ticket_id, 'has_stage_fail_SLA', 'stage:1');
        $outbound->enqueueAddTag($ticket->ticket_id, 'has_stage_fail_SLA', 'stage:1');
        $outbound->enqueueAddTag($ticket->ticket_id, 'has_stage_fail_SLA', 'stage:2');

        $this->assertSame(2, FreshdeskOutboundOperation::query()
            ->where('operation_type', FreshdeskOutboundService::ADD_TAG)
            ->count());
    }

    public function test_add_tag_keeps_existing_tags(): void
    {
        $operation = $this->queuedTag();
        $freshdesk = $this->mock(FreshdeskApiService::class);
        $freshdesk->shouldReceive('getTicket')->once()->andReturn(['tags' => ['VIP', 'Reopened (1)']]);
        $freshdesk->shouldReceive('updateTicket')
            ->once()
            ->with($operation->ticket_id, ['tags' => ['VIP', 'Reopened (1)', 'has_stage_fail_SLA']])
            ->andReturnTrue();

        $this->assertSame('tag:has_stage_fail_SLA', $this->runAddTag($operation));
    }

    public function test_add_tag_skips_update_when_tag_already_present(): void
    {
        $operation = $this->queuedTag();
        $freshdesk = $this->mock(FreshdeskApiService::class);
        $freshdesk->shouldReceive('getTicket')->once()->andReturn(['tags' => ['HAS_STAGE_FAIL_SLA']]);
        $freshdesk->shouldNotReceive('updateTicket');

        $this->assertSame('tag:has_stage_fail_SLA:present', $this->runAddTag($operation));
    }

    public function test_add_tag_rate_limit_propagates_so_the_job_defers_it(): void
    {
        $operation = $this->queuedTag();
        $freshdesk = $this->mock(FreshdeskApiService::class);
        $freshdesk->shouldReceive('getTicket')
            ->once()
            ->andThrow(new FreshdeskApiRateLimitExceededException(2, 50, 60, 'get_ticket'));

        $this->expectException(FreshdeskApiRateLimitExceededException::class);
        $this->runAddTag($operation);
    }

    public function test_add_tag_without_tag_fails_permanently(): void
    {
        $operation = $this->queuedTag();
        $operation->update(['payload' => []]);
        $this->mock(FreshdeskApiService::class)->shouldNotReceive('getTicket');

        $this->expectException(FreshdeskPermanentApiException::class);
        $this->runAddTag($operation->fresh());
    }

    private function runAddTag(FreshdeskOutboundOperation $operation): string
    {
        $job = new ExecuteFreshdeskOutboundOperationJob($operation->operation_id, 'lease', 0, 0, 1);

        return (new ReflectionMethod($job, 'addTag'))
            ->invoke($job, app(FreshdeskApiService::class), $operation);
    }

    private function queuedTag(): FreshdeskOutboundOperation
    {
        return app(FreshdeskOutboundService::class)->enqueueAddTag(
            $this->ticket()->ticket_id,
            'has_stage_fail_SLA',
            'stage:1'
        );
    }

    private function ticket(): Ticket
    {
        return Ticket::firstOrCreate(['ticket_id' => 90446], [
            'subject' => 'Stage fail tag',
            'status' => 'Open',
            'priority' => 'Medium',
            'ticket_type' => 'VIP SLA',
            'fd_created_at' => now(),
        ]);
    }
}
