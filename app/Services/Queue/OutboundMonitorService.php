<?php

namespace App\Services\Queue;

use App\Models\FreshdeskOutboundOperation;
use App\Models\TicketSyncSuspension;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Read-side view of the outbound queue for the admin "Vận hành" page, plus the
 * bulk re-run of one error group. Re-runs go through OutboundRetryService, so
 * every safety rule of the single-row buttons applies to each ticket.
 */
class OutboundMonitorService
{
    /** Most failed rows grouped at once; the page says when this cap is hit. */
    public const GROUP_SCAN_LIMIT = 5000;

    /** Most tickets re-run by one click, to stay far below the 50 requests/minute budget. */
    public const BULK_RETRY_LIMIT = 200;

    private const SAMPLE_TICKETS = 5;

    public function __construct(private readonly OutboundRetryService $retry) {}

    /**
     * @return array{waiting: int, retrying: int, running: int, failed: int, suspended: int, completed_24h: int}
     */
    public function stateCounts(): array
    {
        $counts = FreshdeskOutboundOperation::query()
            ->whereIn('state', ['ready', 'dispatched', 'processing', 'failed'])
            ->selectRaw(
                "SUM(CASE WHEN state = 'ready' AND last_error IS NULL THEN 1 ELSE 0 END) AS waiting,
                 SUM(CASE WHEN state = 'ready' AND last_error IS NOT NULL THEN 1 ELSE 0 END) AS retrying,
                 SUM(CASE WHEN state IN ('dispatched', 'processing') THEN 1 ELSE 0 END) AS running,
                 SUM(CASE WHEN state = 'failed' AND acknowledged_at IS NULL THEN 1 ELSE 0 END) AS failed"
            )
            ->first();

        return [
            'waiting' => (int) ($counts->waiting ?? 0),
            'retrying' => (int) ($counts->retrying ?? 0),
            'running' => (int) ($counts->running ?? 0),
            'failed' => (int) ($counts->failed ?? 0),
            'suspended' => TicketSyncSuspension::query()->count(),
            'completed_24h' => FreshdeskOutboundOperation::query()
                ->where('state', 'completed')
                ->where('completed_at', '>=', now()->subDay())
                ->count(),
        ];
    }

    /**
     * Failed operations grouped by operation type and error text, with ticket
     * ids and numbers collapsed so "ticket 20170" and "ticket 20123" share a group.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function errorGroups(?int $ticketId = null): Collection
    {
        $groups = [];

        FreshdeskOutboundOperation::query()
            ->openFailed()
            ->orderByDesc('updated_at')
            ->limit(self::GROUP_SCAN_LIMIT)
            ->get(['operation_id', 'ticket_id', 'operation_type', 'last_error', 'updated_at'])
            ->each(function (FreshdeskOutboundOperation $operation) use (&$groups): void {
                $signature = self::signature($operation->last_error);
                $id = self::groupId($operation->operation_type, $signature);

                $groups[$id] ??= [
                    'id' => $id,
                    'operation_type' => $operation->operation_type,
                    'signature' => $signature,
                    'example' => (string) $operation->last_error,
                    'kind' => self::kind($operation->last_error),
                    'operations' => 0,
                    'tickets' => [],
                    'latest_at' => $operation->updated_at,
                ];

                $groups[$id]['operations']++;
                $groups[$id]['tickets'][(int) $operation->ticket_id] = true;
            });

        return collect($groups)
            ->when(
                $ticketId !== null,
                fn (Collection $items) => $items->filter(fn (array $group): bool => isset($group['tickets'][$ticketId]))
            )
            ->map(function (array $group) use ($ticketId): array {
                $ticketIds = array_keys($group['tickets']);
                if ($ticketId !== null) {
                    $ticketIds = array_values(array_unique(array_merge([$ticketId], $ticketIds)));
                }
                $group['ticket_count'] = count($ticketIds);
                $group['ticket_ids'] = $ticketIds;
                $group['sample_tickets'] = array_slice($ticketIds, 0, self::SAMPLE_TICKETS);
                unset($group['tickets']);

                return $group;
            })
            ->sortByDesc('ticket_count')
            ->values();
    }

    /**
     * Re-run every failed operation of one error group.
     *
     * @return array{queued: int, skipped: int, capped: bool}
     *
     * @throws InvalidArgumentException when the group no longer exists
     */
    public function retryGroup(string $groupId): array
    {
        $operations = FreshdeskOutboundOperation::query()
            ->openFailed()
            ->orderByDesc('updated_at')
            ->limit(self::GROUP_SCAN_LIMIT)
            ->get()
            ->filter(fn (FreshdeskOutboundOperation $operation): bool => self::groupId(
                $operation->operation_type,
                self::signature($operation->last_error)
            ) === $groupId);

        if ($operations->isEmpty()) {
            throw new InvalidArgumentException('Nhóm lỗi này không còn lệnh thất bại nào.');
        }

        return $this->rerun($operations);
    }

    /**
     * Re-run the given failed operations, at most BULK_RETRY_LIMIT tickets per call.
     * Suspended tickets, vanished tickets and commands with a newer twin are skipped.
     *
     * @param  iterable<FreshdeskOutboundOperation>  $operations
     * @return array{queued: int, skipped: int, capped: bool}
     */
    public function rerun(iterable $operations): array
    {
        $queued = 0;
        $skipped = 0;
        $seenTickets = [];
        $capped = false;

        foreach ($operations as $operation) {
            $ticketId = (int) $operation->ticket_id;
            $type = $operation->operation_type;

            // One sync_sla per ticket is enough: it pushes the latest state.
            if ($type === FreshdeskOutboundService::SYNC_SLA && isset($seenTickets[$ticketId])) {
                $skipped++;

                continue;
            }
            if ($queued >= self::BULK_RETRY_LIMIT) {
                $capped = true;

                break;
            }

            try {
                if ($type === FreshdeskOutboundService::SYNC_SLA) {
                    $this->retry->resyncTicket($ticketId);
                    $seenTickets[$ticketId] = true;
                } elseif (in_array($type, OutboundRetryService::RETRYABLE_COMMANDS, true)) {
                    $this->retry->retryCommand($operation->operation_id);
                } else {
                    $skipped++;

                    continue;
                }
                $queued++;
            } catch (InvalidArgumentException) {
                // Ticket gone or suspended, or a newer command of the same type exists.
                $skipped++;
            }
        }

        return ['queued' => $queued, 'skipped' => $skipped, 'capped' => $capped];
    }
    /**
     * Re-run every failed operation, group by group, until the per-click limit.
     * Suspended tickets and tickets with a newer command are skipped, as in retryGroup().
     *
     * @return array{queued: int, skipped: int, capped: bool}
     */
    public function retryAllFailed(): array
    {
        $total = ['queued' => 0, 'skipped' => 0, 'capped' => false];

        foreach ($this->errorGroups() as $group) {
            if ($total['queued'] >= self::BULK_RETRY_LIMIT) {
                $total['capped'] = true;

                break;
            }

            try {
                $result = $this->retryGroup($group['id']);
            } catch (InvalidArgumentException) {
                continue;
            }

            $total['queued'] += $result['queued'];
            $total['skipped'] += $result['skipped'];
            $total['capped'] = $total['capped'] || $result['capped'];
        }

        return $total;
    }

    public static function groupId(string $operationType, string $signature): string
    {
        return substr(sha1($operationType.'|'.$signature), 0, 16);
    }

    /** Error text with ids and long numbers replaced, so equal causes compare equal. */
    public static function signature(?string $error): string
    {
        $text = preg_replace('/\d{4,}/', '#', (string) $error);
        $text = preg_replace('/\s+/', ' ', (string) $text);

        return mb_substr(trim((string) $text), 0, 200);
    }

    /**
     * 'transient' when the status is one the job retries on its own, 'permanent'
     * for any other HTTP status, 'unknown' when the message has no status.
     */
    public static function kind(?string $error): string
    {
        if (! preg_match('/status=(\d{3})/', (string) $error, $matches)) {
            return 'unknown';
        }

        $status = (int) $matches[1];

        return in_array($status, FreshdeskOutboundOperation::TRANSIENT_STATUSES, true) ? 'transient' : 'permanent';
    }
}
