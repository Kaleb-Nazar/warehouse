<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Services\Warehouse\ClientProvisioner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

class PanelController extends Controller
{
    // ---------- Sesion ----------

    public function loginForm()
    {
        return view('panel.login');
    }

    public function login(Request $request)
    {
        $cred = $request->validate(['email' => 'required|email', 'password' => 'required']);
        if (! Auth::attempt($cred, true)) {
            return back()->withErrors(['email' => 'Usuario o contrasena incorrectos.'])->onlyInput('email');
        }
        $request->session()->regenerate();

        return redirect()->intended(route('clients.index'));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();

        return redirect()->route('login');
    }

    // ---------- Clientes ----------

    public function index()
    {
        return view('panel.clients', ['clients' => Client::orderBy('name')->get()]);
    }

    public function store(Request $request, ClientProvisioner $provisioner)
    {
        $data = $request->validate([
            'name' => 'required|string|max:60',
            'quota_gb' => 'nullable|integer|min:1|max:2000',
            'engine' => 'required|in:'.implode(',', array_keys(config('warehouse.engines'))),
        ]);
        try {
            $res = $provisioner->create($data['name'], $data['quota_gb'] ?? null, $data['engine']);
        } catch (Throwable $e) {
            return back()->withErrors(['name' => 'No se pudo crear el bucket: '.$e->getMessage()]);
        }

        return redirect()->route('clients.show', $res['client'])->with('ok', 'Cliente creado.');
    }

    public function toggle(Client $client)
    {
        $client->update(['status' => $client->isBlocked() ? 'active' : 'blocked']);

        return back()->with('ok', $client->isBlocked() ? 'Cliente bloqueado.' : 'Cliente activado.');
    }

    public function refreshUsage(Client $client)
    {
        $client->refreshUsage();

        return back()->with('ok', 'Espacio actualizado.');
    }

    // ---------- Explorador ----------

    public function show(Request $request, Client $client)
    {
        $prefix = (string) $request->query('prefix', '');
        $listing = $client->warehouse()->browse($client->bucket, $prefix);

        return view('panel.browse', compact('client', 'prefix', 'listing'));
    }

    public function versions(Request $request, Client $client)
    {
        $key = (string) $request->query('key');
        abort_if($key === '', 404);
        $versions = $client->warehouse()->versions($client->bucket, $key);

        return view('panel.versions', compact('client', 'key', 'versions'));
    }

    public function download(Request $request, Client $client)
    {
        $key = (string) $request->query('key');
        $url = $client->warehouse()->presignedGet(
            $client->bucket, $key, $request->query('version'), null,
            $request->boolean('attach') ? basename($key) : null
        );

        return redirect()->away($url);
    }

    public function restore(Request $request, Client $client)
    {
        $data = $request->validate(['key' => 'required|string', 'version' => 'required|string']);
        $client->warehouse()->restoreVersion($client->bucket, $data['key'], $data['version']);

        return back()->with('ok', 'Version restaurada. Quedo como la version actual; las demas se conservan.');
    }

    public function destroyObject(Request $request, Client $client)
    {
        $data = $request->validate(['key' => 'required|string']);
        $client->warehouse()->delete($client->bucket, $data['key']);

        return back()->with('ok', 'Archivo marcado como borrado. Sus versiones siguen disponibles en "Versiones".');
    }

    /** Devuelve una URL prefirmada; el navegador sube el archivo directo al motor (sin limite de PHP). */
    public function uploadUrl(Request $request, Client $client)
    {
        $data = $request->validate([
            'key' => 'required|string|max:1024',
            'size' => 'required|integer|min:0',
            'type' => 'nullable|string|max:255',
        ]);
        abort_if($client->isBlocked(), 403, 'Cliente bloqueado');
        if ($client->used_bytes + $data['size'] > $client->quota_bytes) {
            return response()->json(['error' => 'El archivo excede el limite de espacio del cliente.'], 422);
        }

        return ['url' => $client->warehouse()->presignedPut($client->bucket, ltrim($data['key'], '/'), $data['type'] ?: null)];
    }
}
