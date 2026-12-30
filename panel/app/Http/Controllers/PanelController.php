<?php

namespace App\Http\Controllers;

use App\Console\Commands\WarehouseCheck;
use App\Models\Client;
use App\Services\Warehouse\ClientProvisioner;
use App\Services\Warehouse\Warehouse;
use Aws\S3\Exception\S3Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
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
        return view('panel.clients', ['clients' => Client::orderBy('name')->get(), 'problems' => WarehouseCheck::problems()]);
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
            return back()->withErrors(['name' => 'No se pudo crear el cliente: '.$e->getMessage()]);
        }

        return $this->showCredentials($res['client'], $res['credentials'], $provisioner)->with('ok', 'Cliente creado.');
    }

    public function rotateKey(Client $client, ClientProvisioner $provisioner)
    {
        return $this->showCredentials($client, $provisioner->rotateKey($client), $provisioner)
            ->with('ok', 'Llave nueva creada. La anterior ya no funciona.');
    }

    public function updateQuota(Request $request, Client $client, ClientProvisioner $provisioner)
    {
        $data = $request->validate(['quota_gb' => 'required|integer|min:1|max:2000']);
        $provisioner->setQuota($client, (int) $data['quota_gb']);

        return back()->with('ok', 'Limite actualizado.');
    }

    /** El secreto viaja solo en esta sesion (flash) y se muestra una vez. */
    private function showCredentials(Client $client, ?array $credentials, ClientProvisioner $provisioner)
    {
        $to = redirect()->route('clients.show', $client);

        return $credentials ? $to->with('env', Crypt::encryptString($provisioner->envBlock($client, $credentials))) : $to;
    }

    public function toggle(Client $client, ClientProvisioner $provisioner)
    {
        $provisioner->setBlocked($client, ! $client->isBlocked());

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
        $listing = $client->warehouse()->browse($client->bucket, $prefix, $request->query('continuar'));
        $env = session('env') ? Crypt::decryptString(session('env')) : null;

        return view('panel.browse', compact('client', 'prefix', 'listing', 'env'));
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

    // ---------- Subidas (el navegador manda los bytes directo al motor, sin limite de PHP) ----------

    /** Archivos chicos: una sola peticion. */
    public function uploadUrl(Request $request, Client $client)
    {
        $data = $this->validateUpload($request, $client);

        return ['url' => $client->warehouse()->presignedPut($client->bucket, $data['key'], $data['type'] ?? null)];
    }

    /**
     * Archivos grandes: abre una subida por partes o retoma una que quedo a medias.
     * La lista de partes ya guardadas la da el motor, no el navegador.
     */
    public function multipartStart(Request $request, Client $client)
    {
        $data = $this->validateUpload($request, $client);
        $w = $client->warehouse();
        $uploadId = $request->input('upload_id');
        $parts = $uploadId ? $w->uploadedParts($client->bucket, $data['key'], $uploadId) : null;
        if ($parts === null) {
            $uploadId = $w->startMultipart($client->bucket, $data['key'], $data['type'] ?? null);
            $parts = [];
        }

        return [
            'upload_id' => $uploadId,
            'part_size' => Warehouse::partSize((int) $data['size']),
            'parts' => array_map(fn ($p) => ['n' => $p['PartNumber'], 'size' => $p['Size']], $parts),
        ];
    }

    public function multipartPart(Request $request, Client $client)
    {
        abort_if($client->isBlocked(), 403, 'Cliente bloqueado');
        $data = $request->validate([
            'key' => 'required|string|max:1024',
            'upload_id' => 'required|string',
            'part' => 'required|integer|min:1|max:'.Warehouse::MAX_PARTS,
        ]);

        return ['url' => $client->warehouse()->presignedPart($client->bucket, $data['key'], $data['upload_id'], (int) $data['part'])];
    }

    public function multipartComplete(Request $request, Client $client)
    {
        $data = $this->validateUpload($request, $client);
        $uploadId = $request->validate(['upload_id' => 'required|string'])['upload_id'];
        $w = $client->warehouse();
        $parts = $w->uploadedParts($client->bucket, $data['key'], $uploadId) ?? [];

        // No se cierra un archivo incompleto: deben estar todas las partes y sumar el tamano exacto.
        $expected = (int) ceil($data['size'] / Warehouse::partSize((int) $data['size']));
        if (count($parts) !== $expected || array_sum(array_column($parts, 'Size')) !== (int) $data['size']) {
            return response()->json(['error' => 'Faltan partes del archivo. Vuelve a subirlo para continuar donde se quedo.'], 409);
        }

        try {
            $version = $w->completeMultipart($client->bucket, $data['key'], $uploadId, $parts);
        } catch (S3Exception $e) {
            report($e);

            return response()->json(['error' => 'El motor no acepto el archivo: '.($e->getAwsErrorMessage() ?: $e->getAwsErrorCode())], 422);
        }
        $client->increment('used_bytes', (int) $data['size']);

        return ['version' => $version];
    }

    private function validateUpload(Request $request, Client $client): array
    {
        $data = $request->validate([
            'key' => 'required|string|max:1024',
            'size' => 'required|integer|min:0',
            'type' => 'nullable|string|max:255',
        ]);
        abort_if($client->isBlocked(), 403, 'Cliente bloqueado');
        // Aviso temprano; el limite de verdad lo aplica el motor.
        abort_if($client->used_bytes + $data['size'] > $client->quota_bytes, 422, 'El archivo excede el limite de espacio del cliente.');
        $data['key'] = ltrim($data['key'], '/');

        return $data;
    }
}
