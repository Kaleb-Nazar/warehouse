# Conectar un proyecto a la bodega

Vale para sofimex y para cualquier otro proyecto. Cada uno tiene su bucket, su llave y su límite, y no ve nada de los demás.

## 1. Dar de alta el proyecto

Desde el panel (**Dar de alta un cliente**) o por consola:

```powershell
php artisan warehouse:client-create "Nombre del proyecto" --quota=40
```

Al terminar muestra las cinco líneas para el `.env` del proyecto. **El secreto solo se muestra una vez**; si se pierde, se genera otra llave (la anterior deja de funcionar en ese momento):

```powershell
php artisan warehouse:client-key nombre-del-proyecto
```

La llave permite leer, subir y borrar dentro de su bucket. No permite borrar versiones, apagar el historial ni ver otros buckets: si se filtra, el historial sigue a salvo.

## 2. Proyecto Laravel

```powershell
composer require league/flysystem-aws-s3-v3
```

`.env`: las cinco líneas `WAREHOUSE_*` del paso 1. En `config/filesystems.php`, dentro de `disks`:

```php
'warehouse' => [
    'driver' => 's3',
    'key' => env('WAREHOUSE_KEY'),
    'secret' => env('WAREHOUSE_SECRET'),
    'region' => env('WAREHOUSE_REGION', 'us-east-1'),
    'bucket' => env('WAREHOUSE_BUCKET'),
    'endpoint' => env('WAREHOUSE_ENDPOINT'),
    'use_path_style_endpoint' => true,
    'throw' => true,
],
```

Uso:

```php
$disk = Storage::disk('warehouse');
$disk->putFileAs('contratos', $request->file('pdf'), 'contrato.pdf'); // si ya existía, crea otra versión
$url = $disk->temporaryUrl('contratos/contrato.pdf', now()->addMinutes(30));
$disk->delete('contratos/contrato.pdf');                             // recuperable desde el panel
```

Los buckets son privados: `Storage::url()` no sirve para mostrar archivos, siempre `temporaryUrl()`.

## 3. Cualquier otro lenguaje

Cualquier librería de S3 funciona con: el endpoint, la región `us-east-1`, la llave y **direcciones tipo ruta** (`path style`, `forcePathStyle: true`).

## 4. Pasar los archivos que ya existen

```powershell
php artisan warehouse:import nombre-del-proyecto C:\ruta\a\los\archivos --prefix=archivos --dry-run
php artisan warehouse:import nombre-del-proyecto C:\ruta\a\los\archivos --prefix=archivos
```

Comprueba cada archivo contra lo que guardó el motor. Se puede repetir las veces que haga falta: solo sube lo que falta o cambió. Nunca borra nada, ni en el origen ni en la bodega.
