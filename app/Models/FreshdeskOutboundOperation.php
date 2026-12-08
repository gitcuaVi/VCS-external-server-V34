<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class FreshdeskOutboundOperation extends Model
{
    /** Freshdesk answers the job retries on its own; any other HTTP status is permanent. */
    public const TRANSIENT_STATUSES = [408, 425, 429, 500, 502, 503, 504];

    protected $primaryKey = 'operation_id';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'operation_id', 'idempotency_key', 'ticket_id', 'operation_type',
        'coalesce_key', 'generation', 'sync_epoch', 'operation_version',
        'payload', 'state', 'lease_token', 'available_at', 'visibility_at',
        'attempt_count', 'last_error', 'remote_id', 'completed_at',
        'reconcile_only', 'acknowledged_at', 'acknowledged_by', 'acknowledged_note',
    ];

    protected $casts = [
        'payload' => 'array',
        'generation' => 'integer',
        'sync_epoch' => 'integer',
        'operation_version' => 'integer',
        'attempt_count' => 'integer',
        'available_at' => 'datetime',
        'visibility_at' => 'datetime',
        'completed_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'reconcile_only' => 'boolean',
    ];

    /** Failed operations an operator has not marked as handled. */
    public function scopeOpenFailed(Builder $query): Builder
    {
        return $query->where('state', 'failed')->whereNull('acknowledged_at');
    }

    /** Filter by the kind of error in last_error: 'transient', 'permanent' or 'unknown'. */
    public function scopeOfErrorKind(Builder $query, string $kind): Builder
    {
        $transient = static function (Builder $inner): void {
            foreach (self::TRANSIENT_STATUSES as $status) {
                $inner->orWhere('last_error', 'like', "%status={$status}%");
            }
        };

        return match ($kind) {
            'transient' => $query->where($transient),
            'permanent' => $query
                ->where('last_error', 'like', '%status=%')
                ->whereNot($transient),
            'unknown' => $query->where(static function (Builder $inner): void {
                $inner->whereNull('last_error')->orWhere('last_error', 'not like', '%status=%');
            }),
            default => $query,
        };
    }
}
