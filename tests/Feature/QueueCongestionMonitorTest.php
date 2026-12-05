<?php

namespace Tests\Feature;

use App\Services\RocketChatService;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class QueueCongestionMonitorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.rocketchat.queue_monitor_enabled' => true,
            'services.rocketchat.queue_congestion_threshold' => 100,
            'services.rocketchat.queue_monitor_queues' => ['ticket-logic', 'freshdesk-outbound', 'freshdesk-ingest'],
        ]);
    }

    public function test_alerts_when_pending_jobs_exceed_the_threshold(): void
    {
        $this->fakeQueueSizes(['ticket-logic' => 60, 'freshdesk-outbound' => 30, 'freshdesk-ingest' => 11]);

        $rocketChat = $this->mock(RocketChatService::class);
        $rocketChat->shouldReceive('sendQueueCongestionAlert')->once()->with(101, 100)->andReturn(true);

        $this->artisan('system-health:queue')->assertSuccessful();
    }

    public function test_does_not_alert_when_pending_jobs_equal_the_threshold(): void
    {
        $this->fakeQueueSizes(['ticket-logic' => 50, 'freshdesk-outbound' => 50, 'freshdesk-ingest' => 0]);

        $rocketChat = $this->mock(RocketChatService::class);
        $rocketChat->shouldReceive('sendQueueCongestionAlert')->never();

        $this->artisan('system-health:queue')->assertSuccessful();
    }

    public function test_does_nothing_when_the_monitor_is_disabled(): void
    {
        config(['services.rocketchat.queue_monitor_enabled' => false]);
        Queue::shouldReceive('connection')->never();

        $rocketChat = $this->mock(RocketChatService::class);
        $rocketChat->shouldReceive('sendQueueCongestionAlert')->never();

        $this->artisan('system-health:queue')->assertSuccessful();
    }

    public function test_queue_read_failure_is_logged_and_does_not_raise_an_alert(): void
    {
        $connection = Mockery::mock();
        $connection->shouldReceive('size')->andThrow(new \RuntimeException('Redis unavailable'));
        Queue::shouldReceive('connection')->with('redis')->andReturn($connection);

        $rocketChat = $this->mock(RocketChatService::class);
        $rocketChat->shouldReceive('sendQueueCongestionAlert')->never();

        $this->artisan('system-health:queue')->assertSuccessful();
    }

    /**
     * @param  array<string, int>  $sizes
     */
    private function fakeQueueSizes(array $sizes): void
    {
        $connection = Mockery::mock();
        foreach ($sizes as $queue => $size) {
            $connection->shouldReceive('size')->with($queue)->andReturn($size);
        }
        Queue::shouldReceive('connection')->with('redis')->andReturn($connection);
    }
}
