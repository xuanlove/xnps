<?php

namespace App\Services\Provisioning;

use App\Models\NpsClient;
use App\Models\NpsServer;
use App\Models\NpsTunnel;
use App\Models\PortAllocation;
use App\Services\Nps\NpsApiClientFactory;
use App\Services\Nps\NpsException;
use App\Services\Sync\SyncEngine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 写操作 Saga（DESIGN.md §4.4）：nps API 无事务，
 * 统一模式：本地 pending → 调 API → 回读确认 → 提交；失败补偿。
 *
 * 端口池（DESIGN.md §4.5）：(server_id, port) 唯一约束预占，
 * nps 侧 TestServerPort 试监听为第二道防线；TTL 超时自动释放。
 */
class ProvisioningService
{
    public function __construct(
        private readonly NpsApiClientFactory $clientFactory,
        private readonly SyncEngine $syncEngine,
    ) {}

    // ------------------------------------------------------------------
    // client
    // ------------------------------------------------------------------

    /**
     * 创建 client：vkey 由 Laravel 统一生成（跨服务器可控，DESIGN.md §2.4-7）
     *
     * @return NpsClient 本地镜像（已回读确认）
     * @throws NpsException|ProvisioningException
     */
    public function createClient(NpsServer $server, array $params): NpsClient
    {
        $vkey = $params['vkey'] ?? $this->generateVkey();
        $api = $this->clientFactory->for($server);

        $api->addClient(array_merge($params, ['vkey' => $vkey]))
            ->orFail('client/add');

        // L1 写后回读：拉增量确认（changelog hook 保证 add client 产生变更）
        $this->pullChanges($server);

        $client = NpsClient::where('server_id', $server->id)
            ->where('vkey', $vkey)->first();

        if (! $client) {
            // 远端已创建但镜像回读失败：尽力补偿删除远端 client，避免孤儿资源
            $this->compensateClient($server, $vkey);
            throw new ProvisioningException('client created on nps but mirror not found after sync', ['vkey' => $vkey]);
        }

        return $client;
    }

    public function updateClient(NpsClient $client, array $params): void
    {
        $api = $this->clientFactory->for($client->server);
        $api->editClient($client->remote_id, $params)->orFail('client/edit');
        $this->pullChanges($client->server);
        $client->refresh();
    }

    /**
     * 删除 client：nps 侧级联删除其全部隧道与域名（DESIGN.md §2.4-1），
     * 调用方须先确认影响面
     */
    public function deleteClient(NpsClient $client): void
    {
        $server = $client->server;
        $api = $this->clientFactory->for($server);

        // 先收集端口绑定（pullChanges 后镜像隧道即被删除，届时查不到）
        $tunnelIds = NpsTunnel::where('client_id', $client->id)->pluck('id')->all();

        // 幂等：远端已不存在视为成功（del 对不存在 id 仍回 success）
        $api->delClient($client->remote_id)->orFail('client/del');
        $this->pullChanges($server);

        // 释放该 client 全部隧道的端口占用
        if (! empty($tunnelIds)) {
            PortAllocation::where('server_id', $server->id)
                ->whereIn('tunnel_id', $tunnelIds)
                ->delete();
        }

        NpsClient::where('id', $client->id)->delete();
    }

    // ------------------------------------------------------------------
    // tunnel
    // ------------------------------------------------------------------

    /**
     * 创建隧道（Saga）：
     *   1. 端口池预占（事务 + 唯一约束）
     *   2. 调 /index/add
     *   3. 回读确认（run_status 校验——nps 的 start 会虚报，DESIGN.md §2.4-3）
     *   4. 绑定端口占用
     *   5. 失败补偿：delTunnel + 释放预占
     *
     * @return NpsTunnel
     */
    public function createTunnel(NpsClient $client, array $params): NpsTunnel
    {
        $server = $client->server;
        $api = $this->clientFactory->for($server);

        $mode = $params['mode'] ?? 'tcp';
        $needsPort = ! in_array($mode, ['secret', 'p2p'], true);

        // secret/p2p 无监听端口，跳过端口池
        $heldPort = null;
        if ($needsPort) {
            $port = $params['port'] ?? null;
            $allowRanges = [];
            $reserved = [];
            if ($port === null) {
                // 自动分配时同时读取 nps 自身监听端口与 allow_ports 区间（H4）
                [$allowRanges, $reserved] = $this->allocationPolicy($server);
            }
            $heldPort = $this->holdPort($server, $port, $allowRanges, $reserved);
            $params['port'] = $heldPort;
        }

        try {
            $api->addTunnel(array_merge([
                'client_id' => $client->remote_id,
                'type' => $mode,
                'remark' => $params['remark'] ?? '',
                'target' => $params['target'] ?? '',
            ], $params))->orFail('index/add');

            // L1 回读确认
            $this->pullChanges($server);
            $tunnel = NpsTunnel::where('server_id', $server->id)
                ->where('client_id', $client->id)
                ->where('port', $heldPort ?? 0)
                ->where('mode', $mode)
                ->orderByDesc('remote_id')
                ->first();

            if (! $tunnel) {
                throw new ProvisioningException('tunnel created on nps but mirror not found after sync', $params);
            }

            // run_status 校验：nps 的 add/start 会虚报成功（端口实际未监听）
            if ($needsPort && ! $tunnel->run_status) {
                throw new ProvisioningException(
                    "tunnel {$tunnel->remote_id} created but not running (port {$heldPort} may be occupied)",
                    ['tunnel_id' => $tunnel->remote_id],
                );
            }

            // 提交：绑定端口占用
            if ($heldPort !== null) {
                PortAllocation::where('server_id', $server->id)
                    ->where('port', $heldPort)
                    ->update(['allocated' => true, 'tunnel_id' => $tunnel->id, 'held_at' => null]);
            }

            return $tunnel;
        } catch (\Throwable $e) {
            // 补偿：删除半成品隧道 + 释放端口预占
            $this->compensateTunnel($server, $heldPort);
            throw $e;
        }
    }

    public function deleteTunnel(NpsTunnel $tunnel): void
    {
        $server = $tunnel->server;
        $api = $this->clientFactory->for($server);

        $api->delTunnel($tunnel->remote_id)->orFail('index/del');
        $this->pullChanges($server);

        // 释放端口占用
        if ($tunnel->port > 0) {
            PortAllocation::where('server_id', $server->id)
                ->where('port', $tunnel->port)
                ->delete();
        }
        $tunnel->delete();
    }

    // ------------------------------------------------------------------
    // 端口池
    // ------------------------------------------------------------------

    /**
     * 端口预占：指定端口或从 allow_ports 区间自动分配。
     * (server_id, port) 唯一约束是防 TOCTOU 的第一道防线。
     *
     * @param  array  $reservedPorts  自动分配时跳过的端口（nps 自身监听端口，AUDIT M4）
     * @return int 分配到的端口
     * @throws ProvisioningException 无可用端口
     */
    public function holdPort(NpsServer $server, ?int $preferred = null, array $allowRanges = [], array $reservedPorts = []): int
    {
        // 先清理过期预占（TTL）
        PortAllocation::where('server_id', $server->id)
            ->where('allocated', false)
            ->where('held_at', '<', now()->subSeconds((int) config('nps.port_hold_ttl')))
            ->delete();

        $tryHold = function (int $port) use ($server): ?int {
            try {
                PortAllocation::create([
                    'server_id' => $server->id,
                    'port' => $port,
                    'allocated' => false,
                    'held_at' => now(),
                ]);

                return $port;
            } catch (\Throwable) {
                return null; // 唯一约束冲突：已被占用
            }
        };

        // 已分配端口一次性查出（AUDIT P2-3），避免逐端口 INSERT 试探
        $used = array_flip(
            PortAllocation::where('server_id', $server->id)
                ->pluck('port')
                ->map(fn ($p) => (int) $p)
                ->all()
        );

        if ($preferred !== null) {
            if (isset($used[$preferred])) {
                throw new ProvisioningException("port {$preferred} is already allocated on server {$server->name}");
            }
            $held = $tryHold($preferred);
            if ($held !== null) {
                return $held;
            }
            throw new ProvisioningException("port {$preferred} is already allocated on server {$server->name}");
        }

        // 自动分配：优先使用 nps.conf allow_ports 区间，否则默认 10000-65535
        $reserved = array_flip($reservedPorts);
        $ranges = ! empty($allowRanges) ? $allowRanges : [[10000, 65535]];
        $available = function () use ($ranges, $used, $reserved) {
            foreach ($ranges as [$min, $max]) {
                for ($port = max(1, (int) $min); $port <= min(65535, (int) $max); $port++) {
                    if (isset($used[$port]) || isset($reserved[$port])) {
                        continue; // 已占用或 nps 自身监听端口
                    }
                    yield $port;
                }
            }
        };

        $span = iterator_count($available());
        if ($span === 0) {
            throw new ProvisioningException("no available port on server {$server->name}");
        }

        // 随机起点，遇到并发抢占（唯一约束冲突）继续尝试下一个候选（不展开 55k 数组）
        $start = random_int(0, $span - 1);
        $i = 0;
        foreach ($available() as $port) {
            if ($i++ < $start) {
                continue;
            }
            $held = $tryHold($port);
            if ($held !== null) {
                return $held;
            }
        }
        $i = 0;
        foreach ($available() as $port) {
            if ($i++ >= $start) {
                break;
            }
            $held = $tryHold($port);
            if ($held !== null) {
                return $held;
            }
        }

        throw new ProvisioningException("no available port on server {$server->name}");
    }

    // ------------------------------------------------------------------
    // 内部
    // ------------------------------------------------------------------

    /**
     * L1 写后回读：拉取增量变更并应用（幂等，可安全重试）
     */
    public function pullChanges(NpsServer $server): void
    {
        $api = $this->clientFactory->for($server);
        $resp = $api->extVersion();
        if ($resp->ok) {
            $data = (array) $resp->data;
            $remoteSeq = (int) ($data['change_seq'] ?? 0);
            if ($remoteSeq > $server->last_synced_seq) {
                $this->syncEngine->syncChanges($server, $api, $server->last_synced_seq);
            }
            if ($remoteSeq < $server->last_synced_seq) {
                // nps 重启：全量对账
                $this->syncEngine->reconcile($server);
            }
            $server->forceFill([
                'change_seq' => $remoteSeq,
                'last_synced_seq' => $remoteSeq,
                'last_synced_at' => now(),
            ])->saveQuietly();
        }
    }

    /**
     * 补偿：删除远端半成品隧道（按端口分页定位）+ 释放端口预占
     */
    private function compensateTunnel(NpsServer $server, ?int $port): void
    {
        try {
            if ($port !== null) {
                $api = $this->clientFactory->for($server);
                $cursor = 0;
                for ($page = 0; $page < 200; $page++) {
                    $resp = $api->extList('tunnel', $cursor, 500);
                    if (! $resp->ok) {
                        break;
                    }
                    $data = (array) $resp->data;
                    $found = false;
                    foreach ((array) ($data['items'] ?? []) as $item) {
                        if ((int) ($item['port'] ?? -1) === $port) {
                            $api->delTunnel((int) $item['id']);
                            $found = true;
                        }
                    }
                    if ($found) {
                        break;
                    }
                    $cursor = (int) ($data['next_cursor'] ?? 0);
                    if ($cursor <= 0) {
                        break;
                    }
                }
                PortAllocation::where('server_id', $server->id)
                    ->where('port', $port)
                    ->where('allocated', false)
                    ->delete();
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('tunnel compensation failed: '.$e->getMessage(), [
                'server' => $server->id, 'port' => $port,
            ]);
        }
    }

    /**
     * 补偿：删除远端半成品 client（按 vkey 分页定位）
     */
    private function compensateClient(NpsServer $server, string $vkey): void
    {
        try {
            $api = $this->clientFactory->for($server);
            $cursor = 0;
            for ($page = 0; $page < 200; $page++) {
                $resp = $api->extList('client', $cursor, 500);
                if (! $resp->ok) {
                    return;
                }
                $data = (array) $resp->data;
                foreach ((array) ($data['items'] ?? []) as $item) {
                    if ((string) ($item['verify_key'] ?? '') === $vkey) {
                        $api->delClient((int) $item['id']);
                        return;
                    }
                }
                $cursor = (int) ($data['next_cursor'] ?? 0);
                if ($cursor <= 0) {
                    return;
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('client compensation failed: '.$e->getMessage(), [
                'server' => $server->id, 'vkey' => $vkey,
            ]);
        }
    }

    private function generateVkey(): string
    {
        // 与 nps 的 crypt.GetRandomString(16) 等价长度；查重防撞
        do {
            $vkey = strtolower(Str::random(16));
        } while (NpsClient::where('vkey', $vkey)->exists());

        return $vkey;
    }

    /**
     * 自动分配策略：返回 [allow_ports 区间, 需排除的 nps 监听端口]。
     * 读取失败不阻塞分配——run_status 回读校验仍为兜底防线。
     */
    private function allocationPolicy(NpsServer $server): array
    {
        $ports = [];
        if ($server->bridge_port > 0) {
            $ports[] = (int) $server->bridge_port;
        }
        $ranges = [];

        try {
            $resp = $this->clientFactory->for($server)->extConfigGet();
            if ($resp->ok) {
                $listenKeys = ['bridge_port', 'web_port', 'p2p_port', 'http_proxy_port', 'https_proxy_port'];
                foreach ((array) ($resp->data['entries'] ?? []) as $entry) {
                    $key = (string) ($entry['key'] ?? '');
                    $value = (string) ($entry['value'] ?? '');
                    if ($key === 'allow_ports') {
                        $ranges = self::parseAllowPorts($value);
                    } elseif (in_array($key, $listenKeys, true)) {
                        $port = (int) $value;
                        if ($port > 0) {
                            $ports[] = $port;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::debug(
                "port policy fetch failed for server {$server->id}: {$e->getMessage()}",
            );
        }

        return [$ranges, array_values(array_unique($ports))];
    }

    /**
     * 解析 nps.conf allow_ports（如 "9001-9009,10001,11000-12000"）。
     *
     * @return array<int, array{0:int,1:int}>
     */
    public static function parseAllowPorts(string $raw): array
    {
        $ranges = [];
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (str_contains($part, '-')) {
                [$min, $max] = array_map('trim', explode('-', $part, 2));
                if (! ctype_digit($min) || ! ctype_digit($max)) {
                    continue;
                }
                $min = (int) $min;
                $max = (int) $max;
                if ($min > $max) {
                    [$min, $max] = [$max, $min];
                }
            } else {
                if (! ctype_digit($part)) {
                    continue;
                }
                $min = $max = (int) $part;
            }
            $min = max(1, $min);
            $max = min(65535, $max);
            if ($min <= $max) {
                $ranges[] = [$min, $max];
            }
        }
        usort($ranges, fn ($a, $b) => $a[0] <=> $b[0]);

        return $ranges;
    }
}
