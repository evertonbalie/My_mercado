<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Support\Format;
use App\Services\EstoqueService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

abstract class ApiController extends Controller
{
    protected function idDaRota(string $valor, string $nome = 'id'): int
    {
        $id = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw ApiException::requisicaoInvalida("Parâmetro '{$nome}' deve ser um inteiro positivo.");
        }

        return $id;
    }

    /**
     * Corpo da requisição: JSON ou formulário (application/x-www-form-urlencoded / multipart).
     *
     * @return array<string, mixed>
     */
    protected function corpo(Request $req): array
    {
        $tipo = strtolower((string) $req->header('Content-Type'));

        if (str_contains($tipo, 'application/json') || ($tipo === '' && $req->getContent() !== '')) {
            $bruto = (string) $req->getContent();
            if (trim($bruto) === '') {
                return [];
            }
            $dados = json_decode($bruto, true);
            if (! is_array($dados)) {
                throw ApiException::requisicaoInvalida('JSON inválido no corpo da requisição: ' . json_last_error_msg() . '.');
            }

            return $dados;
        }

        return $req->request->all();
    }

    // ---- Representações JSON compartilhadas entre controllers ----

    protected function produtoJson(array $p): array
    {
        return [
            'id' => (int) $p['id'],
            'nome_produto' => $p['nome_produto'],
            'codigo_barras' => Format::texto($p['codigo_barras'] ?? null),
            'preco_venda' => Format::dinheiro($p['preco_venda']) ?? 0.0,
            'estoque_total' => Format::quantidade($p['estoque_total'] ?? 0),
        ];
    }

    protected function loteJson(array $l): array
    {
        $validade = Format::data($l['validade']);

        return [
            'id' => (int) $l['id'],
            'validade' => $validade,
            'quantidade' => Format::quantidade($l['quantidade']),
        ] + EstoqueService::situacaoValidade($validade);
    }

    protected function compraJson(array $c): array
    {
        $quantidade = Format::quantidade($c['quantidade']);
        $preco = Format::dinheiro($c['preco']);

        return [
            'id' => (int) $c['id'],
            'produto' => $c['produto'],
            'produto_id' => Format::inteiro($c['produto_id'] ?? null),
            'codigo_barras' => Format::texto($c['codigo_barras']),
            'preco' => $preco,
            'quantidade' => $quantidade,
            'unidade' => Format::texto($c['unidade']),
            'valor_total' => ($quantidade !== null && $preco !== null) ? round($quantidade * $preco, 2) : null,
            'preco_venda_atual' => Format::dinheiro($c['preco_venda'] ?? null),
            'local' => Format::texto($c['local']),
            'chave' => Format::texto($c['chave']),
            'numero_nota' => Format::texto($c['numero_nota']),
            'data_emissao' => Format::dataHoraLocal($c['data_emissao']),
            'data_importacao' => Format::dataHoraLocal($c['data_importacao']),
            'status' => Format::texto($c['status'] ?? null),
        ];
    }

    protected function vendaJson(array $v): array
    {
        return [
            'id' => (int) $v['id'],
            'nome_produto' => $v['nome_produto'],
            'quantidade' => Format::quantidade($v['quantidade']),
            'preco_unitario' => Format::dinheiro($v['preco_unitario']),
            'valor_total' => Format::dinheiro($v['valor_total']),
            'valor_recebido' => Format::dinheiro($v['valor_recebido']) ?? 0.0,
            'troco' => Format::dinheiro($v['troco']) ?? 0.0,
            'data_venda' => Format::dataHoraUtc($v['data_venda']),
            'fechado' => (bool) $v['fechado'],
        ];
    }
}
