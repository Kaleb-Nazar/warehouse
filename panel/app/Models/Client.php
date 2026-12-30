<?php

namespace App\Models;

use App\Services\Warehouse\Warehouse;
use Illuminate\Database\Eloquent\Model;

class Client extends Model
{
    protected $fillable = [
        'name', 'slug', 'engine', 'bucket', 'quota_bytes', 'max_versions',
        'version_days', 'web_previews', 'status', 'access_key', 'used_bytes', 'usage_checked_at',
    ];

    protected function casts(): array
    {
        return [
            'web_previews' => 'boolean',
            'usage_checked_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function warehouse(): Warehouse
    {
        return Warehouse::engine($this->engine);
    }

    public function isBlocked(): bool
    {
        return $this->status === 'blocked';
    }

    /** Solo RustFS tiene API de administracion implementada (llaves y limites en el motor). */
    public function supportsKeys(): bool
    {
        return $this->engine === 'rustfs';
    }

    public function usagePercent(): float
    {
        return $this->quota_bytes > 0 ? round($this->used_bytes * 100 / $this->quota_bytes, 1) : 0;
    }

    public function refreshUsage(): void
    {
        $u = $this->warehouse()->usage($this->bucket);
        $this->forceFill(['used_bytes' => $u['bytes'], 'usage_checked_at' => now()])->save();
    }
}
