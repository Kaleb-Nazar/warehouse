# Montaje en el servidor

Guía para el servidor de IONOS (Debian 10 + Plesk). El 2026-12-30 se montó en `warehouse.atomo-apps.com` y `archivos.atomo-apps.com` con la variante sin Docker (ver abajo). Reemplazar `tudominio.com`.

## Antes de empezar

- [ ] Instantánea (snapshot) del servidor en IONOS.
- [ ] DNS: `archivos.tudominio.com` (API) y `panel.tudominio.com` (panel) apuntando al servidor.
- [ ] Un lugar **fuera del servidor** para los respaldos, montado como carpeta (por ejemplo `/mnt/respaldo-warehouse`).
- [ ] Docker con el complemento `compose`. Debian 10 ya no tiene soporte: confirmar que todavía hay paquetes de Docker para esa versión antes de elegir fecha. Los datos de Docker van en `/var`, no en `/`.

## 1. Motor

```bash
mkdir -p /var/warehouse/data && chown 10001:10001 /var/warehouse/data
git clone <repositorio> /var/warehouse/app
cd /var/warehouse/app/infra
cp .env.example .env && chmod 600 .env
```

En `.env`: llaves de administrador nuevas (`openssl rand -hex 20`), `RUSTFS_DATA=/var/warehouse/data` y `RUSTFS_CORS_ALLOWED_ORIGINS=https://panel.tudominio.com`.

```bash
docker compose up -d
docker compose ps        # debe decir "healthy"
```

### Variante sin Docker (la que está en uso)

El servidor no tiene Docker. RustFS corre como binario `musl` con el usuario del sitio, sin root:

1. Crear una carpeta privada (`chmod 700`) fuera de la raíz web, con `data/`, `logs/` y `rustfs.env` (permisos 600).
2. Descargar `rustfs-linux-x86_64-musl-v1.0.7.zip` de los releases oficiales de RustFS, comprobar su SHA-256 y dejar el binario en `motor-1.0.7/`.
3. Copiar [infra/sin-docker/motor.sh](../infra/sin-docker/motor.sh) y agregarlo al cron, cada minuto.

El disco del servidor es mecánico: con 32 subidas a la vez se satura y RustFS responde 503. Con 8 trabaja bien.

## 2. API pública

1. En Plesk, crear el subdominio `archivos.tudominio.com` con certificado Let's Encrypt.
2. Pegar [infra/nginx/archivos.conf](../infra/nginx/archivos.conf) como dice su encabezado.
3. `https://archivos.tudominio.com/rustfs/admin/v3/list-users` debe responder **403**.

La consola de RustFS (puerto 9001) no se publica. Para verla: `ssh -L 9001:127.0.0.1:9001 usuario@servidor`.

## 3. Panel

Subdominio `panel.tudominio.com` en Plesk, PHP 8.2 o 8.3 (con `pdo_sqlite`), raíz en `panel/public`, y acceso limitado por IP o VPN.

```bash
cd /var/warehouse/app/panel
composer install --no-dev --optimize-autoloader
cp .env.example .env && chmod 600 .env
php artisan key:generate
touch database/database.sqlite && php artisan migrate --force
php artisan warehouse:admin-create tu@correo.com
```

Valores de `.env` que cambian respecto a local:

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=https://panel.tudominio.com
SESSION_SECURE_COOKIE=true
RUSTFS_ENDPOINT=http://127.0.0.1:9000
RUSTFS_PUBLIC_ENDPOINT=https://archivos.tudominio.com
RUSTFS_ACCESS_KEY=   # las mismas de infra/.env
RUSTFS_SECRET_KEY=
WAREHOUSE_BACKUP_PATH=/mnt/respaldo-warehouse
WAREHOUSE_DATA_PATH=/var/warehouse/data
WAREHOUSE_ALERT_EMAIL=tu@correo.com
MAIL_MAILER=smtp     # y el resto de MAIL_*, para que lleguen los avisos
```

Después, `php artisan config:cache`, y en las tareas programadas de Plesk, cada minuto y con el mismo usuario del panel:

```bash
php /var/warehouse/app/panel/artisan schedule:run
```

Eso ejecuta el respaldo (2:30 UTC) y la revisión diaria (8:00 UTC), que avisa por correo si falla el motor, el respaldo, el espacio en disco o el límite de un cliente.

## 4. Comprobar

```bash
php artisan warehouse:engine-test rustfs
php artisan warehouse:backup --verify
php artisan warehouse:check
```

Y desde el panel, subir un archivo de más de 100 MB: confirma que nginx y CORS dejan pasar las partes.

## Respaldos

| Qué | Comando |
|---|---|
| Respaldar ahora (solo baja lo nuevo) | `php artisan warehouse:backup` |
| Además releer todo el respaldo y confirmar que está intacto | `php artisan warehouse:backup --verify` |
| Ver fechas disponibles | `php artisan warehouse:restore cli-sofimex --list` |
| Ensayar una restauración sin tocar el original | `php artisan warehouse:restore cli-sofimex --to=ensayo-sofimex` |
| Restaurar de verdad (el bucket debe estar vacío) | `php artisan warehouse:restore cli-sofimex` |

- Un respaldo en el mismo servidor no protege si se pierde el servidor. Si la carpeta no está montada, el respaldo falla y avisa, en vez de escribir en el disco local.
- Se conservan 90 días de fotos (`WAREHOUSE_BACKUP_DAYS`).
- Restaurar conserva contenido, versiones, borrados y tipo de archivo. La fecha de modificación pasa a ser la de la restauración.

### Si se pierde el servidor completo

1. Montar motor y panel (pasos 1 a 3).
2. Copiar el `.sqlite` más reciente de `panel/` del respaldo a `panel/database/database.sqlite`.
3. `php artisan warehouse:restore cli-<cliente>` por cada cliente.
4. `php artisan warehouse:client-key <cliente>` por cada cliente: vuelve a fijar su límite y le da una llave nueva para su `.env`. Las llaves no se respaldan, a propósito.

## Actualizar RustFS

La versión está fijada en `docker-compose.yml`. Antes de cambiarla: respaldo con `--verify`, y correr `php artisan test` en local con la versión nueva.
