<?php

/*
| Configuracion de la bodega (Warehouse).
| Los motores hablan S3, asi que ambos se configuran igual; solo cambia la direccion y las llaves.
*/

return [

    // Motor activo: rustfs | seaweedfs
    'engine' => env('WAREHOUSE_ENGINE', 'rustfs'),

    'region' => env('WAREHOUSE_REGION', 'us-east-1'),

    // Duracion de los enlaces temporales (subida y descarga)
    'presign_minutes' => (int) env('WAREHOUSE_PRESIGN_MINUTES', 30),

    // Limite de espacio por defecto para un cliente nuevo
    'default_quota_gb' => (int) env('WAREHOUSE_DEFAULT_QUOTA_GB', 15),

    // Reglas de versiones (decision pendiente #2; valores de la recomendacion)
    'max_versions' => (int) env('WAREHOUSE_MAX_VERSIONS', 10),
    'version_days' => (int) env('WAREHOUSE_VERSION_DAYS', 90),

    // Prefijo para nombres de bucket de clientes
    'bucket_prefix' => env('WAREHOUSE_BUCKET_PREFIX', 'cli-'),

    'engines' => [
        'rustfs' => [
            'endpoint' => env('RUSTFS_ENDPOINT', 'http://127.0.0.1:9000'),
            // Direccion que ve el navegador (en produccion, el subdominio publico con HTTPS)
            'public_endpoint' => env('RUSTFS_PUBLIC_ENDPOINT', env('RUSTFS_ENDPOINT', 'http://127.0.0.1:9000')),
            'key' => env('RUSTFS_ACCESS_KEY'),
            'secret' => env('RUSTFS_SECRET_KEY'),
            'console' => env('RUSTFS_CONSOLE_URL', 'http://127.0.0.1:9001'),
        ],
        'seaweedfs' => [
            'endpoint' => env('SEAWEEDFS_ENDPOINT', 'http://127.0.0.1:8333'),
            'public_endpoint' => env('SEAWEEDFS_PUBLIC_ENDPOINT', env('SEAWEEDFS_ENDPOINT', 'http://127.0.0.1:8333')),
            'key' => env('SEAWEEDFS_ACCESS_KEY'),
            'secret' => env('SEAWEEDFS_SECRET_KEY'),
            'console' => env('SEAWEEDFS_CONSOLE_URL', 'http://127.0.0.1:8888'),
        ],
    ],
];
