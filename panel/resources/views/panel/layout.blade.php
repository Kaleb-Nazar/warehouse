<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Panel') · Warehouse</title>
    <style>
        :root { --bg:#f6f7f9; --card:#fff; --text:#1d2430; --muted:#667085; --line:#e4e7ec; --accent:#1f6feb; --ok:#0f7b3f; --bad:#b42318; }
        * { box-sizing: border-box; }
        body { margin:0; font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif; background:var(--bg); color:var(--text); }
        header { background:#14181f; color:#fff; padding:12px 24px; display:flex; align-items:center; gap:16px; }
        header a { color:#fff; text-decoration:none; font-weight:600; }
        header form { margin-left:auto; }
        main { max-width:1100px; margin:24px auto; padding:0 16px; }
        .card { background:var(--card); border:1px solid var(--line); border-radius:10px; padding:20px; margin-bottom:20px; }
        h1 { font-size:22px; margin:0 0 16px; } h2 { font-size:17px; margin:0 0 12px; }
        table { width:100%; border-collapse:collapse; }
        th, td { text-align:left; padding:8px 10px; border-bottom:1px solid var(--line); vertical-align:middle; }
        th { font-size:13px; color:var(--muted); font-weight:600; }
        a { color:var(--accent); }
        .muted { color:var(--muted); font-size:13px; }
        .mono { font-family:ui-monospace,Consolas,monospace; font-size:13px; }
        button, .btn { font:inherit; font-size:14px; padding:6px 12px; border-radius:6px; border:1px solid var(--line); background:#fff; cursor:pointer; color:var(--text); text-decoration:none; display:inline-block; }
        button.primary { background:var(--accent); border-color:var(--accent); color:#fff; }
        button.danger { color:var(--bad); }
        input, select { font:inherit; padding:6px 10px; border:1px solid var(--line); border-radius:6px; }
        .row { display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
        .flash { padding:10px 14px; border-radius:8px; margin-bottom:16px; background:#e7f6ec; color:var(--ok); }
        .error { background:#fdecea; color:var(--bad); }
        .tag { font-size:12px; padding:2px 8px; border-radius:20px; background:#eef2f6; }
        .tag.bad { background:#fdecea; color:var(--bad); } .tag.ok { background:#e7f6ec; color:var(--ok); }
        .bar { height:6px; background:#eef2f6; border-radius:6px; overflow:hidden; width:120px; }
        .bar > span { display:block; height:100%; background:var(--accent); }
        form.inline { display:inline; }
    </style>
</head>
<body>
<header>
    <a href="{{ route('clients.index') }}">Warehouse · Panel interno</a>
    <span class="muted" style="color:#9aa4b2">Motor por defecto: {{ config('warehouse.engine') }}</span>
    @auth
        <form method="post" action="{{ route('logout') }}">@csrf <button>Salir</button></form>
    @endauth
</header>
<main>
    @if (session('ok')) <div class="flash">{{ session('ok') }}</div> @endif
    @if ($errors->any()) <div class="flash error">{{ $errors->first() }}</div> @endif
    @yield('content')
</main>
</body>
</html>
