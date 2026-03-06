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
        Schema::create('user_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('locale')->default('en');
            $table->string('time_zone_name')->default('UTC');
            $table->boolean('ui_sounds_enabled')->default(true);
            $table->boolean('background_music_enabled')->default(false);
            $table->smallInteger('background_music_volume_percent')->default(50);
            $table->boolean('confirm_task_switch_enabled')->default(true);
            $table->boolean('sign_out_confirmation_enabled')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_settings');
    }
};
