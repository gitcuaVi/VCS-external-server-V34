<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_logic_outboxes', function (Blueprint $table): void {
            // Times a ticket was handed out again without finishing (expired lease or
            // failed Redis dispatch). Past the limit the ticket is blocked instead.
            $table->unsignedSmallInteger('redispatch_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('ticket_logic_outboxes', function (Blueprint $table): void {
            $table->dropColumn('redispatch_count');
        });
    }
};
