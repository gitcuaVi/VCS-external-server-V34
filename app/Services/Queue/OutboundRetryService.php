<?php

namespace App\Services\Queue;

use App\Exceptions\FreshdeskApiRateLimitExceededException;
use App\Models\FreshdeskOutboundOperation;
use App\Models\Ticket;
use App\Models\TicketSyncSuspension;
use App\Services\FreshdeskApiService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Manual recovery for outbound operations that ended in 'failed'.
 * Shared by the admin page and the outbound:retry-failed command.
 */
class OutboundRetryService
{
    /** Commands an operator may re-run one by one. */
    public const RETRYABLE_COMMANDS = ['change_due_date', 'change_group'];

    public function __construct(
        private readonly FreshdeskOutboundService $outbound,
        private readonly FreshdeskApiService $freshdesk
    ) {}

    /**
     * Add a note again on a ticket whose operation finished without it: the
     * follow-up link note, or the Due Date audit note (remote_id is the ticket
     * that gets the note). Sent once: the marker is cleared on success, and a
     * lock keeps two clicks from adding the note twice.
     */
    public function retryFollowupNote(string $operationId): FreshdeskOutboundOperation
    {
        $operation = FreshdeskOutboundOperation::query()->find($operationId);
        $payload = $operation?->payload ?? [];
        if (! $operation
            || ! in_array($operation->operation_type, ['create_followup_ticket', 'change_due_date'], true)
            || $operation->state !== 'completed'
            || empty($payload['link_note_error'])
            || empty($payload['note_body'])
            || (int) $operation->remote_id <= 0) {
            throw new InvalidArgumentException('Chỉ thêm lại được ghi chú của lệnh đã hoàn tất nhưng còn thiếu ghi chú.');
        }

        $lock = Cache::lock("followup-note:{$operationId}", 60);
        if (! $lock->get()) {
            throw new InvalidArgumentException('Ghi chú đang được thêm, thử lại sau ít giây.');
        }

        try {
            // Re-read under the lock: a click that ran just before may have finished.
            $current = FreshdeskOutboundOperation::query()->findOrFail($operationId);
            if (empty($current->payload['link_note_error'])) {
                throw new InvalidArgumentException('Ghi chú đã được thêm.');
            }

            try {
                $added = $this->freshdesk->addTicketNote((int) $current->remote_id, (string) $payload['note_body'], true);
            } catch (FreshdeskApiRateLimitExceededException) {
                throw new InvalidArgumentException('Freshdesk đang giới hạn tốc độ, thử lại sau ít phút.');
            }
            if (! $added) {
                throw new InvalidArgumentException('Freshdesk vẫn từ chối thêm ghi chú, xem Nhật ký lỗi hệ thống.');
            }

            $remaining = $current->payload;
            unset($remaining['link_note_error']);
            $current->update(['payload' => $remaining, 'last_error' => null]);

            return $current;
        } finally {
            $lock->release();
        }
    }

    /**
     * Stop an operation that has not been sent yet (waiting or waiting to retry).
     * It ends as 'failed' with the reason, so it shows in the failed list and can
     * be re-run from there. Operations already handed to a worker are refused:
     * their outcome at Freshdesk can no longer be undone from here.
     */
    public function stopOperation(string $operationId, string $actor): FreshdeskOutboundOperation
    {
        $stopped = FreshdeskOutboundOperation::query()
            ->whereKey($operationId)
            ->where('state', 'ready')
            ->update([
                'state' => 'failed',
                'completed_at' => now(),
                'lease_token' => null,
                'visibility_at' => null,
                'last_error' => "Dừng thủ công bởi {$actor}",
            ]);

        if ($stopped !== 1) {
            throw new InvalidArgumentException('Chỉ dừng được lệnh đang chờ gửi. Lệnh này đã được gửi đi hoặc không còn tồn tại.');
        }

        return FreshdeskOutboundOperation::query()->findOrFail($operationId);
    }

    /**
     * Queue a fresh sync_sla for the ticket. It pushes the latest DB state, so a
     * single new operation replaces every failed or waiting sync of that ticket.
     */
    public function resyncTicket(int $ticketId): FreshdeskOutboundOperation
    {
        if (! Ticket::query()->where('ticket_id', $ticketId)->exists()) {
            throw new InvalidArgumentException("Ticket {$ticketId} không có trong hệ thống.");
        }
        $this->refuseWhenSuspended($ticketId);

        return $this->outbound->enqueueCommand(
            $ticketId,
            FreshdeskOutboundService::SYNC_SLA,
            "sla-manual-resync:{$ticketId}:".Str::uuid(),
            ['source' => 'manual-retry']
        );
    }

    /**
     * Re-run one failed Due Date / Group command as a new copy. The failed row
     * stays as history. Refused when a newer command of the same type exists,
     * so an old value never overwrites a later change.
     */
    public function retryCommand(string $operationId): FreshdeskOutboundOperation
    {
        $operation = FreshdeskOutboundOperation::query()->find($operationId);
        if (! $operation) {
            throw new InvalidArgumentException('Không tìm thấy thao tác.');
        }

        if ($operation->state !== 'failed'
            || ! in_array($operation->operation_type, self::RETRYABLE_COMMANDS, true)) {
            throw new InvalidArgumentException('Chỉ chạy lại được lệnh đổi hạn xử lý hoặc đổi nhóm xử lý đang thất bại.');
        }

        if (! $this->isLatestCommand($operation)) {
            throw new InvalidArgumentException('Đã có lệnh mới hơn cùng loại, không chạy lại lệnh cũ.');
        }
        $this->refuseWhenSuspended((int) $operation->ticket_id);

        return FreshdeskOutboundOperation::query()->create([
            'operation_id' => (string) Str::uuid(),
            'idempotency_key' => "retry:{$operation->operation_id}:".Str::uuid(),
            'ticket_id' => $operation->ticket_id,
            'operation_type' => $operation->operation_type,
            'coalesce_key' => $operation->coalesce_key,
            'generation' => $operation->generation,
            'sync_epoch' => $operation->sync_epoch,
            'operation_version' => 1,
            'payload' => $operation->payload,
            'state' => 'ready',
            'available_at' => now(),
        ]);
    }

    private function refuseWhenSuspended(int $ticketId): void
    {
        if (TicketSyncSuspension::query()->whereKey($ticketId)->exists()) {
            throw new InvalidArgumentException("Ticket {$ticketId} đang ngừng đồng bộ. Bật lại ở tab Ngừng đồng bộ trước.");
        }
    }

    /**
     * True when no newer command of the same type exists for the ticket, in any
     * state. A newer failed command still reflects the agent's latest intent, so
     * an older value must never be replayed over it.
     */
    public function isLatestCommand(FreshdeskOutboundOperation $operation): bool
    {
        return ! FreshdeskOutboundOperation::query()
            ->where('ticket_id', $operation->ticket_id)
            ->where('operation_type', $operation->operation_type)
            ->where('operation_id', '!=', $operation->operation_id)
            ->where('created_at', '>', $operation->created_at)
            ->exists();
    }

    /**
     * Operation ids, among the given ones, that may show a "Chạy lại" button:
     * failed retryable commands that are the newest of their type per ticket.
     *
     * @param  iterable<FreshdeskOutboundOperation>  $operations
     * @return array<string, true>
     */
    public function retryableCommandIds(iterable $operations): array
    {
        $candidates = collect($operations)->filter(fn (FreshdeskOutboundOperation $op): bool => $op->state === 'failed'
            && in_array($op->operation_type, self::RETRYABLE_COMMANDS, true));
        if ($candidates->isEmpty()) {
            return [];
        }

        $latest = FreshdeskOutboundOperation::query()
            ->whereIn('ticket_id', $candidates->pluck('ticket_id')->unique()->all())
            ->whereIn('operation_type', self::RETRYABLE_COMMANDS)
            ->selectRaw('ticket_id, operation_type, MAX(created_at) as latest_created_at')
            ->groupBy('ticket_id', 'operation_type')
            ->get()
            ->mapWithKeys(fn ($row): array => [
                "{$row->ticket_id}:{$row->operation_type}" => (string) $row->latest_created_at,
            ]);

        return $candidates
            ->filter(function (FreshdeskOutboundOperation $op) use ($latest): bool {
                $newest = $latest->get("{$op->ticket_id}:{$op->operation_type}");

                return $newest !== null
                    && $op->created_at !== null
                    && $op->created_at->equalTo(\Illuminate\Support\Carbon::parse($newest));
            })
            ->mapWithKeys(fn (FreshdeskOutboundOperation $op): array => [$op->operation_id => true])
            ->all();
    }
}
