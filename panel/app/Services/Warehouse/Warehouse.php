<?php

namespace App\Services\Warehouse;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use InvalidArgumentException;

/**
 * Envoltura delgada sobre el API S3 del motor (RustFS o SeaweedFS).
 * Todo lo que hace aqui es S3 estandar, asi que funciona igual con los dos motores.
 */
class Warehouse
{
    private S3Client $client;

    private S3Client $presigner;

    public function __construct(private string $engine)
    {
        $cfg = config("warehouse.engines.$engine");
        if (! $cfg) {
            throw new InvalidArgumentException("Motor desconocido: $engine");
        }

        $this->client = $this->makeClient($cfg['endpoint'], $cfg);
        // Las URLs prefirmadas se firman con la direccion publica (la que vera el navegador o el cliente).
        $this->presigner = $this->makeClient($cfg['public_endpoint'], $cfg);
    }

    public static function engine(?string $engine = null): self
    {
        return new self($engine ?? config('warehouse.engine'));
    }

    public function engineName(): string
    {
        return $this->engine;
    }

    public function s3(): S3Client
    {
        return $this->client;
    }

    private function makeClient(string $endpoint, array $cfg): S3Client
    {
        return new S3Client([
            'version' => 'latest',
            'region' => config('warehouse.region'),
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => true,
            'credentials' => ['key' => $cfg['key'], 'secret' => $cfg['secret']],
            // Los motores no implementan los checksums CRC nuevos del SDK en todos los casos.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'http' => ['connect_timeout' => 5, 'timeout' => 120],
        ]);
    }

    // ---------- Buckets ----------

    public function listBuckets(): array
    {
        return $this->client->listBuckets()['Buckets'] ?? [];
    }

    public function bucketExists(string $bucket): bool
    {
        return $this->client->doesBucketExistV2($bucket, false);
    }

    /** Crea el bucket (si no existe), activa versiones y CORS para subidas directas desde el navegador. */
    public function provisionBucket(string $bucket): void
    {
        if (! $this->bucketExists($bucket)) {
            $this->client->createBucket(['Bucket' => $bucket]);
        }
        $this->enableVersioning($bucket);
        $this->allowBrowserUploads($bucket);
    }

    public function enableVersioning(string $bucket): void
    {
        $this->client->putBucketVersioning([
            'Bucket' => $bucket,
            'VersioningConfiguration' => ['Status' => 'Enabled'],
        ]);
    }

    public function versioningStatus(string $bucket): string
    {
        return $this->client->getBucketVersioning(['Bucket' => $bucket])['Status'] ?? 'Off';
    }

    /** Regla de ciclo de vida: borra versiones viejas (no la actual) despues de N dias. */
    public function applyVersionRules(string $bucket, int $days, int $keepNewest): bool
    {
        try {
            $this->client->putBucketLifecycleConfiguration([
                'Bucket' => $bucket,
                'LifecycleConfiguration' => ['Rules' => [[
                    'ID' => 'versiones-viejas',
                    'Status' => 'Enabled',
                    'Filter' => ['Prefix' => ''],
                    'NoncurrentVersionExpiration' => [
                        'NoncurrentDays' => $days,
                        'NewerNoncurrentVersions' => $keepNewest,
                    ],
                ]]],
            ]);

            return true;
        } catch (S3Exception $e) {
            report($e);

            return false; // Algunos motores no soportan lifecycle; se registra en el panel.
        }
    }

    public function allowBrowserUploads(string $bucket, array $origins = ['*']): void
    {
        try {
            $this->client->putBucketCors([
                'Bucket' => $bucket,
                'CORSConfiguration' => ['CORSRules' => [[
                    'AllowedOrigins' => $origins,
                    'AllowedMethods' => ['GET', 'PUT', 'HEAD'],
                    'AllowedHeaders' => ['*'],
                    'ExposeHeaders' => ['ETag', 'x-amz-version-id'],
                    'MaxAgeSeconds' => 3600,
                ]]],
            ]);
        } catch (S3Exception $e) {
            report($e); // No todos los motores exponen CORS por bucket.
        }
    }

    // ---------- Objetos y versiones ----------

    /** Lista "carpetas" y archivos actuales bajo un prefijo. */
    public function browse(string $bucket, string $prefix = ''): array
    {
        $res = $this->client->listObjectsV2([
            'Bucket' => $bucket,
            'Prefix' => $prefix,
            'Delimiter' => '/',
            'MaxKeys' => 1000,
        ]);

        return [
            'folders' => array_map(fn ($p) => $p['Prefix'], $res['CommonPrefixes'] ?? []),
            'files' => $res['Contents'] ?? [],
        ];
    }

    /** Todas las versiones (y marcas de borrado) de una llave, de la mas nueva a la mas vieja. */
    public function versions(string $bucket, string $key): array
    {
        $res = $this->client->listObjectVersions(['Bucket' => $bucket, 'Prefix' => $key]);

        $items = [];
        foreach ($res['Versions'] ?? [] as $v) {
            if ($v['Key'] === $key) {
                $items[] = $v + ['IsDeleteMarker' => false];
            }
        }
        foreach ($res['DeleteMarkers'] ?? [] as $d) {
            if ($d['Key'] === $key) {
                $items[] = $d + ['IsDeleteMarker' => true, 'Size' => 0];
            }
        }
        usort($items, fn ($a, $b) => $b['LastModified'] <=> $a['LastModified']);

        return $items;
    }

    /** Restaurar = copiar la version vieja encima; queda como version nueva y no se pierde nada. */
    public function restoreVersion(string $bucket, string $key, string $versionId): string
    {
        $res = $this->client->copyObject([
            'Bucket' => $bucket,
            'Key' => $key,
            'CopySource' => $bucket.'/'.str_replace('%2F', '/', rawurlencode($key)).'?versionId='.rawurlencode($versionId),
            'MetadataDirective' => 'COPY',
        ]);

        return (string) ($res['VersionId'] ?? '');
    }

    public function put(string $bucket, string $key, $body, ?string $contentType = null): string
    {
        $args = ['Bucket' => $bucket, 'Key' => $key, 'Body' => $body];
        if ($contentType) {
            $args['ContentType'] = $contentType;
        }

        return (string) ($this->client->putObject($args)['VersionId'] ?? '');
    }

    public function get(string $bucket, string $key, ?string $versionId = null): string
    {
        $args = ['Bucket' => $bucket, 'Key' => $key];
        if ($versionId) {
            $args['VersionId'] = $versionId;
        }

        return (string) $this->client->getObject($args)['Body'];
    }

    public function delete(string $bucket, string $key): void
    {
        $this->client->deleteObject(['Bucket' => $bucket, 'Key' => $key]);
    }

    /** Espacio usado contando TODAS las versiones (lo que de verdad ocupa en disco). */
    public function usage(string $bucket): array
    {
        $bytes = 0;
        $objects = 0;
        $versions = 0;
        foreach ($this->client->getPaginator('ListObjectVersions', ['Bucket' => $bucket]) as $page) {
            foreach ($page['Versions'] ?? [] as $v) {
                $bytes += (int) $v['Size'];
                $versions++;
                if ($v['IsLatest']) {
                    $objects++;
                }
            }
        }

        return compact('bytes', 'objects', 'versions');
    }

    // ---------- Enlaces temporales ----------

    public function presignedGet(string $bucket, string $key, ?string $versionId = null, ?int $minutes = null, ?string $downloadName = null): string
    {
        $args = ['Bucket' => $bucket, 'Key' => $key];
        if ($versionId) {
            $args['VersionId'] = $versionId;
        }
        if ($downloadName) {
            $args['ResponseContentDisposition'] = 'attachment; filename="'.addcslashes($downloadName, '"\\').'"';
        }
        $cmd = $this->presigner->getCommand('GetObject', $args);

        return (string) $this->presigner->createPresignedRequest($cmd, '+'.($minutes ?? config('warehouse.presign_minutes')).' minutes')->getUri();
    }

    /** URL para que el navegador o el cliente suba directo al motor, sin pasar por PHP. */
    public function presignedPut(string $bucket, string $key, ?string $contentType = null, ?int $minutes = null): string
    {
        $args = ['Bucket' => $bucket, 'Key' => $key];
        if ($contentType) {
            $args['ContentType'] = $contentType;
        }
        $cmd = $this->presigner->getCommand('PutObject', $args);

        return (string) $this->presigner->createPresignedRequest($cmd, '+'.($minutes ?? config('warehouse.presign_minutes')).' minutes')->getUri();
    }
}
