<?php

namespace App\Services;

/**
 * Histórico de compras (itens das NFC-e importadas) e estatísticas de preço de custo.
 */
final class CompraService extends BaseService
{
    public const ORDENACAO = ['data_emissao', 'data_importacao', 'produto', 'preco', 'local', 'id'];

    private const SELECT = 'SELECT c.*, p.id AS produto_id, p.preco_venda
        FROM compras c LEFT JOIN estoque_produtos p ON p.nome_produto = c.produto';

    /**
     * @param array{produto?: ?string, local?: ?string, chave?: ?string, codigo_barras?: ?string,
     *              data_inicio?: ?string, data_fim?: ?string} $filtros
     * @return array{0: array, 1: int}
     */
    public function listar(array $filtros, string $ordem, string $direcao, int $limite, int $offset): array
    {
        $where = [];
        $params = [];
        if (! empty($filtros['produto'])) {
            $where[] = 'c.produto LIKE :produto';
            $params[':produto'] = '%' . $filtros['produto'] . '%';
        }
        if (! empty($filtros['local'])) {
            $where[] = 'c.local LIKE :local';
            $params[':local'] = '%' . $filtros['local'] . '%';
        }
        if (! empty($filtros['chave'])) {
            $where[] = 'c.chave = :chave';
            $params[':chave'] = $filtros['chave'];
        }
        if (! empty($filtros['codigo_barras'])) {
            $where[] = 'c.codigo_barras = :codigo';
            $params[':codigo'] = $filtros['codigo_barras'];
        }
        // data_emissao é texto "AAAA-MM-DD HH:MM:SS"; comparação de texto funciona para o intervalo
        if (! empty($filtros['data_inicio'])) {
            $where[] = 'c.data_emissao >= :inicio';
            $params[':inicio'] = $filtros['data_inicio'] . ' 00:00:00';
        }
        if (! empty($filtros['data_fim'])) {
            $where[] = 'c.data_emissao <= :fim';
            $params[':fim'] = $filtros['data_fim'] . ' 23:59:59';
        }
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        // $ordem e $direcao chegam validados por whitelist no controller
        $ordem = in_array($ordem, self::ORDENACAO, true) ? $ordem : 'data_emissao';
        $direcao = $direcao === 'asc' ? 'ASC' : 'DESC';

        $total = (int) $this->valor('SELECT COUNT(*) FROM compras c' . $whereSql, $params);
        $itens = $this->todos(self::SELECT . $whereSql . " ORDER BY c.{$ordem} {$direcao}, c.id {$direcao} LIMIT :limite OFFSET :offset",
            $params + [':limite' => $limite, ':offset' => $offset]);

        return [$itens, $total];
    }

    public function porId(int $id): ?array
    {
        return $this->um(self::SELECT . ' WHERE c.id = ?', [$id]);
    }

    public function itensDaNota(string $chave): array
    {
        return $this->todos(self::SELECT . ' WHERE c.chave = ? ORDER BY c.id ASC', [$chave]);
    }

    public function estatisticas(string $termo): array
    {
        return $this->um(
            'SELECT MIN(preco) AS minimo, AVG(preco) AS media, MAX(preco) AS maximo, COUNT(*) AS qtd
             FROM compras WHERE produto LIKE ?',
            ['%' . $termo . '%']
        );
    }

    public function historico(string $termo): array
    {
        return $this->todos(
            'SELECT id, produto, preco, local, data_emissao, data_importacao
             FROM compras WHERE produto LIKE ? ORDER BY data_importacao ASC, id ASC',
            ['%' . $termo . '%']
        );
    }

    public function melhoresPrecos(string $termo, int $limite): array
    {
        return $this->todos(
            self::SELECT . ' WHERE c.produto LIKE ? ORDER BY c.preco ASC, c.data_emissao DESC LIMIT ?',
            ['%' . $termo . '%', $limite]
        );
    }
}
