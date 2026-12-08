<?php

namespace App\Services\Queue;

use App\Models\FreshdeskOutboundOperation;
use InvalidArgumentException;

/**
 * Operator actions on a hand-picked set of outbound operations, and the
 * "handled" mark that takes a failed operation off the to-do list.
 * Every action re-checks each row, so a stale selection never acts on a row
 * whose state changed in the meantime.
 */
class OutboundBulkService
{
    /** Most rows one request may touch. */
    public const MAX_SELECTION = 100;

    private const NOTE_LIMIT = 255;

    public function __construct(
        private readonly OutboundRetryService $retry,
        private readonly OutboundMonitorService $monitor,
    ) {}

    /**
     * Mark failed operations as handled. Returns how many changed.
     *
     * @param  list<string>  $ids
     */
    public function acknowledge(array $ids, ?string $note, string $actor): int
    {
        return FreshdeskOutboundOperation::query()
            ->whereIn('operation_id', $this->clean($ids))
            ->openFailed()
            ->update([
                'acknowledged_at' => now(),
                'acknowledged_by' => mb_substr($actor, 0, 100),
                'acknowledged_note' => $this->note($note),
            ]);
    }

    /**
     * Put handled operations back on the failed list.
     *
     * @param  list<string>  $ids
     */
    public function unacknowledge(array $ids): int
    {
        return FreshdeskOutboundOperation::query()
            ->whereIn('operation_id', $this->clean($ids))
            ->where('state', 'failed')
            ->whereNotNull('acknowledged_at')
            ->update(['acknowledged_at' => null, 'acknowledged_by' => null, 'acknowledged_note' => null]);
    }

    /**
     * Re-run the selected failed operations (see OutboundMonitorService::rerun()).
     *
     * @param  list<string>  $ids
     * @return array{queued: int, skipped: int, capped: bool}
     */
    public function retry(array $ids): array
    {
        $operations = FreshdeskOutboundOperation::query()
            ->whereIn('operation_id', $this->clean($ids))
            ->openFailed()
            ->orderByDesc('updated_at')
            ->get();

        return $this->monitor->rerun($operations);
    }

    /**
     * Stop the selected operations that are still waiting to be sent.
     *
     * @param  list<string>  $ids
     * @return array{stopped: int, skipped: int}
     */
    public function stop(array $ids, string $actor): array
    {
        $stopped = 0;
        $skipped = 0;

        foreach ($this->clean($ids) as $id) {
            try {
                $this->retry->stopOperation($id, $actor);
                $stopped++;
            } catch (InvalidArgumentException) {
                $skipped++;
            }
        }

        return ['stopped' => $stopped, 'skipped' => $skipped];
    }

    /**
     * Mark as handled every failed Due Date / Group command that has a newer
     * command of the same type: re-running it is refused, so it only adds noise.
     */
    public function acknowledgeSuperseded(string $actor): int
    {
        $failed = FreshdeskOutboundOperation::query()
            ->openFailed()
            ->whereIn('operation_type', OutboundRetryService::RETRYABLE_COMMANDS)
            ->orderByDesc('updated_at')
            ->limit(OutboundMonitorService::GROUP_SCAN_LIMIT)
            ->get(['operation_id', 'ticket_id', 'operation_type', 'created_at', 'state']);

        $latest = $this->retry->retryableCommandIds($failed);
        $stale = $failed
            ->reject(fn (FreshdeskOutboundOperation $operation): bool => isset($latest[$operation->operation_id]))
            ->pluck('operation_id')
            ->all();

        $changed = 0;
        foreach (array_chunk($stale, self::MAX_SELECTION) as $chunk) {
            $changed += $this->acknowledge($chunk, 'Tự động: đã có lệnh cùng loại mới hơn', $actor);
        }

        return $changed;
    }

    /** @param list<string> $ids */
    private function clean(array $ids): array
    {
        return array_slice(array_values(array_unique(array_filter($ids, 'is_string'))), 0, self::MAX_SELECTION);
    }

    private function note(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, self::NOTE_LIMIT);
    }
}
