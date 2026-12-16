<?php
namespace Api\Controllers;

use Api\ApiException;
use Api\Format;
use Api\Paginacao;
use Api\Request;
use Api\Response;
use Api\Services\ProdutoService;
use Api\Services\VendaService;
use Api\Validator;

final class VendaController extends Controller
{
    /** GET /v1/vendas?data=AAAA-MM-DD&fechado=0|1&page=&per_page=  (data padrão: hoje) */
    public function index(Request $req): Response
    {
        $v = new Validator($req->query());
        $data = $v->data('data') ?? date('Y-m-d');
        $fechado = $v->booleano('fechado');
        $pag = Paginacao::daQuery($v);
        $v->validar();

        [$itens, $total] = (new VendaService($this->pdo))->listar($data, $fechado, $pag->porPagina, $pag->offset());
        return Response::paginado(array_map([$this, 'vendaJson'], $itens), $pag, $total, ['data' => $data]);
    }

    /** GET /v1/vendas/{id} */
    public function show(Request $req, array $params): Response
    {
        $id = $this->idDaRota($params);
        $venda = (new VendaService($this->pdo))->porId($id);
        if (!$venda) {
            throw ApiException::naoEncontrado("Venda #{$id} não encontrada.");
        }
        return Response::ok($this->vendaJson($venda));
    }

    /**
     * POST /v1/vendas
     * {"itens": [{"produto_id": 4, "quantidade": 2, "preco_unitario"?: 2.5}], "valor_recebido"?: 10}
     * Cada item aceita produto_id OU nome_produto. Sem preco_unitario usa o preço de venda cadastrado.
     */
    public function store(Request $req): Response
    {
        $corpo = $req->corpo();
        $itensBrutos = $corpo['itens'] ?? null;
        if (!is_array($itensBrutos) || !array_is_list($itensBrutos) || count($itensBrutos) === 0) {
            throw ApiException::validacao(['itens' => 'Informe ao menos um item (lista).']);
        }
        if (count($itensBrutos) > 200) {
            throw ApiException::validacao(['itens' => 'Máximo de 200 itens por venda.']);
        }

        $produtos = new ProdutoService($this->pdo);
        $erros = [];
        $itens = [];

        foreach ($itensBrutos as $i => $bruto) {
            $campo = "itens[{$i}]";
            if (!is_array($bruto)) {
                $erros[$campo] = 'Item deve ser um objeto.';
                continue;
            }
            $v = new Validator($bruto);
            $produtoId = $v->inteiro('produto_id', min: 1);
            $nome = $v->texto('nome_produto', max: 255);
            $quantidade = $v->numero('quantidade', obrigatorio: true, min: 0, max: 100000, minExclusivo: true);
            $preco = $v->numero('preco_unitario', min: 0, max: 1000000);
            try {
                $v->validar();
            } catch (ApiException $e) {
                foreach ($e->detalhes as $c => $msg) {
                    $erros["{$campo}.{$c}"] = $msg;
                }
                continue;
            }

            $produto = match (true) {
                $produtoId !== null => $produtos->porId($produtoId),
                $nome !== null => $produtos->porNome($nome),
                default => null,
            };
            if ($produtoId === null && $nome === null) {
                $erros["{$campo}.produto_id"] = 'Informe produto_id ou nome_produto.';
                continue;
            }
            if (!$produto) {
                $erros["{$campo}.produto_id"] = 'Produto não encontrado.';
                continue;
            }

            $preco ??= (float) $produto['preco_venda'];
            if ($preco <= 0) {
                $erros["{$campo}.preco_unitario"] = "Produto '{$produto['nome_produto']}' está sem preço de venda; informe preco_unitario.";
                continue;
            }

            $itens[] = [
                'nome_produto' => $produto['nome_produto'],
                'quantidade' => $quantidade,
                'preco_unitario' => round($preco, 2),
            ];
        }

        $v = new Validator($corpo);
        $valorRecebido = $v->numero('valor_recebido', min: 0, max: 1000000) ?? 0.0;
        $v->validar();

        if ($erros) {
            throw ApiException::validacao($erros);
        }

        $total = array_sum(array_map(fn($i) => $i['quantidade'] * $i['preco_unitario'], $itens));
        if ($valorRecebido > 0 && $valorRecebido + 0.001 < $total) {
            throw ApiException::validacao([
                'valor_recebido' => sprintf('Valor recebido (%.2f) menor que o total da venda (%.2f).', $valorRecebido, $total),
            ]);
        }

        $servico = new VendaService($this->pdo);
        $resultado = $servico->registrar($itens, $valorRecebido);

        return Response::criado([
            'total' => $resultado['total'],
            'valor_recebido' => Format::dinheiro($resultado['valor_recebido']),
            'troco' => $resultado['troco'],
            'itens' => array_map(fn($id) => $this->vendaJson($servico->porId($id)), $resultado['ids']),
        ]);
    }

    /** DELETE /v1/vendas/{id} — estorno: devolve o estoque e apaga a venda */
    public function destroy(Request $req, array $params): Response
    {
        $id = $this->idDaRota($params);
        $servico = new VendaService($this->pdo);
        $venda = $servico->porId($id);
        if (!$venda) {
            throw ApiException::naoEncontrado("Venda #{$id} não encontrada.");
        }
        if ((int) $venda['fechado'] === 1) {
            throw ApiException::conflito("Venda #{$id} pertence a um caixa já fechado e não pode ser estornada.");
        }
        $servico->estornar($id);
        return Response::semConteudo();
    }

    /** POST /v1/caixa/fechamento {data?: AAAA-MM-DD} (padrão: hoje) */
    public function fecharCaixa(Request $req): Response
    {
        $v = new Validator($req->corpo());
        $data = $v->data('data') ?? date('Y-m-d');
        $v->validar();

        $r = (new VendaService($this->pdo))->fecharCaixa($data);
        $vendas = array_map([$this, 'vendaJson'], $r['vendas']);

        return Response::ok([
            'data' => $data,
            'vendas_fechadas_agora' => $r['vendas_fechadas_agora'],
            'total_valor' => round(array_sum(array_column($vendas, 'valor_total')), 2),
            'vendas' => $vendas,
        ]);
    }

    /** GET /v1/caixa/resumo?data=&fechado=0|1 */
    public function resumo(Request $req): Response
    {
        $v = new Validator($req->query());
        $data = $v->data('data') ?? date('Y-m-d');
        $fechado = $v->booleano('fechado');
        $v->validar();

        $r = (new VendaService($this->pdo))->resumo($data, $fechado);
        return Response::ok([
            'data' => $data,
            'fechado' => $fechado,
            'total_valor' => Format::dinheiro($r['totais']['total_valor']),
            'total_itens' => Format::quantidade($r['totais']['total_itens']),
            'total_vendas' => (int) $r['totais']['total_vendas'],
            'por_produto' => array_map(fn($p) => [
                'nome_produto' => $p['nome_produto'],
                'preco_unitario' => Format::dinheiro($p['preco_unitario']),
                'total_qtd' => Format::quantidade($p['total_qtd']),
                'total_valor' => Format::dinheiro($p['total_valor']),
            ], $r['por_produto']),
        ]);
    }
}
