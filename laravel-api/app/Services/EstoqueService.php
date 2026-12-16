<?php

namespace App\Services;

use DateTimeImmutable;

/**
 * Regras de estoque por lote (tabela estoque_lotes).
 * Lote "sem validade" é gravado com validade = '' (comportamento original do sistema).
 */
final class EstoqueService extends BaseService
{
    public function lotes(string $nomeProduto, bool $apenasComSaldo = true): array
    {
        $sql = 'SELECT id, nome_produto, validade, quantidade FROM estoque_lotes WHERE nome_produto = ?'
            . ($apenasComSaldo ? ' AND quantidade > 0' : '')
            . ' ORDER BY validade ASC, id ASC';

        return $this->todos($sql, [$nomeProduto]);
    }

    /** Soma a quantidade no lote da validade informada (cria o lote se não existir). */
    public function entrada(string $nomeProduto, float $quantidade, string $validade = ''): void
    {
        $this->executar(
            'INSERT INTO estoque_lotes (nome_produto, validade, quantidade) VALUES (?, ?, ?)
             ON CONFLICT(nome_produto, validade) DO UPDATE SET quantidade = quantidade + excluded.quantidade',
            [$nomeProduto, $validade, $quantidade]
        );
    }

    /** Define a quantidade exata do lote da validade informada (cria o lote se não existir). */
    public function ajustar(string $nomeProduto, float $quantidade, string $validade = ''): void
    {
        $this->executar(
            'INSERT INTO estoque_lotes (nome_produto, validade, quantidade) VALUES (?, ?, ?)
             ON CONFLICT(nome_produto, validade) DO UPDATE SET quantidade = excluded.quantidade',
            [$nomeProduto, $validade, $quantidade]
        );
    }

    /**
     * Baixa a quantidade em FIFO, começando pelo lote de validade mais antiga.
     *
     * @param bool $permitirNegativo true = comportamento do PDV: o que faltar é descontado
     *                               do último lote (ou de um lote sem validade), deixando saldo negativo.
     * @return float quantidade que não pôde ser baixada (sempre 0 quando $permitirNegativo).
     */
    public function baixarFifo(string $nomeProduto, float $quantidade, bool $permitirNegativo = false): float
    {
        return $this->transacao(function () use ($nomeProduto, $quantidade, $permitirNegativo) {
            $lotes = $this->lotes($nomeProduto, apenasComSaldo: true);
            $restante = $quantidade;

            foreach ($lotes as $lote) {
                if ($restante <= 0) {
                    break;
                }
                $baixa = min((float) $lote['quantidade'], $restante);
                $this->executar('UPDATE estoque_lotes SET quantidade = quantidade - ? WHERE id = ?', [$baixa, (int) $lote['id']]);
                $restante -= $baixa;
            }

            if ($restante > 0 && $permitirNegativo) {
                if ($lotes) {
                    $ultimo = end($lotes);
                    $this->executar('UPDATE estoque_lotes SET quantidade = quantidade - ? WHERE id = ?', [$restante, (int) $ultimo['id']]);
                } else {
                    $this->entrada($nomeProduto, -$restante, '');
                }
                $restante = 0;
            }

            return max(0, round($restante, 3));
        });
    }

    /** Devolve quantidade ao estoque (estorno): soma no lote de validade mais distante. */
    public function devolver(string $nomeProduto, float $quantidade): void
    {
        $lote = $this->um(
            'SELECT id FROM estoque_lotes WHERE nome_produto = ? ORDER BY validade DESC LIMIT 1',
            [$nomeProduto]
        );
        if ($lote) {
            $this->executar('UPDATE estoque_lotes SET quantidade = quantidade + ? WHERE id = ?', [$quantidade, (int) $lote['id']]);
        } else {
            $this->entrada($nomeProduto, $quantidade, '');
        }
    }

    public function definirPrecoVenda(string $nomeProduto, float $preco): bool
    {
        return $this->executar(
            'UPDATE estoque_produtos SET preco_venda = ? WHERE nome_produto = ?',
            [$preco, $nomeProduto]
        ) > 0;
    }

    /** Grava o código de barras no produto e propaga para o histórico de compras. */
    public function definirCodigoBarras(string $nomeProduto, string $codigo): bool
    {
        return $this->transacao(function () use ($nomeProduto, $codigo) {
            $ok = $this->executar(
                'UPDATE estoque_produtos SET codigo_barras = ? WHERE nome_produto = ?',
                [$codigo, $nomeProduto]
            ) > 0;
            $this->executar('UPDATE compras SET codigo_barras = ? WHERE produto = ?', [$codigo, $nomeProduto]);

            return $ok;
        });
    }

    /** Lotes com saldo e validade até hoje + $dias (inclui os já vencidos). */
    public function vencendo(int $dias): array
    {
        $limite = (new DateTimeImmutable('today'))->modify("+{$dias} days")->format('Y-m-d');

        return $this->todos(
            "SELECT l.id, l.nome_produto, l.validade, l.quantidade, p.id AS produto_id
             FROM estoque_lotes l
             LEFT JOIN estoque_produtos p ON p.nome_produto = l.nome_produto
             WHERE l.validade != '' AND l.validade <= ? AND l.quantidade > 0
             ORDER BY l.validade ASC, l.nome_produto ASC",
            [$limite]
        );
    }

    /** Dias até vencer e faixa usada no painel de validade (vencido / 30 / 60 / 90 dias). */
    public static function situacaoValidade(?string $validade): array
    {
        if (! $validade) {
            return ['dias_para_vencer' => null, 'situacao' => 'sem_validade'];
        }
        $dias = (int) floor((strtotime($validade) - strtotime(date('Y-m-d'))) / 86400);
        $situacao = match (true) {
            $dias < 0 => 'vencido',
            $dias <= 30 => 'vence_em_30_dias',
            $dias <= 60 => 'vence_em_60_dias',
            $dias <= 90 => 'vence_em_90_dias',
            default => 'ok',
        };

        return ['dias_para_vencer' => $dias, 'situacao' => $situacao];
    }
}
