@extends('panel.layout')
@section('title', $client->name)
@php($size = fn ($b) => $b >= 1048576 ? number_format($b / 1048576, 2).' MB' : ($b >= 1024 ? number_format($b / 1024, 1).' KB' : $b.' B'))
@section('content')
@if ($env)
<div class="card" style="border-color:var(--accent)">
    <h2>Llave del proyecto</h2>
    <p class="muted">Copia esto al .env del proyecto ahora: el secreto no se guarda y no se vuelve a mostrar.</p>
    <pre class="mono" style="margin:0;overflow:auto">{{ $env }}</pre>
</div>
@endif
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

    <div class="row">
        <form method="post" action="{{ route('clients.quota', $client) }}" class="row">@csrf
            <input name="quota_gb" type="number" min="1" value="{{ (int) ($client->quota_bytes / 1024 ** 3) }}" style="width:90px" aria-label="Limite en GB"> <button>Cambiar limite (GB)</button>
        </form>
        @if ($client->supportsKeys())
            <form method="post" action="{{ route('clients.key', $client) }}" class="row" onsubmit="return confirm('La llave actual deja de funcionar de inmediato. ¿Crear una nueva?')">@csrf
                <span class="muted">Llave: <span class="mono">{{ $client->access_key ?? 'sin llave' }}</span></span> <button>Generar llave nueva</button>
            </form>
        @endif
    </div>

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
        @if ($listing['next'])
            <tr><td colspan="4"><a class="btn" href="{{ route('clients.show', [$client, 'prefix' => $prefix, 'continuar' => $listing['next']]) }}">Ver mas archivos</a> <span class="muted">La carpeta tiene mas de 1000 elementos.</span></td></tr>
        @endif
        @if (! $listing['folders'] && ! $listing['files'])
            <tr><td colspan="4" class="muted">Carpeta vacia.</td></tr>
        @endif
    </table>
</div>

<div class="card">
    <h2>Subir archivos aqui</h2>
    <p class="muted">Los archivos de mas de 16 MB van por partes: si se corta la conexion o cierras la pagina, vuelve a elegir el mismo archivo y continua donde se quedo. Si ya existe un archivo con el mismo nombre, se guarda como version nueva.</p>
    <div class="row">
        <input type="file" id="files" multiple>
        <button class="primary" id="upload" @disabled($client->isBlocked())>Subir</button>
    </div>
    <div id="log" class="mono" style="margin-top:10px"></div>
</div>

<script src="{{ asset('js/uploader.js') }}?v={{ filemtime(public_path('js/uploader.js')) }}"></script>
<script>
warehouseUploader({
    client: @json($client->slug),
    prefix: @json($prefix),
    csrf: document.querySelector('meta[name=csrf-token]').content,
    urls: {
        single: @json(route('clients.upload-url', $client)),
        start: @json(route('clients.multipart.start', $client)),
        part: @json(route('clients.multipart.part', $client)),
        complete: @json(route('clients.multipart.complete', $client)),
    },
});
</script>
@endsection
