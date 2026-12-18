<?php
namespace Api\Services;

/**
 * Vendas do PDV e fechamento de caixa.
 *
 * Atenção: data_venda é gravada com CURRENT_TIMESTAMP (UTC). O filtro por dia usa
 * date(data_venda), exatamente como a tela vendas.php, para os números baterem.
 */
final class VendaService extends Service
{
    private const COLUNAS = 'id, nome_produto, quantidade, preco_unitario, valor_total, valor_recebido, troco, data_venda, fechado';

    /**
     * Registra a venda (uma linha por item) e baixa o estoque em FIFO, tudo numa transação.
     * O estoque pode ficar negativo, como no PDV.
     *
     * @param array<int, array{nome_produto: string, quantidade: float, preco_unitario: float}> $itens
     * @return array{ids: int[], total: float, valor_recebido: float, troco: float}
     */
    public function registrar(array $itens, float $valorRecebido, ?string $formaPagamento = null): array
    {
        $total = 0.0;
        foreach ($itens as $item) {
            $total += $item['quantidade'] * $item['preco_unitario'];
        }
        $troco = max(0, $valorRecebido - $total);
        $estoque = new EstoqueService($this->pdo);

        $formaPagamento = $formaPagamento !== null ? trim($formaPagamento) : null;
        $ids = $this->transacao(function () use ($itens, $valorRecebido, $troco, $estoque, $formaPagamento) {
            $ids = [];
            foreach ($itens as $item) {
                $params = [
                    $item['nome_produto'],
                    $item['quantidade'],
                    $item['preco_unitario'],
                    $item['quantidade'] * $item['preco_unitario'],
                    $valorRecebido,
                    $troco,
                ];
                // A coluna forma_pagamento só existe depois que a tela de vendas/lançamentos rodou a migração
                if ($formaPagamento !== null && $formaPagamento !== '') {
                    $params[] = $formaPagamento;
                    $this->executar(
                        'INSERT INTO vendas (nome_produto, quantidade, preco_unitario, valor_total, valor_recebido, troco, forma_pagamento)
                         VALUES (?, ?, ?, ?, ?, ?, ?)',
                        $params
                    );
                } else {
                    $this->executar(
                        'INSERT INTO vendas (nome_produto, quantidade, preco_unitario, valor_total, valor_recebido, troco)
                         VALUES (?, ?, ?, ?, ?, ?)',
                        $params
                    );
                }
                $ids[] = (int) $this->pdo->lastInsertId();
                $estoque->baixarFifo($item['nome_produto'], $item['quantidade'], permitirNegativo: true);
            }
            return $ids;
        });

        return ['ids' => $ids, 'total' => round($total, 2), 'valor_recebido' => $valorRecebido, 'troco' => round($troco, 2)];
    }

    /** Devolve o estoque e apaga a venda. Retorna a venda estornada ou null se não existir. */
    public function estornar(int $id): ?array
    {
        return $this->transacao(function () use ($id) {
            $venda = $this->porId($id);
            if (!$venda) {
                return null;
            }
            (new EstoqueService($this->pdo))->devolver($venda['nome_produto'], (float) $venda['quantidade']);
            $this->executar('DELETE FROM vendas WHERE id = ?', [$id]);
            return $venda;
        });
    }

    /** Marca as vendas abertas do dia como fechadas e retorna todas as vendas fechadas do dia. */
    public function fecharCaixa(string $data): array
    {
        return $this->transacao(function () use ($data) {
            $fechadas = $this->executar(
                'UPDATE vendas SET fechado = 1 WHERE date(data_venda) = ? AND fechado = 0',
                [$data]
            )->rowCount();
            $vendas = $this->todos(
                'SELECT ' . self::COLUNAS . ' FROM vendas WHERE date(data_venda) = ? AND fechado = 1 ORDER BY id ASC',
                [$data]
            );
            return ['vendas_fechadas_agora' => $fechadas, 'vendas' => $vendas];
        });
    }

    public function porId(int $id): ?array
    {
        return $this->um('SELECT ' . self::COLUNAS . ' FROM vendas WHERE id = ?', [$id]);
    }

    /** @return array{0: array, 1: int} */
    public function listar(?string $data, ?bool $fechado, int $limite, int $offset): array
    {
        [$where, $params] = $this->filtros($data, $fechado);
        $total = (int) $this->valor('SELECT COUNT(*) FROM vendas' . $where, $params);
        $itens = $this->todos('SELECT ' . self::COLUNAS . ' FROM vendas' . $where . ' ORDER BY id DESC LIMIT :limite OFFSET :offset',
            $params + [':limite' => $limite, ':offset' => $offset]);
        return [$itens, $total];
    }

    /** Totais do dia e produtos vendidos agrupados (mesmas consultas da tela vendas.php). */
    public function resumo(string $data, ?bool $fechado): array
    {
        [$where, $params] = $this->filtros($data, $fechado);
        $totais = $this->um(
            'SELECT COALESCE(SUM(valor_total), 0) AS total_valor, COALESCE(SUM(quantidade), 0) AS total_itens,
                    COUNT(id) AS total_vendas
             FROM vendas' . $where,
            $params
        );
        $porProduto = $this->todos(
            'SELECT nome_produto, preco_unitario, SUM(quantidade) AS total_qtd, SUM(valor_total) AS total_valor
             FROM vendas' . $where . '
             GROUP BY nome_produto, preco_unitario ORDER BY total_valor DESC',
            $params
        );
        return ['totais' => $totais, 'por_produto' => $porProduto];
    }

    private function filtros(?string $data, ?bool $fechado): array
    {
        $where = [];
        $params = [];
        if ($data !== null) {
            $where[] = 'date(data_venda) = :data';
            $params[':data'] = $data;
        }
        if ($fechado !== null) {
            $where[] = 'fechado = :fechado';
            $params[':fechado'] = $fechado ? 1 : 0;
        }
        return [$where ? ' WHERE ' . implode(' AND ', $where) : '', $params];
    }
}
