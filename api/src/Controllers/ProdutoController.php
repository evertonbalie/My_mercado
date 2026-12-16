<?php
namespace Api\Controllers;

use Api\ApiException;
use Api\Format;
use Api\Paginacao;
use Api\Request;
use Api\Response;
use Api\Services\EstoqueService;
use Api\Services\ProdutoService;
use Api\Validator;

final class ProdutoController extends Controller
{
    /** GET /v1/produtos?busca=&codigo_barras=&com_estoque=1&page=&per_page= */
    public function index(Request $req): Response
    {
        $v = new Validator($req->query());
        $busca = $v->texto('busca', max: 100);
        $codigo = $v->codigoBarras('codigo_barras');
        $comEstoque = $v->booleano('com_estoque', false);
        $pag = Paginacao::daQuery($v);
        $v->validar();

        [$itens, $total] = (new ProdutoService($this->pdo))
            ->listar($busca, $codigo ?: null, $comEstoque, $pag->porPagina, $pag->offset());

        return Response::paginado(array_map([$this, 'produtoJson'], $itens), $pag, $total);
    }

    /** GET /v1/produtos/{id} */
    public function show(Request $req, array $params): Response
    {
        return Response::ok($this->detalhe($this->buscar($this->idDaRota($params))));
    }

    /** GET /v1/produtos/codigo/{ean} */
    public function porCodigo(Request $req, array $params): Response
    {
        $v = new Validator($params);
        $codigo = $v->codigoBarras('ean', obrigatorio: true);
        $v->validar();

        $produto = (new ProdutoService($this->pdo))->porCodigoBarras($codigo);
        if (!$produto) {
            throw ApiException::naoEncontrado("Nenhum produto com o código de barras {$codigo}.");
        }
        return Response::ok($this->detalhe($produto));
    }

    /** PATCH /v1/produtos/{id}  {preco_venda?, codigo_barras?} */
    public function update(Request $req, array $params): Response
    {
        $produto = $this->buscar($this->idDaRota($params));

        $v = new Validator($req->corpo());
        $preco = $v->numero('preco_venda', min: 0, max: 1000000);
        $codigo = $v->codigoBarras('codigo_barras');
        if (!$v->tem('preco_venda') && !$v->tem('codigo_barras')) {
            $v->erro('corpo', 'Informe preco_venda e/ou codigo_barras.');
        }
        $v->validar();

        $produtos = new ProdutoService($this->pdo);
        if ($codigo) {
            $outro = $produtos->codigoEmUso($codigo, (int) $produto['id']);
            if ($outro) {
                throw ApiException::conflito("Código de barras {$codigo} já pertence ao produto #{$outro['id']} ({$outro['nome_produto']}).");
            }
        }

        $estoque = new EstoqueService($this->pdo);
        if ($preco !== null) {
            $estoque->definirPrecoVenda($produto['nome_produto'], $preco);
        }
        if ($codigo !== null) {
            $estoque->definirCodigoBarras($produto['nome_produto'], $codigo);
        }

        return Response::ok($this->detalhe($produtos->porId((int) $produto['id'])));
    }

    /** GET /v1/produtos/{id}/lotes?todos=1 */
    public function lotes(Request $req, array $params): Response
    {
        $produto = $this->buscar($this->idDaRota($params));
        $v = new Validator($req->query());
        $todos = $v->booleano('todos', false);
        $v->validar();

        $lotes = (new EstoqueService($this->pdo))->lotes($produto['nome_produto'], apenasComSaldo: !$todos);
        return Response::ok(array_map([$this, 'loteJson'], $lotes));
    }

    /**
     * POST /v1/produtos/{id}/movimentacoes  {operacao: entrada|saida|ajuste, quantidade, validade?}
     * entrada: soma no lote da validade | ajuste: define a quantidade do lote | saida: baixa FIFO.
     */
    public function movimentar(Request $req, array $params): Response
    {
        $produto = $this->buscar($this->idDaRota($params));

        $v = new Validator($req->corpo());
        $operacao = $v->enum('operacao', ['entrada', 'saida', 'ajuste'], obrigatorio: true);
        $quantidade = $operacao === 'ajuste'
            ? $v->numero('quantidade', obrigatorio: true, min: 0, max: 1000000)
            : $v->numero('quantidade', obrigatorio: true, min: 0, max: 1000000, minExclusivo: true);
        $validade = $v->data('validade');
        if ($operacao === 'saida' && $validade !== null) {
            $v->erro('validade', 'Saída é baixada automaticamente em FIFO; não informe validade.');
        }
        $v->validar();

        $nome = $produto['nome_produto'];
        $estoque = new EstoqueService($this->pdo);
        $faltante = 0.0;

        match ($operacao) {
            'entrada' => $estoque->entrada($nome, $quantidade, $validade ?? ''),
            'ajuste' => $estoque->ajustar($nome, $quantidade, $validade ?? ''),
            'saida' => $faltante = $estoque->baixarFifo($nome, $quantidade),
        };

        return Response::criado([
            'operacao' => $operacao,
            'quantidade' => Format::quantidade($quantidade),
            'validade' => $validade,
            'quantidade_nao_baixada' => Format::quantidade($faltante),
            'produto' => $this->detalhe((new ProdutoService($this->pdo))->porId((int) $produto['id'])),
        ]);
    }

    private function buscar(int $id): array
    {
        $produto = (new ProdutoService($this->pdo))->porId($id);
        if (!$produto) {
            throw ApiException::naoEncontrado("Produto #{$id} não encontrado.");
        }
        return $produto;
    }

    /** Produto + lotes com saldo + última compra. */
    private function detalhe(array $produto): array
    {
        $lotes = (new EstoqueService($this->pdo))->lotes($produto['nome_produto']);
        $compra = (new ProdutoService($this->pdo))->ultimaCompra($produto['nome_produto']);

        return $this->produtoJson($produto) + [
            'lotes' => array_map([$this, 'loteJson'], $lotes),
            'ultima_compra' => $compra ? [
                'preco' => Format::dinheiro($compra['preco']),
                'local' => Format::texto($compra['local']),
                'data_emissao' => Format::dataHoraLocal($compra['data_emissao']),
            ] : null,
        ];
    }
}
