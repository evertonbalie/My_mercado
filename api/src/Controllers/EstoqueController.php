<?php
namespace Api\Controllers;

use Api\Format;
use Api\Request;
use Api\Response;
use Api\Services\EstoqueService;
use Api\Validator;

final class EstoqueController extends Controller
{
    /** GET /v1/estoque/vencendo?dias=30  (inclui lotes já vencidos) */
    public function vencendo(Request $req): Response
    {
        $v = new Validator($req->query());
        $dias = $v->inteiro('dias', min: 0, max: 3650, padrao: 30);
        $v->validar();

        $lotes = (new EstoqueService($this->pdo))->vencendo($dias);
        $itens = array_map(fn($l) => [
            'produto_id' => Format::inteiro($l['produto_id']),
            'nome_produto' => $l['nome_produto'],
            'lote_id' => (int) $l['id'],
            'validade' => Format::data($l['validade']),
            'quantidade' => Format::quantidade($l['quantidade']),
        ] + EstoqueService::situacaoValidade(Format::data($l['validade'])), $lotes);

        return Response::ok($itens, ['dias' => $dias, 'total' => count($itens)]);
    }
}
