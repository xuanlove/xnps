<?php

namespace App\Jobs;

use App\Models\Certificate;
use App\Models\NpsServer;
use App\Services\Cert\CertificateService;
use App\Services\Cert\HttpsProvisioner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * 证书长耗时操作（ACME 签发 / 启用 HTTPS / 轮换）异步 Job（M3）。
 * 结果写入缓存供 GET /api/admin/certificates/operations/{id} 轮询。
 */
class CertificateOperationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly string $operationId,
        public readonly string $action,
        public readonly array $payload,
    ) {}

    public static function cacheKey(string $operationId): string
    {
        return 'cert-op:'.$operationId;
    }

    public static function status(string $operationId): ?array
    {
        $value = Cache::get(self::cacheKey($operationId));

        return is_array($value) ? $value : null;
    }

    public function handle(CertificateService $certificates, HttpsProvisioner $https): void
    {
        $key = self::cacheKey($this->operationId);
        Cache::put($key, [
            'status' => 'running',
            'action' => $this->action,
            'started_at' => now()->toIso8601String(),
        ], now()->addHour());

        try {
            $data = match ($this->action) {
                'issue' => $this->issue($certificates),
                'enable_https' => $this->enableHttps($https),
                'rotate' => $this->rotate($https),
                default => throw new \InvalidArgumentException('unknown certificate action: '.$this->action),
            };
            Cache::put($key, [
                'status' => 'succeeded',
                'action' => $this->action,
                'data' => $data,
                'finished_at' => now()->toIso8601String(),
            ], now()->addHour());
        } catch (\Throwable $e) {
            Cache::put($key, [
                'status' => 'failed',
                'action' => $this->action,
                'error' => $e->getMessage(),
                'finished_at' => now()->toIso8601String(),
            ], now()->addHour());
            throw $e;
        }
    }

    private function issue(CertificateService $service): array
    {
        $server = ! empty($this->payload['server_id'])
            ? NpsServer::find($this->payload['server_id'])
            : null;
        $cert = $service->issueAcme(
            (array) $this->payload['domains'],
            $server,
            $this->payload['mode'] ?? null,
        );

        return [
            'id' => $cert->id,
            'name' => $cert->name,
            'domains' => $cert->domains,
            'not_after' => $cert->not_after?->toIso8601String(),
            'source' => $cert->source,
        ];
    }

    private function enableHttps(HttpsProvisioner $https): array
    {
        $server = NpsServer::findOrFail($this->payload['server_id']);
        $cert = Certificate::findOrFail($this->payload['certificate_id']);

        return $https->enable($server, $cert, (bool) ($this->payload['tls_verify'] ?? true));
    }

    private function rotate(HttpsProvisioner $https): array
    {
        $server = NpsServer::findOrFail($this->payload['server_id']);
        $cert = Certificate::findOrFail($this->payload['certificate_id']);

        return $https->rotate($server, $cert);
    }
}
