<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketSyncSuspension extends Model
{
    protected $primaryKey = 'ticket_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = ['ticket_id', 'reason', 'http_status', 'suspended_by', 'suspended_at'];

    protected function casts(): array
    {
        return ['suspended_at' => 'datetime'];
    }
}
