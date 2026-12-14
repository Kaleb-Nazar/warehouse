@extends('panel.layout')
@section('title', 'Versiones')
@section('content')
<div class="card">
    <p><a href="{{ route('clients.show', [$client, 'prefix' => \Illuminate\Support\Str::contains($key, '/') ? \Illuminate\Support\Str::beforeLast($key, '/').'/' : '']) }}">← Volver a la carpeta</a></p>
    <h1>Versiones de <span class="mono">{{ $key }}</span></h1>
    <table>
        <tr><th>Fecha</th><th>Version</th><th>Tamano</th><th>Estado</th><th></th></tr>
        @forelse ($versions as $v)
            <tr>
                <td>{{ $v['LastModified']->format('Y-m-d H:i:s') }}</td>
                <td class="mono">{{ \Illuminate\Support\Str::limit($v['VersionId'], 18) }}</td>
                <td>{{ $v['IsDeleteMarker'] ? '-' : ($v['Size'] < 1024 ? $v['Size'].' B' : ($v['Size'] < 1048576 ? number_format($v['Size'] / 1024, 1).' KB' : number_format($v['Size'] / 1048576, 2).' MB')) }}</td>
                <td>
                    @if ($v['IsDeleteMarker']) <span class="tag bad">Marca de borrado</span>
                    @elseif ($v['IsLatest']) <span class="tag ok">Actual</span>
                    @else <span class="tag">Anterior</span> @endif
                </td>
                <td class="row">
                    @unless ($v['IsDeleteMarker'])
                        <a class="btn" target="_blank" href="{{ route('clients.download', [$client, 'key' => $key, 'version' => $v['VersionId']]) }}">Ver</a>
                        <a class="btn" href="{{ route('clients.download', [$client, 'key' => $key, 'version' => $v['VersionId'], 'attach' => 1]) }}">Descargar</a>
                        @unless ($v['IsLatest'])
                            <form class="inline" method="post" action="{{ route('clients.restore', $client) }}">
                                @csrf <input type="hidden" name="key" value="{{ $key }}"><input type="hidden" name="version" value="{{ $v['VersionId'] }}">
                                <button class="primary">Restaurar</button>
                            </form>
                        @endunless
                    @endunless
                </td>
            </tr>
        @empty
            <tr><td colspan="5" class="muted">Sin versiones.</td></tr>
        @endforelse
    </table>
    <p class="muted">Restaurar copia esa version encima como version nueva; nunca se pierde ninguna version.</p>
</div>
@endsection
