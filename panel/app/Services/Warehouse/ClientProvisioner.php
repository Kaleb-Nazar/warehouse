<?php

namespace App\Services\Warehouse;

use App\Models\Client;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Alta y llaves de un cliente: bucket privado, versiones, limite de espacio y su propia llave. */
class ClientProvisioner
{
    /** @return array{client: Client, lifecycle: bool, credentials: ?array{key: string, secret: string}} */
    public function create(string $name, ?int $quotaGb = null, ?string $engine = null): array
    {
        $engine ??= config('warehouse.engine');
        $slug = Str::slug($name);
        // Los buckets S3 aceptan maximo 63 caracteres y no pueden terminar en guion.
        $bucket = rtrim(substr(config('warehouse.bucket_prefix').$slug, 0, 63), '-');

        if ($slug === '') {
            throw new InvalidArgumentException('El nombre necesita al menos una letra o un numero.');
        }
        if (Client::where('slug', $slug)->orWhere('bucket', $bucket)->exists()) {
            throw new InvalidArgumentException("Ya existe un cliente con ese nombre ($slug).");
        }

        $w = Warehouse::engine($engine);
        $w->provisionBucket($bucket);
        $rules = $w->applyVersionRules($bucket, config('warehouse.version_days'), config('warehouse.max_versions'));

        $client = Client::create([
            'name' => $name,
            'slug' => $slug,
            'engine' => $engine,
            'bucket' => $bucket,
            'quota_bytes' => ($quotaGb ?? config('warehouse.default_quota_gb')) * 1024 ** 3,
            'max_versions' => config('warehouse.max_versions'),
            'version_days' => config('warehouse.version_days'),
        ]);

        $credentials = null;
        if ($client->supportsKeys()) {
            $credentials = $this->rotateKey($client);
        }

        return ['client' => $client, 'lifecycle' => $rules, 'credentials' => $credentials];
    }

    /**
     * Genera una llave nueva y retira la anterior. El secreto se devuelve una sola vez y no se guarda:
     * si se pierde, se genera otra. Tambien vuelve a fijar el limite, para que baste con esto tras reinstalar el motor.
     *
     * @return array{key: string, secret: string}
     */
    public function rotateKey(Client $client): array
    {
        if (! $client->supportsKeys()) {
            throw new InvalidArgumentException("Las llaves por cliente solo estan disponibles en RustFS, no en {$client->engine}.");
        }

        $admin = $this->admin($client);
        $old = $client->access_key;
        $key = 'WH'.Str::upper(Str::random(18));
        $secret = Str::random(40);

        $this->applyQuota($client, $client->quota_bytes);
        $admin->grantBucketUser($client->bucket, $key, $secret);
        if ($client->isBlocked()) {
            $admin->setUserEnabled($key, false);
        }
        $client->update(['access_key' => $key]);
        if ($old) {
            $admin->removeUser($old);
        }

        return compact('key', 'secret');
    }

    /** Bloquear corta tambien la llave del cliente en el motor, no solo las subidas del panel. */
    public function setBlocked(Client $client, bool $blocked): void
    {
        if ($client->access_key) {
            $this->admin($client)->setUserEnabled($client->access_key, ! $blocked);
        }
        $client->update(['status' => $blocked ? 'blocked' : 'active']);
    }

    public function setQuota(Client $client, int $gb): void
    {
        $bytes = $gb * 1024 ** 3;
        if ($client->supportsKeys()) {
            $this->applyQuota($client, $bytes);
        }
        $client->update(['quota_bytes' => $bytes]);
    }

    /**
     * RustFS rechaza con 503 SlowDown la primera escritura despues de fijar un limite, mientras prepara su
     * contabilidad. Se provoca aqui (un archivo vacio que se quita enseguida, con los reintentos del SDK) para que no le
     * toque al primer archivo de un proyecto.
     */
    public function applyQuota(Client $client, int $bytes): void
    {
        $this->admin($client)->setQuota($client->bucket, $bytes);
        $w = $client->warehouse();
        $version = $w->put($client->bucket, '.preparar-limite', '');
        $w->s3()->deleteObject(['Bucket' => $client->bucket, 'Key' => '.preparar-limite', 'VersionId' => $version]);
    }

    /** Lineas .env que el proyecto del cliente necesita para conectarse. */
    public function envBlock(Client $client, array $credentials): string
    {
        return implode("\n", [
            'WAREHOUSE_ENDPOINT='.config("warehouse.engines.{$client->engine}.public_endpoint"),
            'WAREHOUSE_REGION='.config('warehouse.region'),
            'WAREHOUSE_BUCKET='.$client->bucket,
            'WAREHOUSE_KEY='.$credentials['key'],
            'WAREHOUSE_SECRET='.$credentials['secret'],
        ]);
    }

    private function admin(Client $client): RustfsAdmin
    {
        return new RustfsAdmin($client->engine);
    }
}
