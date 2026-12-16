<?php
namespace Api\Services;

/**
 * Regras de estoque (tabela estoque_lotes).
 * Usado pela API e pelas telas gestao_estoque.php, vendas.php e api_estoque.php.
 *
 * CONTROLE POR LOTE DESLIGADO (USAR_LOTES = false): cada produto tem um único saldo,
 * guardado na linha com validade = '' ("sem validade"). A validade informada é ignorada.
 * As consultas que somam estoque_lotes continuam valendo sem mudança.
 * Para voltar a usar lotes: USAR_LOTES = true (os lotes antigos ficaram em estoque_lotes_backup).
 */
final class EstoqueService extends Service
{
    public const USAR_LOTES = false;

    /**
     * Junta todos os lotes de cada produto num saldo único (roda uma vez; depois só confere).
     * Guarda uma cópia dos lotes em estoque_lotes_backup antes de juntar.
     * @return int quantos lotes com validade foram juntados
     */
    public function consolidarLotes(): int
    {
        if (self::USAR_LOTES) {
            return 0;
        }
        $comValidade = (int) $this->valor("SELECT COUNT(*) FROM estoque_lotes WHERE validade <> ''");
        if ($comValidade === 0) {
            return 0;
        }
        return $this->transacao(function () use ($comValidade) {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS estoque_lotes_backup AS SELECT *, CURRENT_TIMESTAMP AS copiado_em FROM estoque_lotes WHERE 0');
            $this->pdo->exec("INSERT INTO estoque_lotes_backup SELECT *, CURRENT_TIMESTAMP FROM estoque_lotes WHERE validade <> ''");
            $this->pdo->exec("INSERT INTO estoque_lotes (nome_produto, validade, quantidade)
                SELECT nome_produto, '', SUM(quantidade) FROM estoque_lotes WHERE validade <> '' GROUP BY nome_produto
                ON CONFLICT(nome_produto, validade) DO UPDATE SET quantidade = quantidade + excluded.quantidade");
            $this->pdo->exec("DELETE FROM estoque_lotes WHERE validade <> ''");
            return $comValidade;
        });
    }

    private function validade(string $validade): string
    {
        return self::USAR_LOTES ? $validade : '';
    }
    public function estoqueTotal(string $nomeProduto): float
    {
        return (float) $this->valor(
            'SELECT COALESCE(SUM(quantidade), 0) FROM estoque_lotes WHERE nome_produto = ?',
            [$nomeProduto]
        );
    }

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
            [$nomeProduto, $this->validade($validade), $quantidade]
        );
    }

    /** Define a quantidade exata do lote da validade informada (cria o lote se não existir). */
    public function ajustar(string $nomeProduto, float $quantidade, string $validade = ''): void
    {
        $this->executar(
            'INSERT INTO estoque_lotes (nome_produto, validade, quantidade) VALUES (?, ?, ?)
             ON CONFLICT(nome_produto, validade) DO UPDATE SET quantidade = excluded.quantidade',
            [$nomeProduto, $this->validade($validade), $quantidade]
        );
    }

    /**
     * Baixa a quantidade em FIFO, começando pelo lote de validade mais antiga
     * (lotes sem validade, '', vêm primeiro na ordenação, como no sistema original).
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
        )->rowCount() > 0;
    }

    /** Grava o código de barras no produto e propaga para o histórico de compras. Cada código pertence a um só produto. */
    public function definirCodigoBarras(string $nomeProduto, string $codigo): bool
    {
        $codigo = trim($codigo);
        $dono = $codigo === '' ? null : $this->um(
            'SELECT nome_produto FROM estoque_produtos WHERE codigo_barras = ? AND nome_produto <> ? LIMIT 1',
            [$codigo, $nomeProduto]
        );
        if ($dono) {
            throw new \DomainException("O código de barras {$codigo} já pertence ao produto \"{$dono['nome_produto']}\".");
        }
        return $this->transacao(function () use ($nomeProduto, $codigo) {
            $ok = $this->executar(
                'UPDATE estoque_produtos SET codigo_barras = ? WHERE nome_produto = ?',
                [$codigo !== '' ? $codigo : null, $nomeProduto]
            )->rowCount() > 0;
            $this->executar('UPDATE compras SET codigo_barras = ? WHERE produto = ?', [$codigo, $nomeProduto]);
            return $ok;
        });
    }

    /** Lotes com saldo e validade até hoje + $dias (inclui os já vencidos). */
    public function vencendo(int $dias): array
    {
        $limite = (new \DateTimeImmutable('today'))->modify("+{$dias} days")->format('Y-m-d');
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
        if (!$validade) {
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
