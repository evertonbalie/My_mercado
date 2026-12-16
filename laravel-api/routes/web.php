<?php

use App\Http\Controllers\Admin\LoginController;
use App\Http\Controllers\Admin\PainelController;
use App\Http\Controllers\Admin\TokenController;
use App\Http\Controllers\DocsController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect('admin'));

// Documentação da API (desative com API_DOCS=false no .env)
Route::get('/docs', [DocsController::class, 'api']);
Route::get('/docs/swagger', [DocsController::class, 'swagger']);
Route::get('/docs/{arquivo}', [DocsController::class, 'arquivo'])
    ->where('arquivo', 'openapi\.yaml|requests\.http');

// Painel de administração da API (crie o primeiro acesso com: php artisan admin:criar seu@email)
Route::prefix('admin')->group(function () {
    Route::middleware('guest')->group(function () {
        Route::get('login', [LoginController::class, 'form'])->name('login');
        Route::post('login', [LoginController::class, 'entrar']);
    });

    Route::middleware('auth')->group(function () {
        Route::get('/', [PainelController::class, 'index'])->name('admin.painel');
        Route::post('logout', [LoginController::class, 'sair'])->name('logout');
        Route::post('tokens', [TokenController::class, 'store'])->name('admin.tokens.store');
        Route::post('tokens/{id}/rotacionar', [TokenController::class, 'rotacionar'])->whereNumber('id')->name('admin.tokens.rotacionar');
        Route::delete('tokens/{id}', [TokenController::class, 'destroy'])->whereNumber('id')->name('admin.tokens.destroy');
        Route::delete('tokens-expirados', [TokenController::class, 'removerExpirados'])->name('admin.tokens.expirados');
    });
});
