<?php

namespace App\Jobs;

use App\Services\Portal\BillingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * 跨账期配额恢复（审计残留 #4）：上期 throttle/disable 的客户端按当前套餐恢复。
 */
class RestoreQuotaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function handle(BillingService $billing): void
    {
        $billing->restoreExpiredQuota();
    }
}
