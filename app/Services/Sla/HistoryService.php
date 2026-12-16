<?php

namespace App\Services\Sla;

use App\Models\FreshdeskGroup;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\TicketDueDateChange;
use App\Models\TicketHistory;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class HistoryService
{
    private const RUN_TIME_TYPE = 'Active Status';

    private ?TimerService $timerService;

    public function __construct(?TimerService $timerService = null)
    {
        $this->timerService = $timerService;
    }

    public function buildTables(int $ticketId): array
    {
        $ticket = Ticket::where('ticket_id', $ticketId)->first();
        if (!$ticket) {
            return [
                'priority' => ['ttr' => [], 'rt' => []],
                'group' => [],
                'due_date' => []
            ];
        }

        $priorityStages = $ticket->slaStages()
            ->whereNotNull('priority_stage_number')
            ->with('metrics')
            ->orderBy('sequence_number')
            ->get();

        return [
            'priority' => [
                'ttr' => $this->formatPriorityStages($ticket, $priorityStages, 'ttr'),
                'rt'  => $this->formatPriorityStages($ticket, $priorityStages, 'rt')
            ],
            'group' => $this->buildGroupTable($ticket),
            'due_date' => $this->buildDueDateTable($ticket)
        ];
    }

    /**
     * Reconstruct Priority History table (only stages where priority changes).
     */
    protected function formatPriorityStages(Ticket $ticket, $stages, string $type): array
    {
        // Release 1 (flag off) still stores the extra time it calculates, but it
        // is never applied to the Due Date, so the column must not show it.
        $showExtraTime = PriorityChangedHandler::serverOwnsPriorityDeadline();

        return $stages->map(function ($stage) use ($ticket, $type, $showExtraTime): array {
            $metric = $stage->metrics->firstWhere('metric_type', $type);

            return [
                'stage' => $stage->priority_stage_number,
                // A ticket without a Freshdesk Type is timed with the default policy type.
                'type_priority' => SlaPolicy::effectiveTicketType($ticket->ticket_type) . ' - ' . $stage->priority,
                'sla_priority' => $metric ? ($metric->sla_goal_seconds / 3600) . 'h' : '---',
                'used_total' => $metric ? $this->formatDuration((int) ($metric->used_at_checkpoint_seconds ?? $metric->used_before_seconds)) : '---',
                'extra_time' => $showExtraTime && $metric && $metric->extra_time_granted_seconds > 0
                    ? $this->formatDuration($metric->extra_time_granted_seconds)
                    : '---',
                'timestamp' => $stage->opened_at
                    ? Carbon::parse($stage->opened_at)->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y')
                    : '---',
                'status' => $stage->checkpoint_at
                    ? ucfirst($metric?->metric_result ?? 'pending')
                    : '---',
            ];
        })->all();
    }

    /**
     * Group History table from the `c`, `g`, `s` timeline keys.
     *
     * One row per period. A row starts at a change and lasts until the next
     * one; Event and From -> To describe the change that started the row, and
     * Active Group / Status are the values during the row. Changes logged at
     * the same second (a reopen sets status and group in one Freshdesk
     * update) form one change, so a group change is never dropped.
     */
    protected function buildGroupTable(Ticket $ticket): array
    {
        $histories = TicketHistory::where('ticket_id', $ticket->ticket_id)
            ->whereIn('event_key', ['c', 'g', 's'])
            ->orderBy('occurred_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $table = [];
        $period = null;
        $group = null;
        $status = 'Open';

        foreach ($histories->groupBy(fn (TicketHistory $history) => $history->occurred_at->timestamp) as $changes) {
            $startedAt = $changes->first()->occurred_at;
            $previousGroup = $group;

            foreach ($changes as $change) {
                if ($change->event_key === 'g') {
                    $group = $change->event_value;
                } elseif ($change->event_key === 's') {
                    $status = $change->event_value;
                }
            }

            if ($period) {
                $table[] = $this->groupRow($period, $startedAt);
            }
            $period = [
                'started_at' => $startedAt,
                'from_group' => $previousGroup,
                'group' => $group,
                'status' => $status,
            ];
        }

        if ($period) {
            $table[] = $this->groupRow($period, now());
        }

        return $table;
    }

    /**
     * @param  array{started_at: Carbon, from_group: ?string, group: ?string, status: string}  $period
     */
    private function groupRow(array $period, Carbon $endedAt): array
    {
        $fromName = $period['from_group'] ? $this->resolveGroupName($period['from_group']) : 'Unassigned';
        $toName = $period['group'] ? $this->resolveGroupName($period['group']) : 'Unassigned';

        $event = 'Status Change';
        if (! $period['from_group'] && $period['group']) {
            $event = 'New assign';
        } elseif (strcasecmp($fromName, $toName) !== 0) {
            $event = 'Update Group';
        }

        $fullStatus = $this->getFullStatus($period['status']);
        $timeType = $this->statusTimeType($fullStatus);

        // Pause and End rows never count as Group time: no end time, zero duration.
        // A Run row ends at the next change; the open one ends at "now" (the moment the history is viewed).
        $isRunRow = $timeType === self::RUN_TIME_TYPE;
        $duration = $isRunRow ? max(0, $endedAt->timestamp - $period['started_at']->timestamp) : 0;

        return [
            'from_time' => $period['started_at']->copy()->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y'),
            'to_time' => $isRunRow ? $endedAt->copy()->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y') : '---',
            'duration' => $this->formatDuration($duration),
            'event' => $event,
            'active_group' => $toName,
            'from_to' => "{$fromName} -> {$toName}",
            'status' => $fullStatus,
            'time_type' => $timeType,
        ];
    }

    /** BRD status classes: Run (Open, Processing), Pause (Waiting, Pending), End (Resolved, Closed). */
    private function statusTimeType(string $fullStatus): string
    {
        if ($this->timerService) {
            return match (true) {
                $this->timerService->isRunStatus($fullStatus) => 'Active Status',
                $this->timerService->isPauseStatus($fullStatus) => 'Pause Status',
                $this->timerService->isEndStatus($fullStatus) => 'End Status',
                default => '---',
            };
        }

        return match (true) {
            in_array($fullStatus, config('freshdesk.run_statuses', []), true) => 'Active Status',
            in_array($fullStatus, config('freshdesk.pause_statuses', []), true) => 'Pause Status',
            in_array($fullStatus, config('freshdesk.end_statuses', []), true) => 'End Status',
            default => '---',
        };
    }

    protected function buildDueDateTable(Ticket $ticket): array
    {
        $histories = TicketDueDateChange::where('ticket_id', $ticket->ticket_id)
            ->with(['stage.metrics' => fn ($query) => $query->where('metric_type', 'ttr')])
            ->orderBy('change_number', 'asc')
            ->get();

        if ($histories->isEmpty()) {
            return [];
        }

        return $histories->map(function ($history) {
            $ttrMetric = $history->stage?->metrics->first();

            $reason = $history->reason_detail ?: $history->reason_code;
            if ($reason === 'unspecified' || empty($reason)) {
                $reason = '---';
            }

            $isStageClosed = (bool) $history->stage?->checkpoint_at;
            $status = $isStageClosed ? ucfirst($ttrMetric?->metric_result ?? 'pending') : '---';

            return [
                'change_no' => $history->change_number,
                'new_due_date' => $history->new_due_at
                    ? Carbon::parse($history->new_due_at)->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y')
                    : '-',
                'phase' => $history->processing_phase ?? '-',
                'reason' => $reason,
                'timestamp' => $history->submitted_at
                    ? Carbon::parse($history->submitted_at)->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y')
                    : '-',
                'agent' => $history->agent_name ?? '-',
                'status' => $status,
            ];
        })->all();
    }

    protected function formatDuration(int $seconds): string
    {
        if ($seconds <= 0) return '0s';
        
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $secs = $seconds % 60;
        
        $parts = [];
        if ($hours > 0) $parts[] = "{$hours}h";
        if ($minutes > 0) $parts[] = "{$minutes}m";
        if ($secs > 0 || empty($parts)) $parts[] = "{$secs}s";
        
        return implode(' ', $parts);
    }

    private function resolveGroupName(string $groupId): string
    {
        if ($this->timerService) {
            return $this->timerService->resolveGroupName($groupId);
        }

        $fdGroup = FreshdeskGroup::where('group_id', $groupId)->first();
        return $fdGroup ? $fdGroup->name : (config("freshdesk.group_mapping.{$groupId}") ?? $groupId);
    }

    private function getFullStatus(string $status): string
    {
        if ($this->timerService) {
            return $this->timerService->getFullStatus($status);
        }

        return match (strtolower($status)) {
            'o', 'open' => 'Open',
            'p', 'pending' => 'Pending',
            'w', 'wfc', 'waiting for customer' => 'Waiting For Customer',
            'pr', 'processing' => 'Processing',
            'r', 'resolved' => 'Resolved',
            'c', 'closed' => 'Closed',
            default => $status,
        };
    }
}
