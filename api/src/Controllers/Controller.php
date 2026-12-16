<?php
namespace Api\Controllers;

use Api\ApiException;
use Api\Format;
use Api\Services\EstoqueService;
use PDO;

abstract class Controller
{
    public function __construct(protected readonly PDO $pdo)
    {
    }

    protected function idDaRota(array $params, string $nome = 'id'): int
    {
        $id = filter_var($params[$nome] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw ApiException::requisicaoInvalida("Parâmetro '{$nome}' deve ser um inteiro positivo.");
        }
        return $id;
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
