# Warehouse

Bodega de archivos propia, compatible con S3, con historial de versiones. Ver el plan en [docs/01-planeacion.md](docs/01-planeacion.md) y las decisiones tomadas al arrancar en [docs/02-decisiones.md](docs/02-decisiones.md).

## Estructura

| Carpeta | Qué es |
|---|---|
| `infra/` | `docker-compose.yml` con el motor (**RustFS**; SeaweedFS como alternativa apagada) y la configuración de nginx para el servidor. |
| `panel/` | App **Laravel 12**: panel interno, alta de clientes y pruebas de los motores. |
| `docs/` | Planeación, [decisiones](docs/02-decisiones.md), [cómo conectar un proyecto](docs/03-conectar-un-proyecto.md) y [montaje en el servidor](docs/04-montaje-en-servidor.md). |

## Correrlo en local (Windows + XAMPP + Docker Desktop)

1. Arrancar Docker Desktop.
2. Motor:
   ```powershell
   cd infra
   copy .env.example .env            # y cambiar las llaves
   docker compose up -d
   ```
   - RustFS: API `http://127.0.0.1:9000`, consola `http://127.0.0.1:9001`
   - SeaweedFS (opcional): copiar `seaweedfs\s3.example.json` a `seaweedfs\s3.json`, cambiar las llaves y `docker compose --profile seaweedfs up -d`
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
| `php artisan warehouse:client-create "Nombre" --quota=40` | Alta de cliente: bucket, límite y llave. |
| `php artisan warehouse:client-key cliente` | Llave nueva; la anterior deja de funcionar. |
| `php artisan warehouse:import cliente C:\carpeta --prefix=archivos` | Copia una carpeta, verificada. Se puede repetir. |
| `php artisan warehouse:backup [--verify]` | Respaldo incremental en `WAREHOUSE_BACKUP_PATH`. |
| `php artisan warehouse:restore bucket [--to=otro]` | Reconstruye un bucket desde el respaldo. |
| `php artisan warehouse:check` | Revisa motor, disco, respaldo y límites. |
| `php artisan warehouse:engine-test rustfs` | Prueba rápida del motor de punta a punta. |
| `php artisan warehouse:admin-create correo` | Usuario del panel interno. |
| `php artisan test` | Pruebas automáticas; usan el RustFS local y limpian lo que crean. |
