<?php

use App\Http\Controllers\Api\V1\CompraController;
use App\Http\Controllers\Api\V1\EstoqueController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\NotaController;
use App\Http\Controllers\Api\V1\PrecoController;
use App\Http\Controllers\Api\V1\ProdutoController;
use App\Http\Controllers\Api\V1\RelatorioController;
use App\Http\Controllers\Api\V1\VendaController;
use Illuminate\Support\Facades\Route;

// Todas as rotas ficam sob /api (prefixo do Laravel) e /api/v1.
// Só o health é público; o restante exige token (api.key) e respeita o limite por minuto (throttle:api).

Route::get('/v1/health', [HealthController::class, 'show']);

Route::middleware(['api.key', 'throttle:api'])->group(function () {
    Route::get('/v1/produtos', [ProdutoController::class, 'index']);
    Route::get('/v1/produtos/codigo/{ean}', [ProdutoController::class, 'porCodigo']);
    Route::get('/v1/produtos/{id}', [ProdutoController::class, 'show']);
    Route::patch('/v1/produtos/{id}', [ProdutoController::class, 'update']);
    Route::get('/v1/produtos/{id}/lotes', [ProdutoController::class, 'lotes']);
    Route::post('/v1/produtos/{id}/movimentacoes', [ProdutoController::class, 'movimentar']);
    Route::get('/v1/estoque/vencendo', [EstoqueController::class, 'vencendo']);

    Route::get('/v1/compras', [CompraController::class, 'index']);
    Route::get('/v1/compras/{id}', [CompraController::class, 'show']);

    // Fila de chaves enviadas pelo app. As rotas literais vêm antes de /v1/notas/{chave}.
    Route::post('/v1/notas', [NotaController::class, 'receber']);
    Route::get('/v1/notas/recebidas', [NotaController::class, 'index']);
    Route::get('/v1/notas/recebidas/{id}', [NotaController::class, 'show']);
    Route::patch('/v1/notas/recebidas/{id}', [NotaController::class, 'atualizar']);

    Route::get('/v1/notas/{chave}', [CompraController::class, 'nota']);

    Route::get('/v1/precos/estatisticas', [PrecoController::class, 'estatisticas']);
    Route::get('/v1/precos/historico', [PrecoController::class, 'historico']);
    Route::get('/v1/precos/melhores', [PrecoController::class, 'melhores']);

    Route::get('/v1/vendas', [VendaController::class, 'index']);
    Route::post('/v1/vendas', [VendaController::class, 'store']);
    Route::get('/v1/vendas/{id}', [VendaController::class, 'show']);
    Route::delete('/v1/vendas/{id}', [VendaController::class, 'destroy']);
    Route::post('/v1/caixa/fechamento', [VendaController::class, 'fecharCaixa']);
    Route::get('/v1/caixa/resumo', [VendaController::class, 'resumo']);

    Route::get('/v1/relatorios/produtos', [RelatorioController::class, 'produtos']);
});
