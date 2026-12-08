<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tickets the server no longer pushes to Freshdesk, because Freshdesk refuses
     * every update of them (404 / 405) or an admin stopped them by hand.
     * One row per ticket; no row means the ticket syncs normally.
     */
    public function up(): void
    {
        Schema::create('ticket_sync_suspensions', function (Blueprint $table) {
            $table->unsignedBigInteger('ticket_id')->primary();
            $table->string('reason', 255);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('suspended_by', 100);
            $table->timestampTz('suspended_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_sync_suspensions');
    }
};
