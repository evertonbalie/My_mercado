<?php

namespace App\Services;

/**
 * Consultas de produtos (estoque_produtos) com estoque total calculado pelos lotes.
 */
final class ProdutoService extends BaseService
{
    private const SELECT = "SELECT p.id, p.nome_produto, p.codigo_barras, p.preco_venda,
            COALESCE((SELECT SUM(l.quantidade) FROM estoque_lotes l WHERE l.nome_produto = p.nome_produto), 0) AS estoque_total
        FROM estoque_produtos p";

    /** @return array{0: array, 1: int} [itens, total] */
    public function listar(?string $busca, ?string $codigoBarras, bool $comEstoque, int $limite, int $offset): array
    {
        [$where, $params] = $this->filtros($busca, $codigoBarras);
        $base = 'SELECT * FROM (' . self::SELECT . $where . ') t' . ($comEstoque ? ' WHERE t.estoque_total > 0' : '');

        $total = (int) $this->valor("SELECT COUNT(*) FROM ({$base})", $params);
        $itens = $this->todos("{$base} ORDER BY t.nome_produto ASC LIMIT :limite OFFSET :offset",
            $params + [':limite' => $limite, ':offset' => $offset]);

        return [$itens, $total];
    }

    public function porId(int $id): ?array
    {
        return $this->um(self::SELECT . ' WHERE p.id = ?', [$id]);
    }

    public function porNome(string $nome): ?array
    {
        return $this->um(self::SELECT . ' WHERE p.nome_produto = ?', [$nome]);
    }

    public function porCodigoBarras(string $codigo): ?array
    {
        return $this->um(self::SELECT . ' WHERE p.codigo_barras = ? ORDER BY p.id LIMIT 1', [$codigo]);
    }

    /** Outro produto (id diferente) que já usa este código de barras. */
    public function codigoEmUso(string $codigo, int $exceto): ?array
    {
        return $this->um('SELECT id, nome_produto FROM estoque_produtos WHERE codigo_barras = ? AND id != ? LIMIT 1', [$codigo, $exceto]);
    }

    public function ultimaCompra(string $nome): ?array
    {
        return $this->um(
            'SELECT preco, data_emissao, local FROM compras WHERE produto = ? ORDER BY data_emissao DESC, id DESC LIMIT 1',
            [$nome]
        );
    }

    /**
     * Relatório: preço de venda x último preço de compra (mesma regra de relatorio_produtos.php).
     * @return array{0: array, 1: int, 2: array} [itens, total, resumo]
     */
    public function relatorio(?string $busca, bool $comEstoque, int $limite, int $offset): array
    {
        [$where, $params] = $this->filtros($busca, null);
        $base = "SELECT * FROM (
                SELECT p.id, p.nome_produto, p.codigo_barras, p.preco_venda,
                    COALESCE((SELECT SUM(l.quantidade) FROM estoque_lotes l WHERE l.nome_produto = p.nome_produto), 0) AS estoque_total,
                    (SELECT c.preco FROM compras c WHERE c.produto = p.nome_produto ORDER BY c.data_emissao DESC, c.id DESC LIMIT 1) AS valor_compra
                FROM estoque_produtos p {$where}
            ) t" . ($comEstoque ? ' WHERE t.estoque_total > 0' : '');

        $resumo = $this->um("SELECT COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN estoque_total > 0 THEN estoque_total * preco_venda END), 0) AS valor_estoque_venda,
                COALESCE(SUM(CASE WHEN estoque_total > 0 THEN estoque_total * valor_compra END), 0) AS valor_estoque_custo
            FROM ({$base})", $params);

        $itens = $this->todos("{$base} ORDER BY t.nome_produto ASC LIMIT :limite OFFSET :offset",
            $params + [':limite' => $limite, ':offset' => $offset]);

        return [$itens, (int) $resumo['total'], $resumo];
    }

    private function filtros(?string $busca, ?string $codigoBarras): array
    {
        $where = [];
        $params = [];
        if ($busca !== null && $busca !== '') {
            $where[] = '(p.nome_produto LIKE :busca_like OR p.codigo_barras = :busca)';
            $params[':busca_like'] = '%' . $busca . '%';
            $params[':busca'] = $busca;
        }
        if ($codigoBarras !== null && $codigoBarras !== '') {
            $where[] = 'p.codigo_barras = :codigo';
            $params[':codigo'] = $codigoBarras;
        }

        return [$where ? ' WHERE ' . implode(' AND ', $where) : '', $params];
    }
}
