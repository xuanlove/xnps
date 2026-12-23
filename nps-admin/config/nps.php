<?php

// nps-admin 集中管理平台配置（DESIGN.md §6 三层同步 / §12 Laravel 技术设计）

return [

    // ---- NpsApiClient ----

    // 单次 HTTP 超时（秒）
    'http_timeout' => 15,

    // 失败重试次数（指数退避）
    'http_retries' => 2,

    // 敏感操作（写证书/配置/升级/重启）是否强制 HTTPS（AUDIT M1 / M11）
    // 默认 true（失败关闭）；本地明文 HTTP 调试需显式 NPS_REQUIRE_HTTPS=false
    'require_https' => env('NPS_REQUIRE_HTTPS', true),

    // ---- 三层同步（DESIGN.md §6.1）----
    // 调度频率固定在 routes/console.php（10s/30s/5min/6h），由常驻
    // `php artisan schedule:work` 驱动；Job 均为一次性且 ShouldBeUnique。

    // /ext/flow 分片总数（M5：每 5min 采集全部 shard，保证单 client 5min 采样一次）
    'flow_shards' => 16,

    // flow 采集间隔（秒，调度周期）
    'flow_interval' => 300,

    // /ext/list 对账分页大小
    'reconcile_page_size' => 500,

    // 远端为空时是否清空本地镜像（保护开关，防 API 异常返回空导致误删）
    'reconcile_delete_on_empty' => true,

    // 镜像批量 upsert 每批行数
    'upsert_chunk' => 1000,

    // 升级制品下载 token 有效天数（AUDIT L1）
    'artifact_token_days' => 7,

    // nps 出方向下载制品使用的基址（M12；必须 HTTPS 且 nps 容器/主机可达；空=回退 APP_URL）
    'artifact_download_base_url' => env('NPS_ARTIFACT_BASE_URL', ''),

    // 升级编排（制品签名/单 run 上限）
    'upgrade' => [
        // 与 nps.conf upgrade_sign_key 相同的 HMAC 密钥；空=禁用升级（失败关闭）
        'sign_key' => env('NPS_UPGRADE_SIGN_KEY', ''),
        // 与队列 worker --timeout 对齐，超过则拒绝启动 run
        'max_timeout_seconds' => (int) env('NPS_UPGRADE_MAX_TIMEOUT', 7200),
    ],

    // ---- 端口池 ----

    // 端口分配预占锁定时长（秒）：超时未确认自动释放
    'port_hold_ttl' => 120,

    // ---- 审计 ----

    // 是否记录全部 API 调用（含读）到 nps_api_logs；写操作始终记录
    'audit_reads' => false,

    // 审计日志保留天数
    'audit_retention_days' => 90,

    // ---- P2 自助门户（DESIGN.md §8）----

    // 注册后自动订阅的默认套餐 id（0 = 不自动订阅）
    'default_plan_id' => 1,

    // 注册赠送余额（分）
    'welcome_credit_cents' => 0,

    // 门户展示给用户的 npc 连接主机（为空时回退到 server.api_url 主机名，M7）
    'public_bridge_host' => env('NPS_PUBLIC_BRIDGE_HOST', ''),

    // 门户 npc 安装命令/地址（不再硬编码第三方域名，M7）
    'npc_install_url' => env('NPS_NPC_INSTALL_URL', 'https://github.com/xuanlove/xnps/releases'),

    // 审批单过期时间（小时）：submitted 超时未审批自动 expired
    'approval_expire_hours' => 72,

    // 自动审批规则（DESIGN.md §8.1，规则集由运营定义）
    'auto_approve' => [
        'enabled' => true,
        'require_active_subscription' => true,  // 有有效套餐
        'require_no_unpaid_bills' => true,       // 无未付账单
        'max_tunnels_within_plan' => true,       // 套餐内隧道数未超
    ],

    // 月度配额超额动作（DESIGN.md §8.3）：
    //   throttle —— 调低 rate_limit 至套餐限速值
    //   disable  —— changestatus=0 踢下线
    //   bill     —— 仅记账，月末结算超额费
    'quota_action' => 'throttle',

    // 超额流量单价（分 / GB）
    'overage_price_cents_per_gb' => 50,

    // 月度结算日（每月 1 号 00:05 由 scheduler 触发）
    'settle_day' => '1',

    // ---- 证书子系统（DESIGN.md §7，阶段 3）----

    'cert' => [
        // 到期前 N 天进入续期窗口（告警 + 自动续触发）
        'renew_days' => 30,
    ],

    // ACME 来源（生产启用：mode=certd 走 certd 签发流水线；builtin 使用
    // 内置 ACME（nps 侧 HTTP-01）；空=仅人工上传）
    'acme' => [
        'mode' => env('NPS_ACME_MODE', ''),
        'email' => env('NPS_ACME_EMAIL', ''),
        // 空=Let's Encrypt 生产目录；可选 staging 目录
        'directory_url' => env('NPS_ACME_DIRECTORY_URL', ''),
        'certd_url' => env('NPS_ACME_CERTD_URL', ''),
        'certd_token' => env('NPS_ACME_CERTD_TOKEN', ''),
    ],

    // certd 部署通道（空=未配置，自动回退 native 直推）
    'certd' => [
        'deploy_trigger_url' => env('NPS_CERTD_DEPLOY_URL', ''),
        'token' => env('NPS_CERTD_TOKEN', ''),
    ],

    // ---- 可观测性（I3）----

    // /metrics 需要 Bearer token（空=公开；生产建议设置并限制来源）
    'metrics_token' => env('NPS_METRICS_TOKEN', ''),

    // /metrics 中 API 错误率统计窗口（分钟）
    'metrics_api_window_minutes' => 15,

    // 队列积压统计的队列名（与 Supervisor worker 一致）
    'queues' => ['nps-sync', 'nps-provision', 'nps-upgrade', 'default'],

    // 慢查询日志阈值（毫秒，0=关闭）
    'slow_query_ms' => (int) env('NPS_SLOW_QUERY_MS', 0),

    // ---- 监控告警（阶段 3 / I3）----

    'monitor' => [
        // 采样频率固定在 routes/console.php（每 30s），由 schedule:work 驱动
        // 指标保留天数
        'metrics_retention_days' => 7,

        // 告警阈值
        'alerts' => [
            'cpu_percent' => 90,
            'mem_percent' => 90,
            'disk_percent' => 90,
            'sync_lag_minutes' => 5,
        ],

        // 同 server+type 去抖窗口（分钟，未解决告警不重复）
        'alert_debounce_minutes' => (int) env('NPS_ALERT_DEBOUNCE_MINUTES', 60),

        // 可选 webhook 通知（空=仅落库+日志）；投递经 SendAlertWebhook 指数退避重试
        'webhook_url' => env('NPS_ALERT_WEBHOOK_URL', ''),
    ],
];
