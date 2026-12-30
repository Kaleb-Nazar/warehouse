#!/bin/sh
# Mantiene RustFS corriendo sin Docker ni root (servidor con Plesk). Va en una carpeta privada, junto a:
#   rustfs.env (RUSTFS_ACCESS_KEY y RUSTFS_SECRET_KEY, permisos 600), data/, logs/ y motor-1.0.7/rustfs (binario musl)
# Cron cada minuto:  * * * * * /ruta/warehouse-datos/motor.sh    Si ya corre, no hace nada.
cd "$(dirname "$0")" || exit 1
umask 077
L=logs/rustfs.log
[ -f $L ] && [ $(stat -c %s $L) -gt 52428800 ] && : > $L
exec 9>motor.lock
flock -n 9 || exit 0
ulimit -n 65536
set -a
. ./rustfs.env
RUSTFS_VOLUMES=$PWD/data
RUSTFS_ADDRESS=127.0.0.1:9000
RUSTFS_CONSOLE_ENABLE=false
# Direccion del panel, para que el navegador pueda subir directo
RUSTFS_CORS_ALLOWED_ORIGINS=https://warehouse.atomo-apps.com
set +a
setsid nohup ./motor-1.0.7/rustfs >> $L 2>&1 < /dev/null &
