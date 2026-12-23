<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 证书部署历史（M4）：允许同一服务器保留多次部署记录，最新成功记录用于指纹对账
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificate_deployments', function (Blueprint $table) {
            $table->dropUnique(['server_id']);
            $table->index('server_id');
        });
    }

    public function down(): void
    {
        // 历史表可能同一 server 有多行：回滚前仅保留最新一行，避免重建唯一索引失败
        $seen = [];
        $keep = [];
        foreach (DB::table('certificate_deployments')->orderByDesc('id')->get(['id', 'server_id']) as $row) {
            if (! isset($seen[$row->server_id])) {
                $seen[$row->server_id] = true;
                $keep[] = $row->id;
            }
        }
        if (! empty($keep)) {
            DB::table('certificate_deployments')->whereNotIn('id', $keep)->delete();
        }
        Schema::table('certificate_deployments', function (Blueprint $table) {
            $table->dropIndex(['server_id']);
            $table->unique(['server_id']);
        });
    }
};
