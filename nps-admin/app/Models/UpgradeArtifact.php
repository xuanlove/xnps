<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * 升级制品（DESIGN.md §9.2 自建发布流水线）
 */
class UpgradeArtifact extends Model
{
    protected $table = 'upgrade_artifacts';

    protected $fillable = [
        'version', 'channel', 'sha256', 'filename',
        'size_bytes', 'compatible_core_version', 'notes', 'download_token',
        'download_token_expires_at',
    ];

    protected $casts = [
        'size_bytes' => 'integer',
        'download_token_expires_at' => 'datetime',
    ];

    protected $hidden = ['download_token'];

    public function runs(): HasMany
    {
        return $this->hasMany(UpgradeRun::class, 'artifact_id');
    }

    public function absolutePath(): string
    {
        return Storage::disk('local')->path($this->filename);
    }

    public function downloadUrl(): string
    {
        // 路径参数形式，与路由 /api/artifacts/{id}/download/{token} 一致；
        // 优先使用 nps 侧可达的独立基址（M12），否则回退 APP_URL
        $base = (string) config('nps.artifact_download_base_url');
        if ($base === '') {
            $base = (string) config('app.url');
        }

        return rtrim($base, '/')."/api/artifacts/{$this->id}/download/{$this->download_token}";
    }
}
