<?php

namespace App\Services\Warehouse;

use Aws\Credentials\Credentials;
use Aws\Signature\S3SignatureV4;
use GuzzleHttp\Client as Http;
use GuzzleHttp\Psr7\Request;
use RuntimeException;

/**
 * API de administracion de RustFS: usuarios, permisos y limites por bucket.
 * El API S3 estandar no cubre esto, asi que cada motor lo resuelve a su manera.
 */
class RustfsAdmin
{
    private array $cfg;

    public function __construct(string $engine = 'rustfs')
    {
        $this->cfg = config("warehouse.engines.$engine");
    }

    /** Crea (o reemplaza) un usuario que solo puede usar un bucket. */
    public function grantBucketUser(string $bucket, string $accessKey, string $secretKey): void
    {
        $policy = "cliente-$bucket";
        $this->call('PUT', 'add-canned-policy', ['name' => $policy], $this->bucketPolicy($bucket));
        $this->call('PUT', 'add-user', ['accessKey' => $accessKey], ['secretKey' => $secretKey, 'status' => 'enabled']);
        $this->call('PUT', 'set-user-or-group-policy', ['policyName' => $policy, 'userOrGroup' => $accessKey, 'isGroup' => 'false']);
    }

    public function setUserEnabled(string $accessKey, bool $enabled): void
    {
        $this->call('PUT', 'set-user-status', ['accessKey' => $accessKey, 'status' => $enabled ? 'enabled' : 'disabled']);
    }

    /** Si la llave ya no existe (motor reinstalado) no hay nada que hacer. */
    public function removeUser(string $accessKey): void
    {
        try {
            $this->call('DELETE', 'remove-user', ['accessKey' => $accessKey]);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }
    }

    public function setQuota(string $bucket, int $bytes): void
    {
        $this->call('PUT', "quota/$bucket", [], ['quota' => $bytes, 'quota_type' => 'HARD']);
    }

    /**
     * Leer, subir y borrar dentro de su bucket. A proposito NO incluye s3:DeleteObjectVersion ni cambios
     * de configuracion: aunque se filtre la llave de un proyecto, el historial de versiones queda a salvo.
     */
    private function bucketPolicy(string $bucket): array
    {
        return ['Version' => '2012-10-17', 'Statement' => [
            [
                'Effect' => 'Allow',
                'Action' => ['s3:ListBucket', 's3:ListBucketVersions', 's3:ListBucketMultipartUploads', 's3:GetBucketLocation', 's3:GetBucketVersioning'],
                'Resource' => ["arn:aws:s3:::$bucket"],
            ],
            [
                'Effect' => 'Allow',
                'Action' => ['s3:GetObject', 's3:GetObjectVersion', 's3:PutObject', 's3:DeleteObject', 's3:AbortMultipartUpload', 's3:ListMultipartUploadParts'],
                'Resource' => ["arn:aws:s3:::$bucket/*"],
            ],
        ]];
    }

    private function call(string $method, string $path, array $query = [], ?array $body = null): string
    {
        $url = rtrim($this->cfg['endpoint'], '/').'/rustfs/admin/v3/'.$path;
        if ($query) {
            $url .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $request = new Request($method, $url, ['Content-Type' => 'application/json'], $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES));
        $request = (new S3SignatureV4('s3', config('warehouse.region')))
            ->signRequest($request, new Credentials($this->cfg['key'], $this->cfg['secret']));

        $response = (new Http(['http_errors' => false, 'connect_timeout' => 5, 'timeout' => 30]))->send($request);
        if ($response->getStatusCode() >= 300) {
            // El cuerpo de la peticion lleva secretos: solo se informa la respuesta.
            throw new RuntimeException("RustFS rechazo $path ({$response->getStatusCode()}): ".mb_strimwidth((string) $response->getBody(), 0, 300, '...'), $response->getStatusCode());
        }

        return (string) $response->getBody();
    }
}
