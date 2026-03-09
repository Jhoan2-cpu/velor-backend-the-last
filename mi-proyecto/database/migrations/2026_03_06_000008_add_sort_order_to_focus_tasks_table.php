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
        Schema::table('focus_tasks', function (Blueprint $table) {
            $table->integer('sort_order')->default(0)->after('user_id');
            $table->index(['user_id', 'sort_order']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('focus_tasks', function (Blueprint $table) {
            $table->dropIndex('focus_tasks_user_id_sort_order_index');
            $table->dropColumn('sort_order');
        });
    }
};
