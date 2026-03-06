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
        Schema::create('focus_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('icon_tag');
            $table->string('color_tag');
            $table->string('alarm_time_local')->nullable();
            $table->integer('timer_initial_seconds')->default(0);
            $table->integer('timer_remaining_seconds')->default(0);
            $table->timestamp('timer_started_at_utc')->nullable();
            $table->timestamp('timer_ended_at_utc')->nullable();
            $table->integer('stopwatch_elapsed_seconds')->default(0);
            $table->timestamp('stopwatch_started_at_utc')->nullable();
            $table->timestamp('stopwatch_ended_at_utc')->nullable();
            $table->integer('total_tracked_seconds')->default(0);
            $table->string('active_mode')->default('timer');
            $table->string('state')->default('idle');
            $table->integer('version')->default(1);
            $table->timestamps();

            $table->index(['user_id', 'state']);
            $table->index(['user_id', 'updated_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('focus_tasks');
    }
};
