<?php

namespace App\Services\Sla;

use App\Models\FreshdeskOutboundOperation;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\TicketDueDateChange;
use App\Models\TicketEvent;
use App\Models\TicketFirstResponseMetric;
use App\Models\TicketSlaStage;
use App\Models\TicketSlaStageMetric;
use App\Models\TicketTtrMetric;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * DueDateChangedHandler — Xử lý sự kiện thay đổi Due Date.
 *
 * Đặc tả 2.2.3 (Change due date):
 * - Ticket khởi tạo ở priority-driven.
 * - Chỉ request Change Due Date từ App Timer mới chuyển sang due-driven.
 * - due-driven là trạng thái cuối và không thể quay lại priority-driven.
 *
 * Sau change due date:
 * - Đánh dấu processing_mode = due-driven
 * - Lưu original_due_date và change_due_date_app
 * - Phân bổ thời gian tăng thêm vào L4
 * - Pause → Run: KHÔNG cộng waiting time vào due date
 */
class DueDateChangedHandler
{
    protected TimerService $timerService;

    protected SlaInitializationService $initService;

    protected TimelineService $timelineService;

    protected SlaStageService $stageService;

    public function __construct(
        TimerService $timerService,
        SlaInitializationService $initService,
        TimelineService $timelineService,
        ?SlaStageService $stageService = null
    ) {
        $this->timerService = $timerService;
        $this->initService = $initService;
        $this->timelineService = $timelineService;
        $this->stageService = $stageService ?? new SlaStageService;
    }

    /**
     * Xử lý sự kiện due_date_changed.
     */
    public function handle(int $ticketId, array $ticketData, array $changes, TicketEvent $event): void
    {
        // 0. Idempotency check: tránh xử lý lặp lại cùng một event
        if ($event->id && TicketSlaStage::query()
            ->where('ticket_id', $ticketId)
            ->where('trigger_type', 'due_date_change')
            ->where('opened_by_event_id', $event->id)
            ->exists()) {
            Log::info('DueDateChangedHandler: bỏ qua vì event due_date_change đã được xử lý', [
                'ticket_id' => $ticketId,
                'event_id' => $event->id,
            ]);

            return;
        }

        $ticket = Ticket::where('ticket_id', $ticketId)->firstOrFail();

        $eventAt = $event->occurredAt();
        $ticketTypeChange = collect($changes)->firstWhere('field', 'ticket_type');
        $hasTicketTypeChange = $ticketTypeChange !== null
            && array_key_exists('new_value', $ticketTypeChange);
        $newTicketType = $ticketTypeChange['new_value'] ?? null;
        if ($hasTicketTypeChange && ($newTicketType === null || is_string($newTicketType))) {
            $newTicketType = trim((string) $newTicketType);
            $newTicketType = $newTicketType === '' ? null : $newTicketType;

            if ($ticket->ticket_type !== $newTicketType) {
                Log::info('DueDateChangedHandler: ticket_type thay đổi', [
                    'ticket_id' => $ticketId,
                    'old_type' => $ticket->ticket_type,
                    'new_type' => $newTicketType,
                ]);
                $ticket->ticket_type = $newTicketType;
            }
        }

        $this->initService->ensureSlaInitialized($ticket);
        $ttrMetric = $ticket->getOrCreateTtrMetric();
        $rtMetric = $ticket->getOrCreateFirstResponseMetric();

        $oldDue = $ttrMetric->latest_due_date_ttr ? Carbon::parse($ttrMetric->latest_due_date_ttr) : null;
        $newDueRaw = $ticketData['due_by']
            ?? (collect($changes)->firstWhere('field', 'due_by')['new_value'] ?? null);
        if (! $newDueRaw) {
            Log::warning('DueDateChangedHandler: thiếu giá trị due_by mới', ['ticket_id' => $ticketId]);

            return;
        }
        $newDue = Carbon::parse($newDueRaw);
        $dueChanged = ! $oldDue || ! $oldDue->equalTo($newDue);

        if (! $dueChanged) {
            if ($ticket->isDirty()) {
                $ticket->save();
            }

            Log::info('DueDateChangedHandler: bỏ qua vì due_by không đổi', [
                'ticket_id' => $ticketId,
                'due_by' => $newDue->toIso8601String(),
            ]);

            return;
        }

        if ($this->keepServerOwnedPriorityDeadline($ticket, $changes, $ttrMetric, $event, $newDue, $hasTicketTypeChange)) {
            return;
        }

        $newFrDueRaw = $ticketData['fr_due_by']
            ?? ($ticketData['frDueBy'] ?? null)
            ?? (collect($changes)->firstWhere('field', 'fr_due_by')['new_value'] ?? null)
            ?? (collect($changes)->firstWhere('field', 'frDueBy')['new_value'] ?? null);
        $newFrDue = $newFrDueRaw ? Carbon::parse($newFrDueRaw) : null;

        Log::info('DueDateChangedHandler: due_by thay đổi', [
            'ticket_id' => $ticketId,
            'old_due' => $oldDue?->toIso8601String(),
            'new_due' => $newDue->toIso8601String(),
        ]);

        if (! $ttrMetric->original_due_date_ttr) {
            $ttrMetric->original_due_date_ttr = $ttrMetric->latest_due_date_ttr;
        }

        $ttrMetric->latest_due_date_ttr = $newDue;
        if ($newFrDue
            && ! $rtMetric->hasFirstResponse()
            && ! in_array($rtMetric->status, ['ended_replied', 'ended_closed_no_reply'], true)) {
            $rtMetric->latest_due_date_rt = $newFrDue;
        }

        $customFields = $event->event_data['ticket_data']['custom_fields'] ?? [];
        $incomingProcessingMode = $this->customFieldByPrefix(
            $customFields,
            ['cf_processing_mode', 'cf_sla_mode']
        );

        $previousProcessingMode = $this->resolveProcessingModeBeforeEvent(
            $ticket,
            $changes,
            $ttrMetric->processing_mode
        );
        $appDueDateOperation = $incomingProcessingMode === 'due-driven'
            ? $this->findAppDueDateOperation($ticketId, $newDue, $eventAt)
            : null;
        $isAppDueDateChange = $appDueDateOperation !== null;
        $nextProcessingMode = $previousProcessingMode === 'due-driven' || $isAppDueDateChange
            ? 'due-driven'
            : 'priority-driven';

        if ($incomingProcessingMode === 'due-driven' && ! $isAppDueDateChange) {
            Log::info('DueDateChangedHandler: giữ priority-driven vì không có lệnh Change Due Date từ App', [
                'ticket_id' => $ticketId,
                'new_due' => $newDue->toIso8601String(),
            ]);
        }

        if ($previousProcessingMode === 'priority-driven' && $nextProcessingMode === 'due-driven') {
            // Snapshot the old formula before changing mode. This prevents
            // Waiting/Pending/End time before the boundary from being added
            // back when due-driven starts counting wall-clock time.
            $statusMetric = $ticket->getOrCreateStatusMetric();
            $usedAtModeSwitch = $this->timerService
                ->calculateTtrUsedSeconds($ticket, $statusMetric, $eventAt, 'priority-driven');
            $ttrMetric->used_seconds = $usedAtModeSwitch;
            $ttrMetric->used_seconds_at_mode_switch = $usedAtModeSwitch;
            $ttrMetric->mode_switched_at = $eventAt;
        }

        $ttrMetric->processing_mode = $nextProcessingMode;
        $ttrMetric->save();
        $rtMetric->save();

        // A Freshdesk SLA recalculation after Priority/SLA Type changes emits a
        // due_date_changed webhook too. It is only a deadline reconciliation:
        // it must not be counted as an Agent Change Due Date, checkpoint the
        // priority stage, create another stage, or switch processing mode.
        if ($previousProcessingMode === 'priority-driven' && ! $isAppDueDateChange) {
            $calculationPolicy = SlaPolicy::getPolicy(
                (string) $ticket->ticket_type,
                (string) $ticket->priority
            );

            $preserveLayerBudgets = $this->shouldPreserveLayerBudgetsForPriorityReconciliation($ticket);

            $this->recalculateSlaOnDueDateChange(
                $ticket,
                $oldDue,
                $newDue,
                $eventAt,
                $calculationPolicy,
                $ttrMetric,
                $rtMetric,
                $preserveLayerBudgets
            );

            if ($calculationPolicy) {
                app(PriorityChangedHandler::class)
                    ->reconcileOpenPriorityStagePolicy($ticket, $calculationPolicy);
            }

            $ticket->save();
            $this->appendDueDateTimeline($ticket, $event, $newDue, $rtMetric);

            Log::info('DueDateChangedHandler: reconciled system SLA deadline without opening a stage', [
                'ticket_id' => $ticketId,
                'priority' => $ticket->priority,
                'ticket_type' => $ticket->ticket_type,
                'sla_policy_id' => $calculationPolicy?->id,
                'new_due' => $newDue->toIso8601String(),
            ]);

            return;
        }

        $calculationPolicy = $this->resolvePolicyBeforeFirstDueDate($ticket, $event, $eventAt, $ticketData);
        $this->recalculateSlaOnDueDateChange($ticket, $oldDue, $newDue, $eventAt, $calculationPolicy, $ttrMetric, $rtMetric);

        $ticket->save();
        $this->recordDueDateStage(
            $ticket,
            $event,
            $oldDue,
            $newDue,
            $eventAt,
            $customFields,
            $ttrMetric->processing_mode,
            $calculationPolicy,
            $ttrMetric,
            $rtMetric,
            $appDueDateOperation
        );

        $this->appendDueDateTimeline($ticket, $event, $newDue, $rtMetric);

        Log::info('DueDateChangedHandler: hoàn thành', [
            'ticket_id' => $ticketId,
            'original_due' => $ttrMetric->original_due_date_ttr,
            'new_due' => $newDue->toIso8601String(),
        ]);
    }

    /**
     * Release 2 (BR-PRI-03): after a Priority change the server owns the Due
     * Date of a priority-driven ticket. Freshdesk still recalculates due_by from
     * its own SLA policy and sends it back; that value must not overwrite the
     * server one. The server value is pushed again instead.
     *
     * The echo of the server's own push carries the same due_by and is already
     * dropped above as "due_by không đổi". An Agent Change Due Date from the app
     * is never blocked.
     */
    private function keepServerOwnedPriorityDeadline(
        Ticket $ticket,
        array $changes,
        TicketTtrMetric $ttrMetric,
        TicketEvent $event,
        Carbon $newDue,
        bool $hasTicketTypeChange
    ): bool {
        if (! PriorityChangedHandler::serverOwnsPriorityDeadline()) {
            return false;
        }

        $previousMode = $this->resolveProcessingModeBeforeEvent(
            $ticket,
            $changes,
            $ttrMetric->processing_mode
        );
        if ($previousMode !== 'priority-driven') {
            return false;
        }

        $customFields = $event->event_data['ticket_data']['custom_fields'] ?? [];
        $incomingMode = $this->customFieldByPrefix($customFields, ['cf_processing_mode', 'cf_sla_mode']);
        if ($incomingMode === 'due-driven' && $this->findAppDueDateOperation($ticket->ticket_id, $newDue, $event->occurredAt())) {
            return false;
        }

        if (! PriorityChangedHandler::ticketHasServerOwnedDeadline($ticket)) {
            return false;
        }

        if ($ticket->isDirty()) {
            $ticket->save();
        }

        Log::log($hasTicketTypeChange ? 'warning' : 'info', 'DueDateChangedHandler: kept server-owned priority Due Date', [
            'ticket_id' => $ticket->ticket_id,
            'freshdesk_due' => $newDue->toIso8601String(),
            'server_due' => $ttrMetric->latest_due_date_ttr
                ? Carbon::parse($ttrMetric->latest_due_date_ttr)->toIso8601String()
                : null,
            'ticket_type_changed' => $hasTicketTypeChange,
        ]);

        return true;
    }

    private function appendDueDateTimeline(
        Ticket $ticket,
        TicketEvent $event,
        Carbon $newDue,
        TicketFirstResponseMetric $rtMetric
    ): void {
        $this->timelineService->appendTicketEventLog(
            $ticket,
            'd',
            $newDue->format('Y-m-d\TH:i:s\Z'),
            $event->event_timestamp,
            null,
            $event
        );

        if ($rtMetric->latest_due_date_rt) {
            $this->timelineService->appendTicketEventLog(
                $ticket,
                'fr',
                $rtMetric->latest_due_date_rt->format('Y-m-d\TH:i:s\Z'),
                $event->event_timestamp,
                null,
                $event
            );
        }
    }

    private function findAppDueDateOperation(
        int $ticketId,
        Carbon $newDue,
        ?Carbon $eventAt = null
    ): ?FreshdeskOutboundOperation {
        $referenceAt = ($eventAt ?? now())->copy()->utc();
        $retryWindowHours = max(1, (int) config('freshdesk.outbound_retry.window_hours', 4));
        $windowStart = $referenceAt->copy()->subHours($retryWindowHours + 1);
        $windowEnd = $referenceAt->copy()->addMinutes(10);
        $recentSince = now()->utc()->subHours($retryWindowHours + 1);

        $candidates = FreshdeskOutboundOperation::query()
            ->where('ticket_id', $ticketId)
            ->where('operation_type', 'change_due_date')
            ->where('state', '!=', 'superseded')
            ->where(function ($query) use ($windowStart, $windowEnd, $recentSince): void {
                $query->whereBetween('created_at', [$windowStart, $windowEnd])
                    ->orWhereBetween('completed_at', [$windowStart, $windowEnd])
                    ->orWhere('created_at', '>=', $recentSince)
                    ->orWhere('completed_at', '>=', $recentSince);
            })
            ->latest('created_at')
            ->limit(20)
            ->get();

        $normalizedTarget = $newDue->copy()->utc();
        $priorChanges = TicketDueDateChange::query()
            ->where('ticket_id', $ticketId)
            ->where('submitted_at', '<', $referenceAt)
            ->get(['new_due_at', 'submitted_at']);

        return $candidates->first(function (FreshdeskOutboundOperation $operation) use ($normalizedTarget, $priorChanges): bool {
            $operationDue = $operation->payload['new_due_date'] ?? null;
            if (! is_string($operationDue) || trim($operationDue) === '') {
                return false;
            }

            try {
                if (! Carbon::parse($operationDue)->utc()->equalTo($normalizedTarget)) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }

            $opRefAt = ($operation->completed_at ?? $operation->created_at)?->copy()->utc();
            if ($opRefAt === null) {
                return true;
            }

            // Skip operations already consumed by an earlier due-date change with the same target.
            $alreadyConsumed = $priorChanges->contains(function (TicketDueDateChange $change) use ($normalizedTarget, $opRefAt): bool {
                return $change->new_due_at !== null
                    && Carbon::parse($change->new_due_at)->utc()->equalTo($normalizedTarget)
                    && $change->submitted_at !== null
                    && Carbon::parse($change->submitted_at)->utc()->greaterThanOrEqualTo($opRefAt);
            });

            return ! $alreadyConsumed;
        });
    }

    private function resolveProcessingModeBeforeEvent(
        Ticket $ticket,
        array $changes,
        string $storedMode
    ): string {
        // due-driven is a terminal mode. No later webhook or snapshot may
        // move the ticket back to priority-driven.
        if ($storedMode === 'due-driven') {
            return 'due-driven';
        }

        $modeChange = collect($changes)->first(function (array $change): bool {
            $field = (string) ($change['field'] ?? '');

            return str_starts_with($field, 'cf_processing_mode')
                || str_starts_with($field, 'cf_sla_mode');
        });
        $oldMode = $modeChange['old_value'] ?? null;
        if (in_array($oldMode, ['priority-driven', 'due-driven'], true)) {
            return $oldMode;
        }

        // Ingress may already have applied the incoming mode to the metric.
        // The latest SLA stage still represents the state before this event.
        $stageMode = $ticket->slaStages()
            ->orderByDesc('sequence_number')
            ->value('processing_mode');

        return in_array($stageMode, ['priority-driven', 'due-driven'], true)
            ? $stageMode
            : $storedMode;
    }

    protected function recordDueDateStage(
        Ticket $ticket,
        TicketEvent $event,
        ?Carbon $oldDue,
        Carbon $newDue,
        Carbon $eventAt,
        array $customFields,
        string $processingMode,
        ?SlaPolicy $calculationPolicy = null,
        ?TicketTtrMetric $ttrMetric = null,
        ?TicketFirstResponseMetric $rtMetric = null,
        ?FreshdeskOutboundOperation $appDueDateOperation = null
    ): void {
        $policy = $calculationPolicy
            ?? SlaPolicy::getPolicy((string) $ticket->ticket_type, (string) $ticket->priority);
        if (! $policy || ! $oldDue) {
            return;
        }

        $this->stageService->checkpointOpenStage($ticket, $event, $eventAt, 'due_date_changed');

        $stage = TicketSlaStage::create([
            'ticket_id' => $ticket->ticket_id,
            'sla_policy_id' => $policy->id,
            'sequence_number' => ((int) $ticket->slaStages()->max('sequence_number')) + 1,
            'priority_stage_number' => null,
            'trigger_type' => 'due_date_change',
            'priority' => $policy->priority,
            'processing_mode' => $processingMode,
            'opened_at' => $eventAt,
            'opened_by_event_id' => $event->id,
        ]);

        $ttr = $ttrMetric ?? $ticket->getOrCreateTtrMetric();
        TicketSlaStageMetric::create([
            'ticket_sla_stage_id' => $stage->id,
            'metric_type' => 'ttr',
            'sla_goal_seconds' => $policy->total_seconds,
            'used_before_seconds' => $ttr->used_seconds,
            'effective_sla_seconds' => $ttr->total_seconds,
            'old_due_at' => $oldDue,
            'standard_due_at' => Carbon::parse($ticket->fd_created_at)->addSeconds($policy->total_seconds),
            'adjusted_due_at' => $newDue,
        ]);

        $rt = $rtMetric ?? $ticket->getOrCreateFirstResponseMetric();
        $isRtCompleted = $rt->hasFirstResponse() || in_array($rt->status, ['ended_replied', 'ended_closed_no_reply'], true);
        TicketSlaStageMetric::create([
            'ticket_sla_stage_id' => $stage->id,
            'metric_type' => 'rt',
            'sla_goal_seconds' => $policy->rt_seconds,
            'used_before_seconds' => $rt->used_seconds,
            'effective_sla_seconds' => $rt->total_seconds,
            'old_due_at' => $rt->latest_due_date_rt,
            'standard_due_at' => $rt->original_due_date_rt,
            'adjusted_due_at' => $rt->latest_due_date_rt,
            'metric_result' => $isRtCompleted ? 'not_applicable' : 'pending',
            'result_reason' => $isRtCompleted ? 'first_response_already_completed' : null,
        ]);

        $matchedOperation = $appDueDateOperation
            ?? $this->findAppDueDateOperation($ticket->ticket_id, $newDue, $eventAt);

        if ($matchedOperation !== null) {
            // App Timer updates Freshdesk using the shared server API key, so the
            // webhook actor is the API key owner, not the agent who submitted the change.
            $agentName = trim((string) ($matchedOperation->payload['agent_name'] ?? ''));
            $agentId = ! empty($matchedOperation->payload['agent_id'])
                ? (int) $matchedOperation->payload['agent_id']
                : 0;
        } else {
            $agentId = (int) ($event->event_data['conversation_data']['actor_id'] ?? 0);
            $agentName = trim((string) ($event->event_data['conversation_data']['actor_name'] ?? ''));
        }

        if ($agentName === '') {
            $agentName = 'System';
        }

        TicketDueDateChange::create([
            'ticket_id' => $ticket->ticket_id,
            'ticket_sla_stage_id' => $stage->id,
            'change_number' => ((int) $ticket->dueDateChanges()->max('change_number')) + 1,
            'old_due_at' => $oldDue,
            'new_due_at' => $newDue,
            'processing_phase' => $this->customFieldByPrefix(
                $customFields,
                ['cf_processing_phase']
            ) ?? 'unspecified',
            'reason_code' => $this->customFieldByPrefix(
                $customFields,
                ['cf_change_due_reason']
            ) ?? 'unspecified',
            'reason_detail' => null,
            'agent_id' => $agentId,
            'agent_name' => $agentName,
            'submitted_at' => $eventAt,
        ]);
    }

    protected function recalculateSlaOnDueDateChange(
        Ticket $ticket,
        ?Carbon $oldDue,
        Carbon $newDue,
        ?Carbon $eventAt = null,
        ?SlaPolicy $calculationPolicy = null,
        ?TicketTtrMetric $ttrMetric = null,
        ?TicketFirstResponseMetric $rtMetric = null,
        bool $preserveLayerBudgets = false
    ): void {
        $ttrMetric ??= $ticket->getOrCreateTtrMetric();
        if (! $ticket->fd_created_at || ! $ttrMetric->latest_due_date_ttr) {
            return;
        }

        $config = $calculationPolicy
            ?? SlaPolicy::getPolicy((string) $ticket->ticket_type, (string) $ticket->priority);

        if (! $config) {
            return;
        }

        if ($ttrMetric->processing_mode === 'due-driven' && $oldDue) {
            $diffSeconds = $newDue->timestamp - $oldDue->timestamp;
            $oldTotal = (int) $ttrMetric->total_seconds;
            $ttrMetric->total_seconds = max(0, $oldTotal + $diffSeconds);

            Log::info('DueDateChangedHandler: Cập nhật ttr_total theo công thức App', [
                'ticket_id' => $ticket->ticket_id,
                'old_ttr' => $oldTotal,
                'diff' => $diffSeconds,
                'new_ttr' => $ttrMetric->total_seconds,
            ]);
        } else {
            $createdAt = Carbon::parse($ticket->fd_created_at);
            $statusMetric = $ticket->getOrCreateStatusMetric();
            $pauseTime = (int) $statusMetric->waiting_total_seconds + (int) $statusMetric->pending_total_seconds + (int) $statusMetric->end_total_seconds;

            $ttrMetric->total_seconds = max(0, $newDue->timestamp - $createdAt->timestamp - $pauseTime);
        }

        $ttrMetric->save();

        $this->timerService->recalculateGroupMetrics(
            $ticket,
            $preserveLayerBudgets
                ? []
                : $this->fitAnchoredGroupBudgets($config, (int) $ttrMetric->total_seconds),
            $eventAt
        );

        $rtMetric ??= $ticket->getOrCreateFirstResponseMetric();
        if (! $rtMetric->hasFirstResponse() && ! in_array($rtMetric->status, ['ended_replied', 'ended_closed_no_reply'], true)) {
            $rtMetric->total_seconds = $config->rt_seconds;
            $this->timerService->recalculateRtMetrics($rtMetric);
            $rtMetric->save();

            Log::info('DueDateChangedHandler: Cập nhật rt_total theo config mới', [
                'ticket_id' => $ticket->ticket_id,
                'rt_total' => $config->rt_seconds,
            ]);
        }
    }

    /**
     * Resolve the anchor SLA policy for Due Date changes:
     * 1. In due-driven mode, preserve the policy anchored by the first due_date_change stage.
     * 2. If first due_date_change:
     *    - Priority from event Due Date snapshot (no DB query if present).
     *    - Fallback 1: closest priority_changed event where event_timestamp < eventAt.
     *    - Fallback 2: priority from ticket_created event.
     *    - Fallback 3: $ticket->priority with warning log.
     *    - Determine SlaPolicy (preserving version from active prior stage if same priority).
     */
    public function resolvePolicyBeforeFirstDueDate(
        Ticket $ticket,
        TicketEvent $event,
        Carbon $eventAt,
        array $ticketData = []
    ): ?SlaPolicy {
        // Priority-driven tickets must follow the current priority policy. Only
        // due-driven tickets keep the policy anchored by the first Due Date change.
        if ($ticket->getOrCreateTtrMetric()->processing_mode === 'due-driven') {
            $firstDueDatePolicyId = TicketSlaStage::query()
                ->where('ticket_id', $ticket->ticket_id)
                ->where('trigger_type', 'due_date_change')
                ->where('processing_mode', 'due-driven')
                ->orderBy('sequence_number')
                ->value('sla_policy_id');

            if ($firstDueDatePolicyId) {
                $policy = SlaPolicy::find($firstDueDatePolicyId);
                if ($policy) {
                    return $policy;
                }
            }
        }

        // 2. Lấy Priority tại thời điểm ngay trước Change Due Date theo thứ tự:
        // 2.1. Priority trong snapshot của chính event Due Date (không query lịch sử nếu có)
        $snapshotPriority = $ticketData['priority']
            ?? ($event->event_data['ticket_data']['priority'] ?? null);

        $resolvedPriority = null;
        if ($snapshotPriority !== null && $snapshotPriority !== '') {
            $resolvedPriority = $this->normalizePriority($snapshotPriority);
        }

        // 2.2. Nếu snapshot thiếu, lấy event Priority gần nhất có event_timestamp < thời gian Change Due Date
        if ($resolvedPriority === null) {
            $lastPriorityEvent = TicketEvent::query()
                ->where('ticket_id', $ticket->ticket_id)
                ->where('event_type', TicketEvent::EVENT_PRIORITY_CHANGED)
                ->where('event_timestamp', '<', $eventAt)
                ->orderByDesc('event_timestamp')
                ->orderByDesc('id')
                ->first();

            if ($lastPriorityEvent) {
                $priorityChange = collect($lastPriorityEvent->field_changes)->firstWhere('field', 'priority');
                $pri = $priorityChange['new_value']
                    ?? ($lastPriorityEvent->event_data['ticket_data']['priority'] ?? null);
                if ($pri !== null && $pri !== '') {
                    $resolvedPriority = $this->normalizePriority($pri);
                }
            }
        }

        // 2.3. Nếu chưa từng đổi Priority, lấy Priority từ ticket_created
        if ($resolvedPriority === null) {
            $createdEvent = TicketEvent::query()
                ->where('ticket_id', $ticket->ticket_id)
                ->where('event_type', TicketEvent::EVENT_TICKET_CREATED)
                ->orderBy('event_timestamp')
                ->orderBy('id')
                ->first();

            if ($createdEvent) {
                $pri = $createdEvent->event_data['ticket_data']['priority'] ?? null;
                if ($pri !== null && $pri !== '') {
                    $resolvedPriority = $this->normalizePriority($pri);
                }
            }
        }

        // 2.4. Chỉ fallback về $ticket->priority khi toàn bộ lịch sử thiếu dữ liệu và phải ghi warning log
        if ($resolvedPriority === null) {
            Log::warning('DueDateChangedHandler: Toàn bộ lịch sử thiếu dữ liệu Priority, fallback về ticket->priority', [
                'ticket_id' => $ticket->ticket_id,
                'fallback_priority' => $ticket->priority,
            ]);
            $resolvedPriority = $this->normalizePriority($ticket->priority);
        }

        // 3. Xác định SlaPolicy theo Priority vừa tìm được
        // Ưu tiên giữ đúng version từ stage trước đó của ticket nếu có cùng priority
        $policy = null;
        $lastStageBeforeDue = TicketSlaStage::query()
            ->where('ticket_id', $ticket->ticket_id)
            ->where('opened_at', '<=', $eventAt)
            ->orderByDesc('sequence_number')
            ->first();

        if ($lastStageBeforeDue && $lastStageBeforeDue->priority === $resolvedPriority && $lastStageBeforeDue->sla_policy_id) {
            $stagePolicy = SlaPolicy::find($lastStageBeforeDue->sla_policy_id);
            if ($stagePolicy
                && SlaPolicy::effectiveTicketType($stagePolicy->ticket_type)
                    === SlaPolicy::effectiveTicketType($ticket->ticket_type)
            ) {
                $policy = $stagePolicy;
            }
        }

        if (! $policy) {
            $policy = SlaPolicy::getPolicy((string) $ticket->ticket_type, (string) $resolvedPriority);
        }

        return $policy;
    }

    private function normalizePriority(mixed $priority): string
    {
        $map = [
            1 => 'Low', 2 => 'Medium', 3 => 'High', 4 => 'Urgent',
            '1' => 'Low', '2' => 'Medium', '3' => 'High', '4' => 'Urgent',
        ];

        return $map[$priority] ?? (is_string($priority) && $priority !== '' ? $priority : 'Low');
    }

    /**
     * Keep the anchor policy allocation and apply all Due Date delta to L4.
     * If a Due Date is shortened below the anchor SLA, shrink L4 first, then
     * L3, L2 and L1 so Group totals always equal the current TTR total.
     *
     * @return array<string, int>
     */
    private function fitAnchoredGroupBudgets(SlaPolicy $policy, int $targetTotal): array
    {
        $budgets = [
            'L1' => max(0, (int) $policy->l1_seconds),
            'L2' => max(0, (int) $policy->l2_seconds),
            'L3' => max(0, (int) $policy->l3_seconds),
            'L4' => max(0, (int) $policy->l4_seconds),
        ];
        $delta = max(0, $targetTotal) - array_sum($budgets);

        if ($delta >= 0) {
            $budgets['L4'] += $delta;

            return $budgets;
        }

        $remainingCut = abs($delta);
        foreach (['L4', 'L3', 'L2', 'L1'] as $layer) {
            $cut = min($remainingCut, $budgets[$layer]);
            $budgets[$layer] -= $cut;
            $remainingCut -= $cut;

            if ($remainingCut === 0) {
                break;
            }
        }

        return $budgets;
    }

    /**
     * Release 2 (BR-PRI-03): keep existing Layer budgets when a priority change
     * granted Extra Time (UC-1) or the previous stage already failed SLA
     * (UC-2 / UC-4). Only UC-3 (downgrade after Pass) and initial adjustments
     * reallocate Layer budgets to the new Priority policy.
     */
    private function shouldPreserveLayerBudgetsForPriorityReconciliation(Ticket $ticket): bool
    {
        if (! PriorityChangedHandler::serverOwnsPriorityDeadline()) {
            return false;
        }

        $openPriorityStage = $ticket->slaStages()
            ->whereNull('checkpoint_at')
            ->where('trigger_type', 'priority_change')
            ->where('processing_mode', 'priority-driven')
            ->latest('sequence_number')
            ->first();

        if (! $openPriorityStage) {
            return false;
        }

        $resultReason = (string) ($openPriorityStage->metrics()
            ->where('metric_type', 'ttr')
            ->value('result_reason') ?? '');

        return str_starts_with($resultReason, PriorityStageCalculator::SCENARIO_UPGRADE_PASS.':')
            || str_starts_with($resultReason, PriorityStageCalculator::SCENARIO_UPGRADE_FAIL.':')
            || str_starts_with($resultReason, PriorityStageCalculator::SCENARIO_DOWNGRADE_FAIL.':');
    }

    private function customFieldByPrefix(array $customFields, array $prefixes): mixed
    {
        foreach ($customFields as $key => $value) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with((string) $key, $prefix)) {
                    return $value;
                }
            }
        }

        return null;
    }
}
