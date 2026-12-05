<?php

namespace App\Console\Commands;

use App\Services\RocketChatService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Throwable;

class MonitorQueueCongestionCommand extends Command
{
    protected $signature = 'system-health:queue';

    protected $description = 'Cảnh báo Rocket.Chat khi tổng số job đang chờ trên các queue Redis vượt ngưỡng';

    public function handle(RocketChatService $rocketChat): int
    {
        if (! config('services.rocketchat.queue_monitor_enabled', true)) {
            return self::SUCCESS;
        }

        $threshold = max(1, (int) config('services.rocketchat.queue_congestion_threshold', 100));
        $queues = (array) config('services.rocketchat.queue_monitor_queues', []);

        try {
            $connection = Queue::connection('redis');
            $pending = 0;
            foreach ($queues as $queue) {
                $pending += (int) $connection->size((string) $queue);
            }
        } catch (Throwable $exception) {
            // Redis outages are reported by system-health:check; do not duplicate them here.
            Log::warning('Queue congestion check could not read queue sizes', [
                'error' => $exception->getMessage(),
            ]);

            return self::SUCCESS;
        }

        if ($pending > $threshold) {
            $rocketChat->sendQueueCongestionAlert($pending, $threshold);
        }

        return self::SUCCESS;
    }
}
