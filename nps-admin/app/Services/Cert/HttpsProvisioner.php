<?php

namespace App\Services\Cert;

use App\Models\Certificate;
use App\Models\NpsServer;
use App\Services\Monitor\AlertService;
use App\Services\Nps\NpsApiClientFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * HTTPS 首次启用编排器（DESIGN.md §7.2 / §10）
 *
 * 防管理面自锁的关键顺序（编排器保证）：
 *   1. 推证书（/ext/cert，不重启）——ApplyCert 不再修改 web_open_ssl
 *   2. 开 web_open_ssl=true（/ext/config 写 conf）
 *   3. 联动重启（/ext/restart）
 *   4. HTTPS 探活（/auth/gettime）
 *   5. 切换 server.api_url 到 https://（Laravel 侧后续调用走 TLS）
 *
 * 任一步失败都会尝试回滚 web_open_ssl=false 并恢复 HTTP 探活；若回滚也失败，
 * 则告警并由人工带外处理（H1）。
 */
class HttpsProvisioner
{
    public function __construct(
        private readonly NpsApiClientFactory $clientFactory,
        private readonly CertificateService $certificateService,
        private readonly AlertService $alerts,
    ) {}

    /**
     * 为一台服务器启用 HTTPS
     *
     * @param  bool  $tlsVerify 切换 https 后是否校验证书（M1：默认 true；自签需显式传 false 并告警）
     * @return array 编排结果
     */
    public function enable(NpsServer $server, Certificate $certificate, bool $tlsVerify = true): array
    {
        $steps = [];

        // 1. 推证书（不重启：ApplyCert 不再改 web_open_ssl，HTTP 仍可用）
        $this->certificateService->deploy($server, $certificate, 'native', false);
        $steps[] = '1. certificate deployed (no restart; TLS still disabled)';

        $api = $this->clientFactory->for($server);

        // 2. 开 web_open_ssl（写 conf，不热生效）
        $resp = $api->extConfigSet(['web_open_ssl' => 'true'], false);
        if (! $resp->ok) {
            throw new \RuntimeException('step 2 failed (ext/config): '.$resp->msg);
        }
        $steps[] = '2. web_open_ssl=true written to nps.conf';

        // 3. 联动重启
        $resp = $api->extRestart();
        if (! $resp->ok) {
            // 重启未触发：尝试关闭开关，避免下一次重启时自锁
            $rollback = $this->rollbackSsl($server, $server->api_url);
            throw new \RuntimeException(
                'step 3 failed (ext/restart): '.$resp->msg.'; rollback: '.($rollback ? 'ok' : 'failed'),
            );
        }
        $steps[] = '3. restart triggered (202)';

        // 4. HTTPS 探活（等待重启完成，指数退避）
        $httpsUrl = $this->toHttps($server->api_url);
        $healthy = $this->waitHealthy($httpsUrl, $tlsVerify);
        if (! $healthy['ok']) {
            // 自锁恢复：尝试通过 HTTPS 关闭 web_open_ssl 并恢复 HTTP 探活
            $rollback = $this->rollbackSsl($server, $httpsUrl);
            $this->alerts->raise(
                $server,
                'https_enable_failed',
                'critical',
                'HTTPS enable failed at health check: '.$healthy['error'].'; rollback: '.($rollback ? 'ok' : 'failed'),
                ['https_url' => $httpsUrl, 'steps' => $steps, 'rollback_ok' => $rollback],
            );
            throw new \RuntimeException(
                'step 4 failed (https health check): '.$healthy['error'].'; rollback: '.($rollback ? 'ok' : 'failed'),
            );
        }
        $steps[] = '4. https health check passed';

        // 5. 切换 api_url + tls_verify
        $server->forceFill([
            'api_url' => $httpsUrl,
            'tls_verify' => $tlsVerify,
        ])->save();
        $steps[] = '5. api_url switched to https, tls_verify='.var_export($tlsVerify, true);

        Log::info("HTTPS enabled for server {$server->name}", ['steps' => $steps]);

        return ['steps' => $steps, 'api_url' => $httpsUrl];
    }

    /**
     * 证书轮换（已启用 HTTPS 的服务器）：部署新证书 + 重启 + 指纹核验
     *（滚动重启由调用方逐台控制，本方法只处理单台）
     */
    public function rotate(NpsServer $server, Certificate $certificate): array
    {
        $this->certificateService->deploy($server, $certificate, 'native', true);

        // 等待重启 + HTTPS 恢复
        $healthy = $this->waitHealthy($server->api_url, (bool) $server->tls_verify);
        if (! $healthy['ok']) {
            throw new \RuntimeException('rotate: https health check failed: '.$healthy['error']);
        }

        // 指纹核验
        $verify = $this->certificateService->verifyFingerprint($server);
        if (! $verify['ok']) {
            throw new \RuntimeException('rotate: fingerprint verify failed: '.$verify['message']);
        }

        return ['rotated' => true, 'sha256' => $certificate->sha256, 'verified' => true];
    }

    // ------------------------------------------------------------------

    /**
     * 回滚 web_open_ssl=false 并确认 HTTP 探活恢复。
     * 回滚时允许跳过证书校验（目标只是恢复 HTTP 管理面）。
     */
    private function rollbackSsl(NpsServer $server, string $url): bool
    {
        try {
            $rollbackServer = clone $server;
            $rollbackServer->api_url = $url;
            $rollbackServer->tls_verify = false;
            $api = $this->clientFactory->for($rollbackServer);
            $resp = $api->extConfigSet(['web_open_ssl' => 'false'], false);
            if (! $resp->ok) {
                return false;
            }
            $restart = $api->extRestart();
            if (! $restart->ok) {
                return false;
            }
            $httpUrl = preg_replace('#^https://#i', 'http://', $url);

            return $this->waitHealthy($httpUrl, false)['ok'];
        } catch (\Throwable $e) {
            Log::warning('https enable rollback failed', [
                'server' => $server->name,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function toHttps(string $apiUrl): string
    {
        return preg_replace('#^http://#i', 'https://', $apiUrl);
    }

    /**
     * HTTPS 探活：/auth/gettime（免鉴权），指数退避最多 ~60s
     */
    private function waitHealthy(string $httpsUrl, bool $tlsVerify): array
    {
        $delays = [2, 3, 5, 8, 13, 21, 34]; // 秒，总计 ~86s
        foreach ($delays as $delay) {
            sleep($delay);
            try {
                $resp = Http::timeout(10)
                    ->withOptions(['verify' => $tlsVerify])
                    ->post(rtrim($httpsUrl, '/').'/auth/gettime');
                $body = $resp->json();
                if ($resp->successful() && isset($body['time'])) {
                    return ['ok' => true];
                }
            } catch (\Throwable $e) {
                // 继续退避
            }
        }

        return ['ok' => false, 'error' => 'https endpoint unreachable after ~86s'];
    }
}
