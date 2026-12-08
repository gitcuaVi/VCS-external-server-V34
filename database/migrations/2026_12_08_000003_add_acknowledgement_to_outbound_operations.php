<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An operator marks a failed operation as handled. It leaves the failed list,
     * the counts and the bulk re-runs, but stays in the table as history.
     */
    public function up(): void
    {
        Schema::table('freshdesk_outbound_operations', function (Blueprint $table) {
            $table->timestampTz('acknowledged_at')->nullable();
            $table->string('acknowledged_by', 100)->nullable();
            $table->string('acknowledged_note', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('freshdesk_outbound_operations', function (Blueprint $table) {
            $table->dropColumn(['acknowledged_at', 'acknowledged_by', 'acknowledged_note']);
        });
    }
};
