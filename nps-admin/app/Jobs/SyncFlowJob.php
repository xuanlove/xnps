<?php

namespace App\Jobs;

use App\Models\NpsServer;
use App\Services\Sync\SyncEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 流量采集 Job（M5）：每 5min 采集全部 shard，保证每个 client 5min 内完成一次采样。
 * 一次性任务，由 schedule:work 派发；ShouldBeUnique 防叠加。
 */
class SyncFlowJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $uniqueFor = 900;

    /** 全分片串行可能耗时较长，与缓存锁 TTL 对齐 */
    public int $timeout = 1800;

    public function __construct(
        public readonly int $serverId,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->serverId;
    }

    public function handle(SyncEngine $syncEngine): void
    {
        Log::withContext(['server_id' => $this->serverId, 'job' => static::class]);

        $server = NpsServer::find($this->serverId);
        if (! $server || ! $server->isActive()) {
            return;
        }

        $total = max(1, (int) config('nps.flow_shards', 16));

        // 防重叠执行（AUDIT M2）：唯一锁 TTL 到期或手工派发时，
        // 缓存锁保证同一服务器不会并发写计费基线（基线必须串行采样）
        $lock = Cache::lock("nps-flow:{$this->serverId}", 1800);
        try {
            if ($lock->get()) {
                try {
                    $ok = 0;
                    $failed = 0;
                    for ($shard = 0; $shard < $total; $shard++) {
                        try {
                            $result = $syncEngine->syncFlow($server, $shard, $total);
                            $ok++;
                            Log::debug("nps flow [{$server->name}] {$result}");
                        } catch (\Throwable $e) {
                            $failed++;
                            Log::warning("nps flow [{$server->name}] shard {$shard}/{$total} failed: {$e->getMessage()}");
                        }
                    }
                    Log::debug("nps flow [{$server->name}] all shards done: ok={$ok} failed={$failed}");
                } finally {
                    $lock->release();
                }
            } else {
                Log::debug("nps flow [{$server->name}] skipped: previous run still holds the lock");
            }
        } catch (\Throwable $e) {
            Log::warning("nps flow [{$server->name}] failed: {$e->getMessage()}");
        }
    }
}
