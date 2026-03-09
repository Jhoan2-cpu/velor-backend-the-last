<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Normalize legacy rows before adding strict checks.
        DB::statement(
            "UPDATE focus_tasks
             SET state = 'idle'
             WHERE state IS NULL OR state NOT IN ('idle', 'working', 'paused')"
        );

        DB::statement(
            "UPDATE focus_tasks
             SET active_mode = 'timer'
             WHERE active_mode IS NULL OR active_mode NOT IN ('timer', 'stopwatch')"
        );

        DB::statement(
            "UPDATE focus_time_entries
             SET mode_snapshot = 'timer'
             WHERE mode_snapshot IS NULL OR mode_snapshot NOT IN ('timer', 'stopwatch')"
        );

        // Enforce only one working task per user before creating partial unique index.
        DB::statement(
            "WITH ranked AS (
                 SELECT id,
                        ROW_NUMBER() OVER (
                            PARTITION BY user_id
                            ORDER BY updated_at DESC NULLS LAST, id DESC
                        ) AS rn
                 FROM focus_tasks
                 WHERE state = 'working'
             )
             UPDATE focus_tasks t
             SET state = 'paused'
             FROM ranked r
             WHERE t.id = r.id
               AND r.rn > 1"
        );

        DB::statement(
            "ALTER TABLE focus_tasks
             ADD CONSTRAINT focus_tasks_state_check
             CHECK (state IN ('idle', 'working', 'paused'))"
        );

        DB::statement(
            "ALTER TABLE focus_tasks
             ADD CONSTRAINT focus_tasks_active_mode_check
             CHECK (active_mode IN ('timer', 'stopwatch'))"
        );

        DB::statement(
            "ALTER TABLE focus_time_entries
             ADD CONSTRAINT focus_time_entries_mode_snapshot_check
             CHECK (mode_snapshot IN ('timer', 'stopwatch'))"
        );

        DB::statement(
            "CREATE UNIQUE INDEX focus_tasks_one_working_per_user_idx
             ON focus_tasks (user_id)
             WHERE state = 'working'"
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS focus_tasks_one_working_per_user_idx');
        DB::statement('ALTER TABLE focus_time_entries DROP CONSTRAINT IF EXISTS focus_time_entries_mode_snapshot_check');
        DB::statement('ALTER TABLE focus_tasks DROP CONSTRAINT IF EXISTS focus_tasks_active_mode_check');
        DB::statement('ALTER TABLE focus_tasks DROP CONSTRAINT IF EXISTS focus_tasks_state_check');
    }
};
