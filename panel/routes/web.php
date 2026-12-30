<?php

use App\Http\Controllers\PanelController;
use Illuminate\Support\Facades\Route;

Route::get('/login', [PanelController::class, 'loginForm'])->name('login');
Route::post('/login', [PanelController::class, 'login'])->middleware('throttle:10,1');
Route::post('/logout', [PanelController::class, 'logout'])->name('logout');

Route::middleware('auth')->group(function () {
    Route::get('/', [PanelController::class, 'index'])->name('clients.index');
    Route::post('/clientes', [PanelController::class, 'store'])->name('clients.store');
    Route::get('/clientes/{client}', [PanelController::class, 'show'])->name('clients.show');
    Route::post('/clientes/{client}/estado', [PanelController::class, 'toggle'])->name('clients.toggle');
    Route::post('/clientes/{client}/espacio', [PanelController::class, 'refreshUsage'])->name('clients.usage');
    Route::get('/clientes/{client}/versiones', [PanelController::class, 'versions'])->name('clients.versions');
    Route::get('/clientes/{client}/descargar', [PanelController::class, 'download'])->name('clients.download');
    Route::post('/clientes/{client}/restaurar', [PanelController::class, 'restore'])->name('clients.restore');
    Route::post('/clientes/{client}/borrar', [PanelController::class, 'destroyObject'])->name('clients.delete');
    Route::post('/clientes/{client}/url-subida', [PanelController::class, 'uploadUrl'])->name('clients.upload-url');
    Route::post('/clientes/{client}/partes/iniciar', [PanelController::class, 'multipartStart'])->name('clients.multipart.start');
    Route::post('/clientes/{client}/partes/url', [PanelController::class, 'multipartPart'])->name('clients.multipart.part');
    Route::post('/clientes/{client}/partes/terminar', [PanelController::class, 'multipartComplete'])->name('clients.multipart.complete');
    Route::post('/clientes/{client}/llave', [PanelController::class, 'rotateKey'])->name('clients.key');
    Route::post('/clientes/{client}/limite', [PanelController::class, 'updateQuota'])->name('clients.quota');
});
