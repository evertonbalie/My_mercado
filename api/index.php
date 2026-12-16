<?php
// Front controller da API REST do My_mercado.
// Todas as requisições para /api/* chegam aqui pelo .htaccess.

use Api\ApiException;
use Api\Auth;
use Api\Config;
use Api\Controllers\CompraController;
use Api\Controllers\EstoqueController;
use Api\Controllers\HealthController;
use Api\Controllers\NotaController;
use Api\Controllers\PrecoController;
use Api\Controllers\ProdutoController;
use Api\Controllers\RelatorioController;
use Api\Controllers\VendaController;
use Api\Database;
use Api\Logger;
use Api\Request;
use Api\Response;
use Api\Router;

require __DIR__ . '/bootstrap.php';

ini_set('display_errors', '0');
error_reporting(E_ALL);
// Warnings/notices viram exceção (e resposta 500 em JSON) em vez de sujar a saída
set_error_handler(function (int $nivel, string $msg, string $arquivo, int $linha): bool {
    if (!(error_reporting() & $nivel)) {
        return false;
    }
    throw new ErrorException($msg, 0, $nivel, $arquivo, $linha);
});

// ---- CORS ----
$origensPermitidas = (array) Config::get('cors_origins', []);
$origem = $_SERVER['HTTP_ORIGIN'] ?? null;
if (in_array('*', $origensPermitidas, true)) {
    header('Access-Control-Allow-Origin: *');
} elseif ($origem !== null && in_array($origem, $origensPermitidas, true)) {
    header('Access-Control-Allow-Origin: ' . $origem);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-API-Key, Authorization');
header('Access-Control-Max-Age: 86400');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ---- Rotas ----
$router = new Router();

$router->get('/v1/health', [HealthController::class, 'show']);

$router->get('/v1/produtos', [ProdutoController::class, 'index']);
$router->get('/v1/produtos/codigo/{ean}', [ProdutoController::class, 'porCodigo']);
$router->get('/v1/produtos/{id}', [ProdutoController::class, 'show']);
$router->patch('/v1/produtos/{id}', [ProdutoController::class, 'update']);
$router->get('/v1/produtos/{id}/lotes', [ProdutoController::class, 'lotes']);
$router->post('/v1/produtos/{id}/movimentacoes', [ProdutoController::class, 'movimentar']);
$router->get('/v1/estoque/vencendo', [EstoqueController::class, 'vencendo']);

$router->get('/v1/compras', [CompraController::class, 'index']);
$router->get('/v1/compras/{id}', [CompraController::class, 'show']);

// Fila de chaves enviadas pelo app. As rotas literais precisam vir antes de /v1/notas/{chave}.
$router->post('/v1/notas', [NotaController::class, 'receber']);
$router->get('/v1/notas/recebidas', [NotaController::class, 'index']);
$router->get('/v1/notas/recebidas/{id}', [NotaController::class, 'show']);
$router->patch('/v1/notas/recebidas/{id}', [NotaController::class, 'atualizar']);

$router->get('/v1/notas/{chave}', [CompraController::class, 'nota']);

$router->get('/v1/precos/estatisticas', [PrecoController::class, 'estatisticas']);
$router->get('/v1/precos/historico', [PrecoController::class, 'historico']);
$router->get('/v1/precos/melhores', [PrecoController::class, 'melhores']);

$router->get('/v1/vendas', [VendaController::class, 'index']);
$router->post('/v1/vendas', [VendaController::class, 'store']);
$router->get('/v1/vendas/{id}', [VendaController::class, 'show']);
$router->delete('/v1/vendas/{id}', [VendaController::class, 'destroy']);
$router->post('/v1/caixa/fechamento', [VendaController::class, 'fecharCaixa']);
$router->get('/v1/caixa/resumo', [VendaController::class, 'resumo']);

$router->get('/v1/relatorios/produtos', [RelatorioController::class, 'produtos']);

// Rotas que não exigem API key
$rotasPublicas = ['/v1/health'];

// ---- Execução ----
$req = null;
try {
    $req = Request::capturar();
    if (!in_array($req->caminho, $rotasPublicas, true)) {
        Auth::exigir($req);
    }
    $resposta = $router->despachar($req, Database::conexao());
} catch (ApiException $e) {
    $resposta = Response::erro($e);
} catch (Throwable $e) {
    Logger::erro($e, $req);
    $mensagem = Config::get('debug') ? $e->getMessage() : 'Erro interno no servidor.';
    $resposta = Response::erro(new ApiException(500, 'erro_interno', $mensagem));
}

$resposta->enviar();
