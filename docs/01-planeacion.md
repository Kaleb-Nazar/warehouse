# Warehouse: planeación del proyecto

Almacenamiento de archivos propio, al estilo de AWS S3, que corre en nuestro servidor y sirve a varios clientes por API.

Última actualización: 4 de diciembre de 2026.

---

## 1. Objetivo

- Que cada cliente tenga su propio espacio para guardar archivos de cualquier tipo, con historial de versiones.
- Que todo corra en nuestro servidor, **sin pagar a Amazon** ni a otro proveedor de almacenamiento.
- Que los clientes se conecten **solo por API**, desde cualquier lenguaje.
- Que haya un **panel web interno** para nosotros y nuestros empleados.
- Sacar de Git los archivos pesados de los proyectos, para que clonar un repositorio no baje gigas de datos.

## 2. La idea en palabras simples

El servidor es una **bodega**. Un programa (el *motor*) es el encargado: recibe las cajas (archivos), las guarda y las devuelve cuando alguien las pide con su llave. Si alguien sube una caja con el mismo nombre, guarda también la anterior, y así tenemos versiones.

No programamos el motor desde cero. Usamos uno gratuito y de código abierto que entiende el "idioma" de S3. Gracias a eso, cualquier librería o herramienta que funcione con S3 (Laravel, SDKs de AWS, rclone, Cyberduck) funciona con nuestra bodega solo cambiando la dirección.

---

## 3. Lo que ya está decidido

### Infraestructura

| Tema | Decisión |
|---|---|
| Dónde corre | Nuestro servidor dedicado en IONOS. Nada en AWS. |
| Sistema | Debian 10.13 con Plesk y nginx. **No se actualiza por ahora.** |
| Cómo se instala | Con **Docker**, para no depender de lo viejo que es Debian 10 ni tocar los sitios que ya existen. |
| Dónde se guardan los datos | En `/var` (767 GB en total, ~291 GB libres). **No** en `/` (solo 28 GB). |
| Acceso al servidor | Por la terminal SSH que trae Plesk. |
| Entrada pública | nginx (manejado por Plesk) recibe las peticiones con HTTPS y las pasa al motor. |

**Datos del servidor**

- CPU: AMD Ryzen 5 PRO 3600 (6 núcleos / 12 hilos)
- RAM: 32 GB
- Discos: 2 × 931 GB en **RAID 1** (espejo). Protege si un disco se rompe, pero **no es una copia de seguridad**.
- Kernel 4.19, compatible con Docker. Docker aún **no** está instalado.

### Motor de almacenamiento

- Usaremos un motor ya hecho, compatible con S3, gratuito y de código abierto.
- Candidatos: **SeaweedFS** y **RustFS**.
- Descartados: **MinIO** (su edición gratuita ya no se mantiene) y **Garage** (no tiene versionado).

### Clientes

- Cada cliente tiene su propio bucket (o buckets), sus propias llaves de acceso y permisos que **solo** le dejan ver lo suyo.
- Cada cliente tiene un **límite de espacio**.
- Los clientes usan **solo la API**. No entran al panel web.
- Dar de alta un cliente nuevo debe hacerse con un solo script, que le entrega sus credenciales.
- Tamaño típico: hasta 10 GB por cliente. El más grande usa unos 25 GB.

### Panel web interno

- Solo para nosotros y nuestros empleados.
- Sirve para ver clientes y buckets, explorar archivos y versiones, restaurar versiones, ver el espacio usado, y dar de alta o bloquear clientes.
- Protegido con usuario y contraseña. De preferencia, accesible solo desde nuestra red o una VPN.
- Primero revisamos si la consola del motor ya cubre esto. Si no, hacemos un panel propio.

### Archivos y compresión

- **Compresión sin pérdida** en todo (por ejemplo zstd): el archivo sale idéntico a como entró.
- **Nunca** se modifica el archivo original de un cliente: ni calidad ni metadatos.
- Para **imágenes que se muestran en una página web**, se genera una **copia ligera** (por ejemplo WebP) solo para mostrarla. El original queda intacto.
- Nota: Word, Excel y PowerPoint modernos, PDFs e imágenes ya vienen comprimidos, así que el ahorro en ellos será pequeño.

### Acceso a los archivos desde las páginas

- Los archivos de clientes viven en buckets **privados**.
- Para mostrar un archivo, la aplicación pide al motor un **enlace temporal** (*presigned URL*) que caduca después de un rato.
- Las pocas imágenes que hacen "funcionar" una página (logos, íconos, fondos) se quedan en el repositorio del proyecto, junto al código.

### Primer cliente (piloto)

- Es el cliente de ~25 GB, con imágenes, PDFs, Word, PowerPoint, Excel, etc.
- Hoy sus archivos están **dentro del repositorio Git** del proyecto, por eso cada clon baja los 25 GB.
- El proyecto está en **Laravel**, aunque la bodega debe servir a cualquier lenguaje por API.
- Se creará un **repositorio nuevo y limpio**, solo con código. No se reescribe la historia del viejo.
- El repositorio viejo **no se borra** hasta verificar que todo está a salvo en la bodega.
- El `.gitignore` del repositorio nuevo debe excluir la carpeta de archivos.

---

## 4. Lo que falta por decidir

| # | Pregunta | Opciones | Recomendación |
|---|---|---|---|
| 1 | ¿Qué motor usamos? | SeaweedFS o RustFS | Probar los dos con los archivos reales del piloto y quedarnos con el que maneje mejor versiones, límites por cliente y consumo de recursos. |
| 2 | ¿Cuántas versiones guardamos? | Por cantidad, por tiempo, o ambas | Guardar las últimas 10 versiones y borrar versiones de más de 90 días. Ajustable por cliente. |
| 3 | ¿Qué límite de espacio damos por cliente? | Igual para todos o por plan | 15 GB por defecto y 40 GB para el cliente grande. Ajustable. |
| 4 | ¿Qué subdominio usa la API? | Cualquiera de nuestros dominios | Algo como `archivos.tudominio.com` o `s3.tudominio.com`. |
| 5 | ¿Dónde vive el panel interno? | Otro subdominio, o solo por VPN | Subdominio aparte, por ejemplo `panel.tudominio.com`, limitado por IP o VPN. |
| 6 | ¿Cómo hacemos copias de seguridad? | Instantánea de IONOS, copia a otro servidor o disco, o ambas | Instantánea antes de instalar, y después copia periódica de los buckets a otro lugar fuera del servidor. |
| 7 | ¿Dónde se aloja el repositorio Git nuevo? | GitHub, GitLab u otro | Pendiente de respuesta. |
| 8 | ¿Cuánto dura un enlace temporal? | Minutos u horas | 15 a 60 minutos para documentos. Más largo para imágenes públicas de la página. |
| 9 | ¿Activamos copias ligeras de imágenes en todos los clientes? | Sí o solo en algunos | Solo donde las imágenes se muestren en una página. Apagado por defecto. |
| 10 | ¿Actualizamos Debian 10 más adelante? | Sí o no | Sí, a mediano plazo, porque ya no recibe parches de seguridad. Fuera del alcance de este proyecto. |

---

## 5. Pasos del proyecto

Todavía **no** estamos en ejecución. Este es el orden cuando empecemos.

### Paso 0. Preparación
- [ ] Cerrar las decisiones pendientes de la sección 4.
- [ ] Sacar una instantánea (snapshot) del servidor en IONOS.
- [ ] Elegir y apuntar los subdominios en el DNS.

### Paso 1. Montar la bodega de prueba
- [ ] Instalar Docker en el servidor, guardando sus datos en `/var`.
- [ ] Levantar SeaweedFS y RustFS en contenedores separados.
- [ ] Probar en cada uno: subir, descargar, versionar, restaurar versión, límites por cliente y enlaces temporales.
- [ ] Elegir el motor y apagar el otro.
- [ ] Publicar la API por HTTPS a través de nginx en Plesk.

### Paso 2. Mudar al cliente piloto (25 GB)
- [ ] Crear su bucket, sus llaves y su límite de espacio.
- [ ] Copiar sus archivos desde el repositorio viejo con rclone, verificando que cada archivo llegue completo.
- [ ] Revisar que el número de archivos y el tamaño total coincidan.

### Paso 3. Repositorio nuevo y conexión con Laravel
- [ ] Crear el repositorio nuevo, solo con código y las imágenes pequeñas de la página.
- [ ] Configurar Laravel para usar la bodega (disco `s3` de Laravel apuntando a nuestro subdominio).
- [ ] Mostrar los archivos con enlaces temporales.
- [ ] Probar todo antes de cambiar al cliente a la versión nueva, con opción de regresar si algo falla.

### Paso 4. Panel interno, copias ligeras y medición
- [ ] Revisar la consola del motor y, si no basta, hacer el panel interno.
- [ ] Generar las copias ligeras de las imágenes que se muestran en la página.
- [ ] Medir espacio usado, velocidad y consumo del servidor.

### Paso 5. Producción para más clientes
- [ ] Script para dar de alta clientes.
- [ ] Reglas de versiones y límites por cliente.
- [ ] Copias de seguridad periódicas fuera del servidor.
- [ ] Monitoreo de disco con alertas.
- [ ] Guía corta de la API para los clientes.

---

## 6. Riesgos a tener presentes

- **Debian 10 sin soporte:** el servidor ya no recibe parches de seguridad. Docker ayuda a aislar, pero no lo arregla.
- **RAID no es respaldo:** si algo se borra o se corrompe, se pierde en los dos discos. Hacen falta copias fuera del servidor.
- **Espacio:** quedan ~291 GB libres en `/var`, compartidos con los sitios y correos de Plesk. Las versiones también ocupan espacio, por eso las reglas de versiones y los límites son importantes.
- **Convivencia con Plesk:** la bodega no debe interferir con nginx ni con los sitios existentes. Todo va en su propio subdominio y en contenedores.
