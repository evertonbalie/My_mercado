<?php
namespace Api\Controllers;

use Api\Format;
use Api\Paginacao;
use Api\Request;
use Api\Response;
use Api\Services\ProdutoService;
use Api\Validator;

final class RelatorioController extends Controller
{
    /** GET /v1/relatorios/produtos?busca=&com_estoque=1&page=&per_page=  (per_page até 1000) */
    public function produtos(Request $req): Response
    {
        $v = new Validator($req->query());
        $busca = $v->texto('busca', max: 100);
        $comEstoque = $v->booleano('com_estoque', false);
        $pag = Paginacao::daQuery($v, maximo: 1000);
        $v->validar();

        [$itens, $total, $resumo] = (new ProdutoService($this->pdo))
            ->relatorio($busca, $comEstoque, $pag->porPagina, $pag->offset());

        $linhas = array_map(function ($p) {
            $venda = Format::dinheiro($p['preco_venda']) ?? 0.0;
            $custo = Format::dinheiro($p['valor_compra']);
            return [
                'id' => (int) $p['id'],
                'nome_produto' => $p['nome_produto'],
                'codigo_barras' => Format::texto($p['codigo_barras']),
                'preco_venda' => $venda,
                'valor_compra' => $custo,
                'lucro_unitario' => ($custo !== null && $venda > 0) ? round($venda - $custo, 2) : null,
                'margem_percentual' => ($custo !== null && $custo > 0 && $venda > 0) ? round(($venda - $custo) / $custo * 100, 2) : null,
                'estoque_total' => Format::quantidade($p['estoque_total']),
            ];
        }, $itens);

        return Response::paginado($linhas, $pag, $total, [
            'resumo' => [
                'valor_estoque_venda' => Format::dinheiro($resumo['valor_estoque_venda']),
                'valor_estoque_custo' => Format::dinheiro($resumo['valor_estoque_custo']),
            ],
        ]);
    }
}
