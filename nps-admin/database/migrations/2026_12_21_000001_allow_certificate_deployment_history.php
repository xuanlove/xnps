<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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
        Schema::table('certificate_deployments', function (Blueprint $table) {
            $table->dropIndex(['server_id']);
            $table->unique(['server_id']);
        });
    }
};
