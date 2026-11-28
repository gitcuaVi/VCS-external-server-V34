<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Release 2 (BR-PRI-03): a stage metric that really granted extra time is
 * stored with eligibility_status = 'granted'. It marks tickets whose Due Date
 * the server owns; stage checkpoints never rewrite this column.
 *
 * Only the PostgreSQL CHECK constraint changes; no row is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE ticket_sla_stage_metrics DROP CONSTRAINT IF EXISTS ticket_sla_stage_metrics_eligibility_check');
        DB::statement("ALTER TABLE ticket_sla_stage_metrics ADD CONSTRAINT ticket_sla_stage_metrics_eligibility_check CHECK (eligibility_status IN ('eligible', 'ineligible', 'not_applicable', 'granted'))");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("UPDATE ticket_sla_stage_metrics SET eligibility_status = 'eligible' WHERE eligibility_status = 'granted'");
        DB::statement('ALTER TABLE ticket_sla_stage_metrics DROP CONSTRAINT IF EXISTS ticket_sla_stage_metrics_eligibility_check');
        DB::statement("ALTER TABLE ticket_sla_stage_metrics ADD CONSTRAINT ticket_sla_stage_metrics_eligibility_check CHECK (eligibility_status IN ('eligible', 'ineligible', 'not_applicable'))");
    }
};
