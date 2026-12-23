<?php

namespace App\Jobs;

use App\Models\UpgradeRun;
use App\Services\Upgrade\UpgradeOrchestrator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * 升级编排 Job（DESIGN.md §9.3）：异步执行一次 run（canary + 滚动批次）
 * 超时按服务器数 × 单台上限（升级+验证+回滚最坏 ~5 分钟/台）
 */
class UpgradeRunJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** 超时后由队列标记失败并触发 failed()，避免 run 永久停在 running */
    public bool $failOnTimeout = true;

    /**
     * 单次 run 超时（秒）。必须是属性而非 timeout() 方法：
     * Laravel Queue::createObjectPayload 只读取 $job->timeout 属性（H6）。
     */
    public int $timeout;

    public function __construct(
        public readonly int $runId,
    ) {
        $run = UpgradeRun::find($runId);
        $servers = count($run?->server_ids ?? []);
        $observe = $servers > 1 ? min((int) ($run?->observe_seconds ?? 900), 900) : 0;
        $this->timeout = 300 + $servers * 300 + $observe;
    }

    public function handle(UpgradeOrchestrator $orchestrator): void
    {
        $run = UpgradeRun::with('artifact')->find($this->runId);
        if (! $run || $run->status !== UpgradeRun::STATUS_RUNNING) {
            return;
        }

        try {
            $orchestrator->assertReady(
                $run->artifact,
                $run->server_ids,
                (int) $run->observe_seconds,
            );
            $finished = $orchestrator->execute(
                $run,
                $run->artifact,
                $run->server_ids,
                $run->canary_server_id,
                (int) $run->observe_seconds,
            );
            Log::info("upgrade run {$run->id} finished: {$finished->status}", ['summary' => $finished->summary]);
        } catch (\Throwable $e) {
            $run->update([
                'status' => UpgradeRun::STATUS_FAILED,
                'finished_at' => now(),
                'summary' => ['error' => $e->getMessage()],
            ]);
            Log::error("upgrade run {$run->id} failed: {$e->getMessage()}");
        }
    }

    /**
     * 队列最终失败/超时回调：把仍处于 running 的 run 落为 failed，避免悬挂。
     */
    public function failed(?\Throwable $e = null): void
    {
        $run = UpgradeRun::find($this->runId);
        if (! $run || $run->status !== UpgradeRun::STATUS_RUNNING) {
            return;
        }
        $run->update([
            'status' => UpgradeRun::STATUS_FAILED,
            'finished_at' => now(),
            'summary' => array_merge((array) $run->summary, [
                'error' => $e?->getMessage() ?: 'upgrade job failed or timed out',
            ]),
        ]);
        Log::error("upgrade run {$run->id} failed by queue: ".($e?->getMessage() ?: 'timeout/failed'));
    }
}
