@extends('panel.layout')
@section('title', $client->name)
@php($size = fn ($b) => $b >= 1048576 ? number_format($b / 1048576, 2).' MB' : ($b >= 1024 ? number_format($b / 1024, 1).' KB' : $b.' B'))
@section('content')
<div class="card">
    <div class="row" style="justify-content:space-between">
        <h1 style="margin:0">{{ $client->name }}</h1>
        <div class="row">
            <span class="tag">{{ $client->engine }}</span>
            <span class="mono">{{ $client->bucket }}</span>
            <form class="inline" method="post" action="{{ route('clients.usage', $client) }}">@csrf <button>Recalcular espacio</button></form>
        </div>
    </div>
    <p class="muted">
        Espacio usado (contando todas las versiones): {{ number_format($client->used_bytes / 1024 ** 3, 2) }} GB
        de {{ number_format($client->quota_bytes / 1024 ** 3, 0) }} GB
        @if ($client->usage_checked_at) · medido {{ $client->usage_checked_at->diffForHumans() }} @endif
    </p>

    {{-- Migas de pan --}}
    <p class="mono">
        <a href="{{ route('clients.show', $client) }}">{{ $client->bucket }}</a> /
        @php($acc = '')
        @foreach (array_filter(explode('/', $prefix)) as $part)
            @php($acc .= $part.'/')
            <a href="{{ route('clients.show', [$client, 'prefix' => $acc]) }}">{{ $part }}</a> /
        @endforeach
    </p>

    <table>
        <tr><th>Nombre</th><th>Tamano</th><th>Modificado</th><th></th></tr>
        @foreach ($listing['folders'] as $f)
            <tr><td colspan="4">📁 <a href="{{ route('clients.show', [$client, 'prefix' => $f]) }}">{{ \Illuminate\Support\Str::after($f, $prefix) }}</a></td></tr>
        @endforeach
        @foreach ($listing['files'] as $o)
            @continue($o['Key'] === $prefix)
            <tr>
                <td>{{ \Illuminate\Support\Str::after($o['Key'], $prefix) }}</td>
                <td>{{ $size($o['Size']) }}</td>
                <td class="muted">{{ $o['LastModified']->format('Y-m-d H:i') }}</td>
                <td class="row">
                    <a class="btn" href="{{ route('clients.download', [$client, 'key' => $o['Key']]) }}" target="_blank">Ver</a>
                    <a class="btn" href="{{ route('clients.versions', [$client, 'key' => $o['Key']]) }}">Versiones</a>
                    <form class="inline" method="post" action="{{ route('clients.delete', $client) }}" onsubmit="return confirm('Se marca como borrado; las versiones se conservan. ¿Seguir?')">
                        @csrf <input type="hidden" name="key" value="{{ $o['Key'] }}"><button class="danger">Borrar</button>
                    </form>
                </td>
            </tr>
        @endforeach
        @if (! $listing['folders'] && ! $listing['files'])
            <tr><td colspan="4" class="muted">Carpeta vacia.</td></tr>
        @endif
    </table>
</div>

<div class="card">
    <h2>Subir archivos aqui</h2>
    <p class="muted">El archivo va directo del navegador al motor con un enlace temporal; no pasa por PHP, asi que no aplica el limite de subida de PHP. Si ya existe un archivo con el mismo nombre, se guarda como version nueva.</p>
    <div class="row">
        <input type="file" id="files" multiple>
        <button class="primary" id="upload" @disabled($client->isBlocked())>Subir</button>
    </div>
    <div id="log" class="mono" style="margin-top:10px"></div>
</div>

<script>
document.getElementById('upload').addEventListener('click', async () => {
    const files = document.getElementById('files').files;
    const log = document.getElementById('log');
    const token = document.querySelector('meta[name=csrf-token]').content;
    for (const file of files) {
        const line = document.createElement('div');
        line.textContent = file.name + ': pidiendo enlace...';
        log.appendChild(line);
        const r = await fetch(@json(route('clients.upload-url', $client)), {
            method: 'POST',
            headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, 'Accept': 'application/json'},
            body: JSON.stringify({key: @json($prefix) + file.name, size: file.size, type: file.type || 'application/octet-stream'})
        });
        const data = await r.json();
        if (!r.ok) { line.textContent = file.name + ': ' + (data.error || data.message); continue; }
        await new Promise((resolve) => {
            const xhr = new XMLHttpRequest();
            xhr.open('PUT', data.url);
            xhr.setRequestHeader('Content-Type', file.type || 'application/octet-stream');
            xhr.upload.onprogress = e => { line.textContent = file.name + ': ' + Math.round(e.loaded * 100 / e.total) + '%'; };
            xhr.onload = () => { line.textContent = file.name + (xhr.status < 300 ? ': listo (version ' + (xhr.getResponseHeader('x-amz-version-id') || '?') + ')' : ': error ' + xhr.status); resolve(); };
            xhr.onerror = () => { line.textContent = file.name + ': error de red (revisa CORS del motor)'; resolve(); };
            xhr.send(file);
        });
    }
    setTimeout(() => location.reload(), 800);
});
</script>
@endsection
