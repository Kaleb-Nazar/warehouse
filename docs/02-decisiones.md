# Warehouse: decisiones

## Estado al 30 de diciembre de 2026

Funciona completo en local. Falta montarlo en el servidor: ver [04-montaje-en-servidor.md](04-montaje-en-servidor.md).

| Tema | Decisión | Por qué |
|---|---|---|
| Motor | **RustFS 1.0.7 en modo un disco**. SeaweedFS queda apagado como alternativa (`--profile seaweedfs`). **[Decker]** se puede cambiar. | El servidor tiene RAID 1, que se ve como un solo disco. RustFS trae API para llaves y límites. |
| Llaves | Una por cliente, limitada a su bucket. El secreto se muestra una vez y no se guarda. | Si se filtra, no permite borrar versiones ni ver a otros clientes. |
| Límite de espacio | Lo aplica el motor, contando versiones, también en subidas por partes. | Antes solo lo revisaba el panel. |
| Subidas desde el panel | Arriba de 16 MB, por partes, con reintentos; se retoman aunque se cierre la página. | Un corte ya no obliga a empezar de cero. |
| Respaldos | Incrementales, propios (`warehouse:backup`), con versiones y verificación de cada archivo. | No se deben copiar los archivos internos de RustFS mientras corre. |
| Base del panel | SQLite también en producción, incluida en el respaldo. **[Decker]** | Es un panel interno con pocos usuarios; PostgreSQL no aporta nada todavía. |

### Ensayo de carga (local, Docker Desktop en Windows)

7,111 archivos generados, 24.16 GB: uno de 5 GB, diez de 500 MB, cien de 50 MB y 7,000 de hasta 7 MB, con acentos, eñes y espacios en los nombres.

| Paso | Tiempo | Resultado |
|---|---|---|
| Importar y verificar | 9 min 44 s (42 MB/s) | 7,111 bien, 0 errores |
| Repetir la importación | 1 min 17 s | 0 por subir |
| Respaldo completo | 6 min 11 s | 7,111 versiones |
| Segundo respaldo | 2 s | 0 nuevas |
| Borrar el bucket y restaurarlo | 10 min 14 s | 7,111 versiones, idénticas al origen |

RustFS llegó a usar 2.8 GB de RAM.

### Comportamientos de RustFS que conviene conocer

- La primera escritura después de fijar un límite responde `503 SlowDown`. El alta ya la provoca para que no le toque a un proyecto. Bajo mucha carga también responde 503; los SDK de S3 reintentan solos.
- La regla de versiones conserva siempre las 10 anteriores más recientes; las demás se borran a los 90 días. O sea, se cumplen las dos condiciones, no una u otra.

### Sin comprobar todavía

- Que RustFS **ejecute** la regla de versiones viejas (la acepta, pero hay que esperar días para verla actuar). Mientras tanto, el espacio usado se ve en el panel.
- La configuración de nginx y Plesk: está escrita según la documentación de RustFS, pero no se ha probado con nginx.
- Velocidad y consumo en el servidor real.
- Copias ligeras WebP (decisión #9): sin hacer.

---

# Arranque (10 de diciembre de 2026)

Lo de abajo es el registro original; donde no coincida, vale lo de arriba.

Decisiones tomadas al montar el proyecto en local.

## Lo que se montó

| Pieza | Decisión | Por qué |
|---|---|---|
| Estructura | Un solo repositorio con `infra/` (Docker), `panel/` (Laravel) y `docs/`. | Todo el proyecto en un lugar; el panel y la infraestructura cambian juntos. |
| Laravel | **Laravel 12** sobre PHP 8.2. | Corre igual en tu XAMPP (PHP 8.2.12) y en el servidor (PHP 8.2/8.3). Laravel 13 pide PHP 8.3. |
| Motores | **RustFS 1.0.7** y **SeaweedFS 4.57**, lado a lado en `infra/docker-compose.yml`, versiones fijadas. | El plan pide probar los dos antes de elegir. Ambos se usan por la misma API S3, así que Laravel no cambia al elegir. |
| Base de datos del panel | **SQLite** en local. | Cero instalación. **[Decker]** En producción: PostgreSQL (MariaDB 10.3 del servidor ya no tiene soporte) o un contenedor propio. |
| Subidas | **URL prefirmada de subida**: el navegador sube directo al motor. | Evita los límites de subida bajos de PHP en el servidor y no carga PHP con archivos grandes. Probado con ambos motores. |
| Restaurar versión | Copiar la versión vieja encima, así queda como versión nueva. | Nunca se pierde nada; es lo que hace la consola de AWS. |
| Borrar | Borrado "suave" (marca de borrado). Las versiones siguen ahí y se pueden recuperar. | Protege contra borrados por error. |
| Reglas de versiones | Últimas 10 versiones y borrar versiones viejas a los 90 días, con una regla de ciclo de vida en el motor. | Es la recomendación del plan (#2). Los dos motores aceptan la regla; **falta comprobar que de verdad la ejecutan** (necesita días de espera o un reloj adelantado). |
| Límite por cliente | 15 GB por defecto, 40 GB para el piloto. Por ahora lo controla **el panel** antes de dar la URL de subida. | Ningún motor aplica cuotas por bucket con la API S3 estándar. **[Decker]** Ver pendientes. |
| Enlaces temporales | 30 minutos por defecto (`WAREHOUSE_PRESIGN_MINUTES`). | Dentro del rango recomendado (#8). |
| Panel interno | Panel propio en Laravel con usuario y contraseña: clientes, explorador de carpetas, versiones, ver/descargar cualquier versión, restaurar, borrar, subir, espacio usado, bloquear. | La consola de RustFS (puerto 9001) y el filer de SeaweedFS (8888) sirven para administrar, pero no conocen "clientes" ni límites. |
| Nombres de bucket | `cli-<nombre-del-cliente>` | Fácil de identificar y separar de buckets internos. |

## Resultado de la prueba de motores

`php artisan warehouse:engine-test` en local (Docker Desktop, Windows):

| Prueba | RustFS 1.0.7 | SeaweedFS 4.57 |
|---|---|---|
| Crear bucket y activar versiones | OK | OK |
| Subir dos veces el mismo nombre → 2 versiones | OK | OK |
| Descargar una versión vieja | OK | OK |
| Restaurar versión | OK | OK |
| Borrar y recuperar | OK | OK |
| URL prefirmada de descarga (con versión) | OK | OK |
| URL prefirmada de subida (navegador, con CORS) | OK | OK |
| Archivo binario de 5 MB idéntico (SHA-256) | OK | OK |
| Regla de versiones viejas aceptada | OK | OK |

Los dos cumplen lo básico. La diferencia está en lo que viene abajo.

## Hallazgos importantes

1. **RustFS y el RAID 1.** Para versionar, la documentación de RustFS pide modo *erasure coding* con al menos 4 discos distintos. RustFS 1.0.7 se niega a arrancar si los 4 volúmenes están en el mismo disco, salvo con `RUSTFS_UNSAFE_BYPASS_DISK_CHECK=true` (lo que usamos en local). El servidor tiene RAID 1, que el sistema ve como **un solo disco**. Ver "Prueba de RustFS con un disco" abajo.
2. **Llaves por cliente.** La API S3 no crea usuarios. RustFS tiene una API de administración tipo MinIO (usuarios + políticas por bucket); SeaweedFS usa un archivo de identidades (`s3.json`) o su API IAM. Se implementa cuando se elija el motor.
3. **Cuotas.** El límite hoy lo aplica el panel. Un cliente que sube directo con sus llaves por la API se lo saltaría. Opciones: cuotas de bucket del motor (RustFS tiene cuota por bucket en su API admin; SeaweedFS tiene `s3.bucket.quota` en `weed shell`) o un proceso que mida y bloquee al pasarse.
4. **Docker en Windows.** Docker Desktop estaba instalado pero apagado; lo arranqué yo.

## Prueba de RustFS con un disco

Levanté un RustFS 1.0.7 aparte con **un solo volumen** (`RUSTFS_VOLUMES=/data`, sin bandera insegura) y probé versiones: se activan, dos subidas del mismo nombre dan 2 versiones y la versión vieja se descarga bien. O sea, **en 1.0.7 el versionado sí funciona en modo de un disco**, al contrario de lo que dice su documentación de características. Para producción con RAID 1 la opción limpia es RustFS en modo un disco (sin erasure coding, el RAID ya protege contra fallo de disco). Conviene repetir la prueba con los archivos reales del piloto antes de decidir.

## Pendientes para Decker

- **[Decker]** Elegir motor después de probar con los archivos reales del piloto. Mi inclinación: **RustFS en modo un disco**, por la consola incluida y la API de administración tipo MinIO para llaves y cuotas; SeaweedFS queda como alternativa sólida y más ligera.
- **[Decker]** Base de datos del panel en producción: PostgreSQL recomendado.
- **[Decker]** Llaves por cliente y cuotas: se hacen con la API del motor elegido.
- Probar con los 25 GB del piloto (rclone) y medir tiempos y consumo.
- Copias ligeras WebP de imágenes (decisión #9, apagado por defecto; ya hay campo `web_previews` por cliente).
