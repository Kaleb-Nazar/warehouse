@extends('panel.layout')
@section('title', 'Entrar')
@section('content')
<div class="card" style="max-width:380px;margin:60px auto">
    <h1>Entrar al panel</h1>
    <form method="post" action="{{ url('/login') }}">
        @csrf
        <p><input name="email" type="email" placeholder="Correo" value="{{ old('email') }}" required style="width:100%"></p>
        <p><input name="password" type="password" placeholder="Contrasena" required style="width:100%"></p>
        <button class="primary" style="width:100%">Entrar</button>
    </form>
</div>
@endsection
