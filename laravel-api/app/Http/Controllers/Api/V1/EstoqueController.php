<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\EstoqueService;
use App\Support\ApiResponse;
use App\Support\Format;
use App\Support\Validator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class EstoqueController extends ApiController
{
    /** GET /api/v1/estoque/vencendo?dias=30  (inclui lotes já vencidos) */
    public function vencendo(Request $req): JsonResponse
    {
        $v = new Validator($req->query());
        $dias = $v->inteiro('dias', min: 0, max: 3650, padrao: 30);
        $v->validar();

        $lotes = (new EstoqueService)->vencendo($dias);
        $itens = array_map(fn ($l) => [
            'produto_id' => Format::inteiro($l['produto_id']),
            'nome_produto' => $l['nome_produto'],
            'lote_id' => (int) $l['id'],
            'validade' => Format::data($l['validade']),
            'quantidade' => Format::quantidade($l['quantidade']),
        ] + EstoqueService::situacaoValidade(Format::data($l['validade'])), $lotes);

        return ApiResponse::ok($itens, ['dias' => $dias, 'total' => count($itens)]);
    }
}
