<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 跨账期配额恢复标记：throttle/disable 在上期结束后按当前套餐恢复一次
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flow_monthly', function (Blueprint $table) {
            $table->timestamp('quota_restored_at')->nullable()->after('quota_action_at');
        });
    }

    public function down(): void
    {
        Schema::table('flow_monthly', function (Blueprint $table) {
            $table->dropColumn('quota_restored_at');
        });
    }
};
