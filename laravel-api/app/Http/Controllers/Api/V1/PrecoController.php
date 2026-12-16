<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\CompraService;
use App\Support\ApiResponse;
use App\Support\Format;
use App\Support\Validator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pesquisa de preços de custo (mesma busca da tela index.php, por trecho do nome).
 */
final class PrecoController extends ApiController
{
    /** GET /api/v1/precos/estatisticas?produto= */
    public function estatisticas(Request $req): JsonResponse
    {
        $termo = $this->termo($req);
        $e = (new CompraService)->estatisticas($termo);

        return ApiResponse::ok([
            'produto' => $termo,
            'minimo' => Format::dinheiro($e['minimo']),
            'media' => Format::dinheiro($e['media']),
            'maximo' => Format::dinheiro($e['maximo']),
            'quantidade_registros' => (int) $e['qtd'],
        ]);
    }

    /** GET /api/v1/precos/historico?produto= */
    public function historico(Request $req): JsonResponse
    {
        $termo = $this->termo($req);
        $itens = array_map(fn ($h) => [
            'compra_id' => (int) $h['id'],
            'produto' => $h['produto'],
            'preco' => Format::dinheiro($h['preco']),
            'local' => Format::texto($h['local']),
            'data_emissao' => Format::dataHoraLocal($h['data_emissao']),
            'data_importacao' => Format::dataHoraLocal($h['data_importacao']),
        ], (new CompraService)->historico($termo));

        return ApiResponse::ok($itens, ['produto' => $termo, 'total' => count($itens)]);
    }

    /** GET /api/v1/precos/melhores?produto=&limit=10 */
    public function melhores(Request $req): JsonResponse
    {
        $v = new Validator($req->query());
        $termo = $v->texto('produto', obrigatorio: true, min: 2, max: 100);
        $limite = $v->inteiro('limit', min: 1, max: 50, padrao: 10);
        $v->validar();

        $itens = (new CompraService)->melhoresPrecos($termo, $limite);

        return ApiResponse::ok(array_map(fn ($c) => $this->compraJson($c), $itens), ['produto' => $termo, 'limit' => $limite]);
    }

    private function termo(Request $req): string
    {
        $v = new Validator($req->query());
        $termo = $v->texto('produto', obrigatorio: true, min: 2, max: 100);
        $v->validar();

        return $termo;
    }
}
