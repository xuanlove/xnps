<?php

namespace App\Services\Upgrade;

use App\Models\NpsClient;
use App\Models\NpsServer;
use App\Models\UpgradeArtifact;
use App\Models\UpgradeRun;
use App\Models\UpgradeStep;
use App\Services\Monitor\AlertService;
use App\Services\Nps\NpsApiClientFactory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * 版本滚动升级编排器（DESIGN.md §9.3）
 *
 * 官方 install.UpdateNps() 不可用（只拉 GitHub latest、无版本选择、
 * 无回滚、官方二进制不含 ext 模块）——升级一律走本编排器：
 *
 *   1. 预检：兼容矩阵（core version 必须不变，否则旧 npc 全量握手失败）
 *            + 在线 npc Version 扫描 + conf 快照存档
 *   2. canary：先升 1 台 → 健康验证 → 观察窗口
 *   3. 分批滚动：每批 batch_size 台，批间健康检查
 *   4. 单台：/ext/upgrade（url 模式，sha256 强校验，rename 原子替换）
 *            → /ext/restart → 健康验证（版本号核对）
 *   5. 失败自动回滚：回推旧制品（制品库留存）+ restart + 告警
 */
class UpgradeOrchestrator
{
    public function __construct(
        private readonly NpsApiClientFactory $clientFactory,
        private readonly AlertService $alerts,
    ) {}

    // ------------------------------------------------------------------
    // 编排入口
    // ------------------------------------------------------------------

    /**
     * 创建并执行一次升级 run（canary + 滚动批次）
     *
     * @param  array  $serverIds  目标服务器
     * @param  int|null  $canaryServerId  灰度首台（空=取第一台）
     * @return UpgradeRun
     */
    public function start(UpgradeArtifact $artifact, array $serverIds, ?int $canaryServerId = null, int $observeSeconds = 900): UpgradeRun
    {
        $serverIds = array_values(array_unique(array_map('intval', $serverIds)));
        if (empty($serverIds)) {
            throw new \InvalidArgumentException('no target servers');
        }
        $this->assertReady($artifact, $serverIds, $observeSeconds);
        $canaryServerId ??= $serverIds[0];

        $run = UpgradeRun::create([
            'artifact_id' => $artifact->id,
            'server_ids' => $serverIds,
            'canary_server_id' => $canaryServerId,
            'observe_seconds' => $observeSeconds,
            'status' => UpgradeRun::STATUS_RUNNING,
            'started_at' => now(),
        ]);
        foreach ($serverIds as $sid) {
            UpgradeStep::create([
                'run_id' => $run->id,
                'server_id' => $sid,
                'status' => UpgradeStep::STATUS_PENDING,
            ]);
        }

        return $this->execute($run, $artifact, $serverIds, $canaryServerId, $observeSeconds);
    }

    /**
     * 升级前置校验（M2/M12/H6）：签名密钥、HTTPS 可达下载地址、制品文件、run 规模上限。
     */
    public function assertReady(UpgradeArtifact $artifact, array $serverIds, int $observeSeconds): void
    {
        if (trim((string) config('nps.upgrade.sign_key')) === '') {
            throw new \RuntimeException('NPS_UPGRADE_SIGN_KEY is not configured; signed upgrades are required');
        }
        $url = $artifact->downloadUrl();
        if (! str_starts_with(strtolower($url), 'https://')) {
            throw new \RuntimeException('artifact download URL must be HTTPS reachable from nps; set NPS_ARTIFACT_BASE_URL');
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true)) {
            throw new \RuntimeException('artifact download host must be reachable from nps (not loopback); set NPS_ARTIFACT_BASE_URL');
        }
        if (! Storage::exists($artifact->filename)) {
            throw new \RuntimeException('artifact file missing in storage: '.$artifact->filename);
        }
        $count = count(array_unique(array_map('intval', $serverIds)));
        $observe = $count > 1 ? min($observeSeconds, 900) : 0;
        $estimated = 300 + $count * 300 + $observe;
        $max = (int) config('nps.upgrade.max_timeout_seconds', 7200);
        if ($estimated > $max) {
            throw new \InvalidArgumentException("upgrade run too large: estimated {$estimated}s exceeds max {$max}s; split target servers into smaller runs");
        }
    }

    private function signArtifact(UpgradeArtifact $artifact): string
    {
        $key = trim((string) config('nps.upgrade.sign_key'));
        if ($key === '') {
            throw new \RuntimeException('NPS_UPGRADE_SIGN_KEY is not configured; signed upgrades are required');
        }
        $bytes = Storage::get($artifact->filename);
        if ($bytes === null) {
            throw new \RuntimeException('artifact file missing in storage: '.$artifact->filename);
        }

        return base64_encode(hash_hmac('sha256', $bytes, $key, true));
    }

    /**
     * 在既有 Run 上执行编排（异步 Job 复用控制器已创建的 Run，避免重复记录）
     */
    public function execute(UpgradeRun $run, UpgradeArtifact $artifact, array $serverIds, ?int $canaryServerId, int $observeSeconds): UpgradeRun
    {
        // canary 优先，其余保持原顺序
        $ordered = array_values(array_unique(array_merge([$canaryServerId], array_diff($serverIds, [$canaryServerId]))));

        $results = [];
        foreach ($ordered as $index => $serverId) {
            $server = NpsServer::find($serverId);
            if (! $server || ! $server->isActive()) {
                $results[$serverId] = ['status' => 'skipped', 'reason' => 'server not active'];
                continue;
            }

            $result = $this->upgradeOne($run, $server, $artifact);
            $results[$serverId] = $result;

            // canary 失败 → 中止整批（DESIGN.md §9.3 灰度语义）
            if ($serverId === $canaryServerId && ($result['status'] !== 'succeeded')) {
                $run->update([
                    'status' => UpgradeRun::STATUS_ABORTED,
                    'summary' => ['aborted_at' => $canaryServerId, 'results' => $results],
                    'finished_at' => now(),
                ]);

                return $run->fresh();
            }

            // canary 成功 → 观察窗口（生产 15 分钟；测试可传 0），
            // 观察结束必须复检一次版本/可达性（I3.1），避免“睡完即视为健康”。
            if ($serverId === $canaryServerId && $index < count($ordered) - 1 && $observeSeconds > 0) {
                Log::info("upgrade run {$run->id}: canary ok, observing {$observeSeconds}s");
                sleep(min($observeSeconds, 900));
                if (! $this->versionMatches($server, $artifact->version)) {
                    $error = "canary unhealthy after {$observeSeconds}s observation";
                    $rollback = $this->rollback($server, (string) ($result['old'] ?? ''), $this->clientFactory->for($server));
                    $run->steps()->where('server_id', $server->id)->update([
                        'status' => $rollback['ok'] ? UpgradeStep::STATUS_ROLLED_BACK : UpgradeStep::STATUS_FAILED,
                        'new_version' => $rollback['ok'] ? ($result['old'] ?? null) : null,
                        'error' => $error.'; rollback: '.($rollback['ok'] ? 'ok' : $rollback['error']),
                        'finished_at' => now(),
                    ]);
                    $this->alerts->raise($server, 'upgrade_failed', 'critical',
                        "upgrade to {$artifact->version} failed on {$server->name} after canary observation, "
                            .($rollback['ok'] ? 'rolled back' : 'ROLLBACK ALSO FAILED'),
                        ['verify_error' => $error, 'rollback' => $rollback],
                    );
                    $results[$serverId] = ['status' => $rollback['ok'] ? 'rolled_back' : 'failed', 'error' => $error];
                    $run->update([
                        'status' => UpgradeRun::STATUS_ABORTED,
                        'summary' => [
                            'aborted_at' => $serverId,
                            'reason' => 'canary observation failed',
                            'results' => $results,
                        ],
                        'finished_at' => now(),
                    ]);

                    return $run->fresh();
                }
            }
        }

        $skipped = count(array_filter($results, fn ($r) => ($r['status'] ?? '') === 'skipped'));
        $attempted = count($serverIds) - $skipped;
        $succeeded = count(array_filter($results, fn ($r) => ($r['status'] ?? '') === 'succeeded'));
        $rolledBack = count(array_filter($results, fn ($r) => ($r['status'] ?? '') === 'rolled_back'));

        $status = match (true) {
            $attempted === 0 => UpgradeRun::STATUS_ABORTED,
            $succeeded === $attempted => UpgradeRun::STATUS_SUCCEEDED,
            default => UpgradeRun::STATUS_FAILED,
        };
        $run->update([
            'status' => $status,
            'summary' => [
                'total' => count($serverIds),
                'skipped' => $skipped,
                'attempted' => $attempted,
                'succeeded' => $succeeded,
                'failed' => $attempted - $succeeded,
                'rolled_back' => $rolledBack,
                'results' => $results,
                'artifact' => $artifact->version,
            ],
            'finished_at' => now(),
        ]);

        return $run->fresh();
    }

    // ------------------------------------------------------------------
    // 单台升级（含预检 / 验证 / 回滚）
    // ------------------------------------------------------------------

    /**
     * @return array{status: string, ...}
     */
    public function upgradeOne(UpgradeRun $run, NpsServer $server, UpgradeArtifact $artifact): array
    {
        $step = $run->steps()->firstOrCreate(
            ['server_id' => $server->id],
            ['run_id' => $run->id, 'status' => UpgradeStep::STATUS_PENDING],
        );
        $step->update(['status' => UpgradeStep::STATUS_PRECHECKING, 'started_at' => now()]);

        $api = $this->clientFactory->for($server);

        // ---- 1. 预检 ----
        try {
            $precheck = $this->precheck($server, $artifact, $api);
        } catch (\Throwable $e) {
            return $this->failStep($step, $server, "precheck failed: {$e->getMessage()}", $e->getMessage());
        }
        $oldVersion = $precheck['current_version'];

        // ---- 2. 升级（url 模式：nps 出方向从制品库下载）----
        $step->update(['status' => UpgradeStep::STATUS_UPGRADING, 'old_version' => $oldVersion, 'precheck' => $precheck]);
        $resp = $api->call('POST', '/ext/upgrade', [], [
            'mode' => 'url',
            'url' => $artifact->downloadUrl(),
            'sha256' => $artifact->sha256,
            'version' => $artifact->version,
            'signature' => $this->signArtifact($artifact),
            'restart' => true, // 替换后联动重启
        ]);
        if (! $resp->ok) {
            // 升级请求失败（sha256 不匹配 / 下载失败）：二进制未替换，无需回滚
            return $this->failStep($step, $server, "ext/upgrade failed: {$resp->msg}", $resp->msg);
        }

        // ---- 3. 健康验证：等待重启 + 版本号核对 ----
        $step->update(['status' => UpgradeStep::STATUS_VERIFYING]);
        $verify = $this->waitHealthy($server, $artifact->version);
        if ($verify['ok']) {
            $step->update([
                'status' => UpgradeStep::STATUS_SUCCEEDED,
                'new_version' => $artifact->version,
                'result' => $verify + ['upgraded_at' => now()->toIso8601String()],
                'finished_at' => now(),
            ]);

            return ['status' => 'succeeded', 'old' => $oldVersion, 'new' => $artifact->version];
        }

        // ---- 4. 失败自动回滚：回推旧制品 + 重启 ----
        Log::error("upgrade verify failed for {$server->name}: {$verify['error']}, rolling back");
        $rollback = $this->rollback($server, $oldVersion, $api);
        $step->update([
            'status' => $rollback['ok'] ? UpgradeStep::STATUS_ROLLED_BACK : UpgradeStep::STATUS_FAILED,
            'new_version' => $rollback['ok'] ? $oldVersion : null,
            'error' => "verify failed: {$verify['error']}; rollback: ".($rollback['ok'] ? 'ok' : $rollback['error']),
            'result' => ['verify' => $verify, 'rollback' => $rollback],
            'finished_at' => now(),
        ]);
        $this->alerts->raise($server, 'upgrade_failed', 'critical',
            "upgrade to {$artifact->version} failed on {$server->name}, ".($rollback['ok'] ? 'rolled back' : 'ROLLBACK ALSO FAILED'),
            ['verify' => $verify, 'rollback' => $rollback],
        );

        return ['status' => $rollback['ok'] ? 'rolled_back' : 'failed', 'error' => $verify['error']];
    }

    // ------------------------------------------------------------------
    // 预检（DESIGN.md §9.3/§9.4）
    // ------------------------------------------------------------------

    /**
     * 步骤失败落地：status=failed + 错误信息
     */
    private function failStep(UpgradeStep $step, NpsServer $server, string $message, string $error): array
    {
        $step->update([
            'status' => UpgradeStep::STATUS_FAILED,
            'error' => $message,
            'finished_at' => now(),
        ]);
        $this->alerts->raise($server, 'upgrade_failed', 'critical', $message, ['error' => $error]);

        return ['status' => 'failed', 'error' => $message];
    }

    private function precheck(NpsServer $server, UpgradeArtifact $artifact, $api): array
    {
        $resp = $api->extVersion()->orFail('precheck ext/version');
        $data = (array) $resp->data;
        $currentVersion = (string) ($data['version'] ?? '');
        $coreVersion = (string) ($data['core_version'] ?? '');
        $extVersion = (string) ($data['ext_version'] ?? '');
        $currentSignature = sprintf('%s-ext%s', $currentVersion, $extVersion);

        // 兼容矩阵：core version 必须不变（bridge 握手校验 md5(core version)，
        // 变了会导致旧 npc 全量握手失败——DESIGN.md §9.4）
        if ($coreVersion !== $artifact->compatible_core_version) {
            throw new \RuntimeException(sprintf(
                'core version mismatch: server=%s artifact compatible=%s（升级会断开全部旧 npc）',
                $coreVersion, $artifact->compatible_core_version,
            ));
        }

        // 在线 npc Version 扫描：全部在兼容范围（当前实现要求 == core version）
        $incompatible = NpsClient::where('server_id', $server->id)
            ->where('is_connect', true)
            ->whereNotNull('npc_version')
            ->where('npc_version', '!=', $coreVersion)
            ->count();
        if ($incompatible > 0) {
            throw new \RuntimeException("{$incompatible} online npc with incompatible core version (need {$coreVersion})");
        }

        // 回滚可行性预检（AUDIT M6）：当前线上版本制品必须在库，
        // 否则升级失败时无法自动回滚（服务器将陷死需人工带外恢复）。
        // 版本口径：制品 version 为 {core}-ext{ext} 签名；旧数据可能存裸 core，二者均兼容。
        $oldArtifact = UpgradeArtifact::where('version', $currentSignature)
            ->orWhere('version', $currentVersion)
            ->first();
        if (! $oldArtifact) {
            throw new \RuntimeException(
                "old artifact {$currentSignature} not in library, rollback impossible (upload the currently running version to the artifact library first)",
            );
        }

        // conf 快照存档（脱敏版，用于升级前后 diff 审计；升级流程不动 conf 文件）
        $confSnapshot = null;
        $confResp = $api->extConfigGet();
        if ($confResp->ok) {
            $path = "conf-backups/{$server->id}/".now()->format('YmdHis').'.json';
            Storage::put($path, json_encode((array) $confResp->data, JSON_PRETTY_PRINT));
            $confSnapshot = $path;
        }

        return [
            'current_version' => $currentSignature,
            'core_version' => $coreVersion,
            'online_npc' => NpsClient::where('server_id', $server->id)->where('is_connect', true)->count(),
            'conf_snapshot' => $confSnapshot,
        ];
    }

    // ------------------------------------------------------------------
    // 健康验证与回滚
    // ------------------------------------------------------------------

    /**
     * 快速版本复检（不进入退避睡眠），用于 canary 观察窗口结束后确认健康。
     */
    private function versionMatches(NpsServer $server, string $expectedVersion): bool
    {
        $resp = $this->clientFactory->for($server)->extVersion();
        if (! $resp->ok) {
            return false;
        }
        $data = (array) $resp->data;

        return sprintf('%s-ext%s', $data['version'] ?? '', $data['ext_version'] ?? '') === $expectedVersion;
    }

    /**
     * 等待重启完成并核对新版本（/ext/version）。
     * 版本签名约定："{version}-ext{ext_version}"（如 0.26.10-ext0.1.1），
     * 与制品库的 version 字段一致——同时覆盖 nps 版本与 ext 模块版本
     */
    private function waitHealthy(NpsServer $server, string $expectedVersion): array
    {
        $delays = [3, 5, 8, 13, 21, 34]; // ~84s
        foreach ($delays as $delay) {
            sleep($delay);
            $resp = $this->clientFactory->for($server)->extVersion();
            if ($resp->ok) {
                $data = (array) $resp->data;
                $signature = sprintf('%s-ext%s', $data['version'] ?? '', $data['ext_version'] ?? '');
                if ($signature === $expectedVersion) {
                    return ['ok' => true, 'version' => $signature];
                }
                // 签名不匹配：可能还在旧进程（重启未完成）——继续退避
            }
        }
        $final = $this->clientFactory->for($server)->extVersion();
        $got = $final->ok
            ? sprintf('%s-ext%s', ((array) $final->data)['version'] ?? '?', ((array) $final->data)['ext_version'] ?? '?')
            : 'unreachable';

        return ['ok' => false, 'error' => "version mismatch: expected={$expectedVersion} got={$got}"];
    }

    /**
     * 回滚：回推旧版本制品（制品库留存）+ 重启 + 验证
     */
    private function rollback(NpsServer $server, string $oldVersion, $api): array
    {
        // 与预检保持一致：兼容 {core}-ext{ext} 签名与裸 core 两种历史入库口径
        $coreVersion = preg_replace('/-ext[^/]+$/', '', $oldVersion);
        $oldArtifact = UpgradeArtifact::where('version', $oldVersion)
            ->orWhere('version', $coreVersion)
            ->first();
        if (! $oldArtifact) {
            return ['ok' => false, 'error' => "old artifact {$oldVersion} not in library（无法自动回滚，需人工介入）"];
        }

        $resp = $api->call('POST', '/ext/upgrade', [], [
            'mode' => 'url',
            'url' => $oldArtifact->downloadUrl(),
            'sha256' => $oldArtifact->sha256,
            'version' => $oldArtifact->version,
            'signature' => $this->signArtifact($oldArtifact),
            'restart' => true,
        ]);
        if (! $resp->ok) {
            return ['ok' => false, 'error' => 'rollback ext/upgrade failed: '.$resp->msg];
        }

        $verify = $this->waitHealthy($server, $oldVersion);

        return $verify['ok']
            ? ['ok' => true, 'version' => $oldVersion]
            : ['ok' => false, 'error' => 'rollback verify failed: '.$verify['error']];
    }
}
