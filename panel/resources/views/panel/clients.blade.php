@extends('panel.layout')
@section('title', 'Clientes')
@php($gb = fn ($b) => number_format($b / 1024 ** 3, 2).' GB')
@section('content')
@if ($problems)
<div class="flash error">@foreach ($problems as $p)<div>{{ $p }}</div>@endforeach</div>
@endif
<div class="card">
    <h1>Clientes</h1>
    <table>
        <tr><th>Cliente</th><th>Motor</th><th>Bucket</th><th>Espacio</th><th>Estado</th><th></th></tr>
        @forelse ($clients as $c)
            <tr>
                <td><a href="{{ route('clients.show', $c) }}">{{ $c->name }}</a></td>
                <td><span class="tag">{{ $c->engine }}</span></td>
                <td class="mono">{{ $c->bucket }}</td>
                <td>
                    <div class="bar"><span style="width:{{ min(100, $c->usagePercent()) }}%"></span></div>
                    <span class="muted">{{ $gb($c->used_bytes) }} de {{ $gb($c->quota_bytes) }}</span>
                </td>
                <td><span class="tag {{ $c->isBlocked() ? 'bad' : 'ok' }}">{{ $c->isBlocked() ? 'Bloqueado' : 'Activo' }}</span></td>
                <td>
                    <form class="inline" method="post" action="{{ route('clients.toggle', $c) }}">@csrf
                        <button>{{ $c->isBlocked() ? 'Activar' : 'Bloquear' }}</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted">Aun no hay clientes.</td></tr>
        @endforelse
    </table>
</div>

<div class="card">
    <h2>Dar de alta un cliente</h2>
    <form method="post" action="{{ route('clients.store') }}" class="row">
        @csrf
        <input name="name" placeholder="Nombre del cliente" required>
        <input name="quota_gb" type="number" min="1" placeholder="Limite GB ({{ config('warehouse.default_quota_gb') }})" style="width:170px">
        <select name="engine">
            @foreach (array_keys(config('warehouse.engines')) as $e)
                <option value="{{ $e }}" @selected($e === config('warehouse.engine'))>{{ $e }}</option>
            @endforeach
        </select>
        <button class="primary">Crear cliente</button>
    </form>
    <p class="muted">Crea un bucket privado con su propia llave. Conserva las ultimas {{ config('warehouse.max_versions') }} versiones de cada archivo; las demas se borran a los {{ config('warehouse.version_days') }} dias.</p>
</div>
@endsection
