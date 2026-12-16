<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Services\EstoqueService;
use App\Services\ProdutoService;
use App\Support\ApiResponse;
use App\Support\Format;
use App\Support\Paginacao;
use App\Support\Validator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ProdutoController extends ApiController
{
    /** GET /api/v1/produtos?busca=&codigo_barras=&com_estoque=1&page=&per_page= */
    public function index(Request $req): JsonResponse
    {
        $v = new Validator($req->query());
        $busca = $v->texto('busca', max: 100);
        $codigo = $v->codigoBarras('codigo_barras');
        $comEstoque = $v->booleano('com_estoque', false);
        $pag = Paginacao::daQuery($v);
        $v->validar();

        [$itens, $total] = (new ProdutoService)
            ->listar($busca, $codigo ?: null, $comEstoque, $pag->porPagina, $pag->offset());

        return ApiResponse::paginado(array_map(fn ($p) => $this->produtoJson($p), $itens), $pag, $total);
    }

    /** GET /api/v1/produtos/{id} */
    public function show(string $id): JsonResponse
    {
        return ApiResponse::ok($this->detalhe($this->buscar($this->idDaRota($id))));
    }

    /** GET /api/v1/produtos/codigo/{ean} */
    public function porCodigo(string $ean): JsonResponse
    {
        $v = new Validator(['ean' => $ean]);
        $codigo = $v->codigoBarras('ean', obrigatorio: true);
        $v->validar();

        $produto = (new ProdutoService)->porCodigoBarras($codigo);
        if (! $produto) {
            throw ApiException::naoEncontrado("Nenhum produto com o código de barras {$codigo}.");
        }

        return ApiResponse::ok($this->detalhe($produto));
    }

    /** PATCH /api/v1/produtos/{id}  {preco_venda?, codigo_barras?} */
    public function update(Request $req, string $id): JsonResponse
    {
        $produto = $this->buscar($this->idDaRota($id));

        $corpo = $this->corpo($req);
        $v = new Validator($corpo);
        $preco = $v->numero('preco_venda', min: 0, max: 1000000);
        $codigo = $v->codigoBarras('codigo_barras');
        if (! $v->tem('preco_venda') && ! $v->tem('codigo_barras')) {
            $v->erro('corpo', 'Informe preco_venda e/ou codigo_barras.');
        }
        $v->validar();

        $produtos = new ProdutoService;
        if ($codigo) {
            $outro = $produtos->codigoEmUso($codigo, (int) $produto['id']);
            if ($outro) {
                throw ApiException::conflito("Código de barras {$codigo} já pertence ao produto #{$outro['id']} ({$outro['nome_produto']}).");
            }
        }

        $estoque = new EstoqueService;
        if ($preco !== null) {
            $estoque->definirPrecoVenda($produto['nome_produto'], $preco);
        }
        if ($codigo !== null) {
            $estoque->definirCodigoBarras($produto['nome_produto'], $codigo);
        }

        return ApiResponse::ok($this->detalhe($produtos->porId((int) $produto['id'])));
    }

    /** GET /api/v1/produtos/{id}/lotes?todos=1 */
    public function lotes(Request $req, string $id): JsonResponse
    {
        $produto = $this->buscar($this->idDaRota($id));
        $v = new Validator($req->query());
        $todos = $v->booleano('todos', false);
        $v->validar();

        $lotes = (new EstoqueService)->lotes($produto['nome_produto'], apenasComSaldo: ! $todos);

        return ApiResponse::ok(array_map(fn ($l) => $this->loteJson($l), $lotes));
    }

    /**
     * POST /api/v1/produtos/{id}/movimentacoes  {operacao: entrada|saida|ajuste, quantidade, validade?}
     * entrada: soma no lote da validade | ajuste: define a quantidade do lote | saida: baixa FIFO.
     */
    public function movimentar(Request $req, string $id): JsonResponse
    {
        $produto = $this->buscar($this->idDaRota($id));

        $v = new Validator($this->corpo($req));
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
        $estoque = new EstoqueService;
        $faltante = 0.0;

        match ($operacao) {
            'entrada' => $estoque->entrada($nome, $quantidade, $validade ?? ''),
            'ajuste' => $estoque->ajustar($nome, $quantidade, $validade ?? ''),
            'saida' => $faltante = $estoque->baixarFifo($nome, $quantidade),
        };

        return ApiResponse::criado([
            'operacao' => $operacao,
            'quantidade' => Format::quantidade($quantidade),
            'validade' => $validade,
            'quantidade_nao_baixada' => Format::quantidade($faltante),
            'produto' => $this->detalhe((new ProdutoService)->porId((int) $produto['id'])),
        ]);
    }

    private function buscar(int $id): array
    {
        $produto = (new ProdutoService)->porId($id);
        if (! $produto) {
            throw ApiException::naoEncontrado("Produto #{$id} não encontrado.");
        }

        return $produto;
    }

    /** Produto + lotes com saldo + última compra. */
    private function detalhe(array $produto): array
    {
        $lotes = (new EstoqueService)->lotes($produto['nome_produto']);
        $compra = (new ProdutoService)->ultimaCompra($produto['nome_produto']);

        return $this->produtoJson($produto) + [
            'lotes' => array_map(fn ($l) => $this->loteJson($l), $lotes),
            'ultima_compra' => $compra ? [
                'preco' => Format::dinheiro($compra['preco']),
                'local' => Format::texto($compra['local']),
                'data_emissao' => Format::dataHoraLocal($compra['data_emissao']),
            ] : null,
        ];
    }
}
