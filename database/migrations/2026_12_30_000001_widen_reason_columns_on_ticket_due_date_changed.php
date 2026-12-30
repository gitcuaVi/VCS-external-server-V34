<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The App and the API accept up to 255 characters for the Change Due Date
     * reason and phase, but these columns held 100. A longer reason failed the
     * due_date_changed event and blocked the ticket.
     */
    public function up(): void
    {
        Schema::table('ticket_due_date_changed', function (Blueprint $table): void {
            $table->string('processing_phase', 255)->change();
            $table->string('reason_code', 255)->change();
        });
    }

    public function down(): void
    {
        // Forward-only: going back to 100 would fail, or cut the text, once a
        // longer reason has been saved. The wider columns also work with the
        // previous release.
    }
};
