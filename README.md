# Warehouse

Bodega de archivos propia, compatible con S3, con historial de versiones. Ver el plan en [docs/01-planeacion.md](docs/01-planeacion.md) y las decisiones tomadas al arrancar en [docs/02-decisiones.md](docs/02-decisiones.md).

## Estructura

| Carpeta | Qué es |
|---|---|
| `infra/` | `docker-compose.yml` con los dos motores candidatos: **RustFS** y **SeaweedFS**. |
| `panel/` | App **Laravel 12**: panel interno, alta de clientes y pruebas de los motores. |
| `docs/` | Planeación y decisiones. |

## Correrlo en local (Windows + XAMPP + Docker Desktop)

1. Arrancar Docker Desktop.
2. Motores:
   ```powershell
   cd infra
   copy .env.example .env            # y cambiar las llaves
   copy seaweedfs\s3.example.json seaweedfs\s3.json   # y cambiar las llaves
   docker compose up -d
   ```
   - RustFS: API `http://127.0.0.1:9000`, consola `http://127.0.0.1:9001`
   - SeaweedFS: API `http://127.0.0.1:8333`, explorador del filer `http://127.0.0.1:8888`
3. Laravel:
   ```powershell
   cd panel
   composer install
   copy .env.example .env            # poner las mismas llaves que en infra
   php artisan key:generate
   php artisan migrate
   php artisan warehouse:admin-create tu@correo.com   # imprime la contraseña
   php artisan serve
   ```
   Panel en `http://127.0.0.1:8000`.

## Comandos útiles

| Comando | Para qué |
|---|---|
| `php artisan warehouse:engine-test` | Prueba de punta a punta en los dos motores: versiones, restaurar, borrar y recuperar, enlaces temporales de subida y descarga, archivo binario intacto, regla de versiones viejas, espacio usado. |
| `php artisan warehouse:engine-test rustfs --keep` | Lo mismo en un solo motor, dejando el bucket de prueba. |
| `php artisan warehouse:client-create "Nombre" --quota=40 --engine=rustfs` | Alta de cliente: bucket privado, versiones y regla de versiones viejas. |
| `php artisan warehouse:admin-create correo` | Usuario del panel interno. |

## Cómo se usa desde otro proyecto Laravel

```php
// config/filesystems.php -> disco 'warehouse' (ya incluido en panel/ como ejemplo)
Storage::disk('warehouse')->put('docs/contrato.pdf', $contenido);       // crea una versión nueva si ya existía
$url = Storage::disk('warehouse')->temporaryUrl('docs/contrato.pdf', now()->addMinutes(30));
```

Para archivos grandes, el servidor pide una URL prefirmada de subida (`App\Services\Warehouse\Warehouse::presignedPut`) y el navegador sube directo al motor, sin pasar por los límites de PHP.
