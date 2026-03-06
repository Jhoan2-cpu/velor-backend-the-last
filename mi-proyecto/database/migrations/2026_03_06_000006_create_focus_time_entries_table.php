<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('focus_time_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('focus_task_id_nullable')->nullable()->constrained('focus_tasks')->nullOnDelete();
            $table->string('task_title_snapshot')->nullable();
            $table->string('task_icon_snapshot')->nullable();
            $table->string('task_color_snapshot')->nullable();
            $table->integer('timer_target_snapshot_seconds')->nullable();
            $table->string('mode_snapshot');
            $table->timestamp('started_at_utc');
            $table->timestamp('ended_at_utc')->nullable();
            $table->integer('elapsed_seconds')->default(0);
            $table->string('stop_reason')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'started_at_utc']);
            $table->index(['focus_task_id_nullable', 'started_at_utc']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('focus_time_entries');
    }
};
