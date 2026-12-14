<?php

namespace App\Services\Warehouse;

use App\Models\Client;
use Illuminate\Support\Str;

/** Alta de un cliente: bucket privado, versiones, regla de versiones viejas y registro en la base. */
class ClientProvisioner
{
    public function create(string $name, ?int $quotaGb = null, ?string $engine = null): array
    {
        $engine ??= config('warehouse.engine');
        $slug = Str::slug($name);
        $bucket = Str::limit(config('warehouse.bucket_prefix').$slug, 63, '');

        $w = Warehouse::engine($engine);
        $w->provisionBucket($bucket);
        $rules = $w->applyVersionRules($bucket, config('warehouse.version_days'), config('warehouse.max_versions'));

        $client = Client::updateOrCreate(['slug' => $slug], [
            'name' => $name,
            'engine' => $engine,
            'bucket' => $bucket,
            'quota_bytes' => ($quotaGb ?? config('warehouse.default_quota_gb')) * 1024 ** 3,
            'max_versions' => config('warehouse.max_versions'),
            'version_days' => config('warehouse.version_days'),
        ]);

        return ['client' => $client, 'lifecycle' => $rules];
    }
}
