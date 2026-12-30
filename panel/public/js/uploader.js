/*
 * Subida desde el panel directo al motor S3.
 * Archivos chicos: una peticion. Grandes: por partes, con reintentos, y se retoman aunque se cierre la pagina
 * (el navegador recuerda el id de la subida; el motor dice que partes ya tiene).
 */
function warehouseUploader({ client, prefix, csrf, urls }) {
    const SINGLE_MAX = 16 * 1024 * 1024;
    const PARALLEL = 4;
    const RETRIES = 8;

    const button = document.getElementById('upload');
    const input = document.getElementById('files');
    const log = document.getElementById('log');
    let busy = false;

    const sleep = ms => new Promise(r => setTimeout(r, ms));
    // Errores que reintentar no arregla (sin permiso, sin espacio, datos invalidos).
    const fatal = message => Object.assign(new Error(message), { fatal: true });

    async function api(url, body) {
        const r = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
            body: JSON.stringify(body),
        });
        const data = await r.json().catch(() => ({}));
        if (r.ok) return data;
        const message = data.error || data.message || 'error ' + r.status;
        throw r.status >= 500 || r.status === 429 ? new Error(message) : fatal(message);
    }

    function put(url, blob, type, onProgress) {
        return new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.open('PUT', url);
            if (type) xhr.setRequestHeader('Content-Type', type);
            xhr.upload.onprogress = e => onProgress(e.loaded);
            xhr.onload = () => {
                if (xhr.status < 300) return resolve();
                const m = /<Message>([^<]*)/.exec(xhr.responseText);
                reject(new Error(m ? m[1] : 'error ' + xhr.status));
            };
            xhr.onerror = () => reject(new Error('sin conexion con la bodega'));
            xhr.send(blob);
        });
    }

    async function retry(fn, onWait) {
        for (let i = 0; ; i++) {
            try {
                return await fn();
            } catch (e) {
                if (e.fatal || i >= RETRIES) throw e;
                onWait(e);
                await sleep(Math.min(30000, 1000 * 2 ** i));
            }
        }
    }

    async function uploadSingle(file, key, type, show) {
        await retry(async () => {
            const { url } = await api(urls.single, { key, size: file.size, type });
            await put(url, file, type, n => show(n, ''));
        }, e => show(0, e.message + ', reintentando'));
    }

    async function uploadParts(file, key, type, show) {
        // Mismo nombre, tamano y fecha = mismo archivo; si cambio, se empieza de cero.
        const memory = ['warehouse', client, key, file.size, file.lastModified].join('|');
        const start = await retry(
            () => api(urls.start, { key, size: file.size, type, upload_id: localStorage.getItem(memory) }),
            e => show(0, e.message + ', reintentando'));
        localStorage.setItem(memory, start.upload_id);

        const size = start.part_size;
        const total = Math.ceil(file.size / size);
        const lengthOf = n => Math.min(size, file.size - (n - 1) * size);
        const sent = {};
        start.parts.forEach(p => { if (p.size === lengthOf(p.n)) sent[p.n] = p.size; });
        const resumed = Object.keys(sent).length;
        const queue = [];
        for (let n = 1; n <= total; n++) if (!sent[n]) queue.push(n);

        let failed = false;
        const paint = note => show(Object.values(sent).reduce((a, b) => a + b, 0), note || (resumed ? 'retomado' : ''));
        const worker = async () => {
            while (queue.length && !failed) {
                const n = queue.shift();
                try {
                    await retry(async () => {
                        const { url } = await api(urls.part, { key, upload_id: start.upload_id, part: n });
                        await put(url, file.slice((n - 1) * size, (n - 1) * size + lengthOf(n)), null, b => { sent[n] = b; paint(); });
                        sent[n] = lengthOf(n);
                    }, e => { sent[n] = 0; if (!failed) paint(e.message + ', reintentando'); });
                } catch (e) {
                    failed = true;
                    throw e;
                }
            }
        };
        paint();
        await Promise.all(Array.from({ length: PARALLEL }, worker));
        await retry(() => api(urls.complete, { key, size: file.size, type, upload_id: start.upload_id }), e => paint(e.message + ', reintentando'));
        localStorage.removeItem(memory);
    }

    button.addEventListener('click', async () => {
        const files = [...input.files];
        if (!files.length || busy) return;
        busy = button.disabled = true;
        let errors = 0;
        for (const file of files) {
            const line = log.appendChild(document.createElement('div'));
            const show = (bytes, note) => {
                const pct = file.size ? Math.floor(bytes * 100 / file.size) : 100;
                line.textContent = file.name + ': ' + pct + '%' + (note ? ' (' + note + ')' : '');
            };
            const key = prefix + file.name;
            const type = file.type || 'application/octet-stream';
            try {
                await (file.size > SINGLE_MAX ? uploadParts : uploadSingle)(file, key, type, show);
                line.textContent = file.name + ': listo';
            } catch (e) {
                errors++;
                line.textContent = file.name + ': no se pudo subir (' + e.message + ')'
                    + (file.size > SINGLE_MAX && !e.fatal ? '. Pulsa Subir otra vez para continuar donde se quedo.' : '');
            }
        }
        busy = button.disabled = false;
        if (!errors) setTimeout(() => location.reload(), 800);
    });

    window.addEventListener('beforeunload', e => { if (busy) e.preventDefault(); });
}
