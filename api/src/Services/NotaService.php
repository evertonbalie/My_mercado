<?php
namespace Api\Services;

use PDO;

/**
 * Fila de chaves de acesso (NF-e/NFC-e) recebidas de aplicativos externos.
 *
 * O app Android envia só a chave (44 dígitos) ou a URL do QR Code. A importação
 * dos itens continua sendo feita pelo importar.php local (SEFA + captcha);
 * esta tabela é o ponto de encontro entre o app e o importador.
 *
 * A tabela é criada automaticamente na primeira utilização.
 */
final class NotaService extends Service
{
    public const STATUS = ['pendente', 'processando', 'importada', 'erro'];
    public const TIPOS = ['nfe', 'nfce', 'desconhecido'];

    /** Modelo fiscal (posições 21-22 da chave) => tipo. */
    private const MODELOS = ['55' => 'nfe', '65' => 'nfce'];

    public function __construct(PDO $pdo)
    {
        parent::__construct($pdo);
        $this->garantirTabela();
    }

    private function garantirTabela(): void
    {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS notas_recebidas (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                chave TEXT NOT NULL UNIQUE,
                tipo TEXT NOT NULL DEFAULT 'desconhecido',
                origem TEXT,
                status TEXT NOT NULL DEFAULT 'pendente',
                mensagem TEXT,
                recebida_em DATETIME DEFAULT CURRENT_TIMESTAMP,
                processada_em DATETIME
            )"
        );
    }

    /**
     * Extrai a chave de 44 dígitos de um texto puro, chave formatada ou URL do QR Code.
     * O QR Code da NFC-e traz a chave no parâmetro "p" (ex.: p=CHAVE|2|1|...).
     */
    public static function extrairChave(string $bruto): ?string
    {
        $bruto = trim($bruto);
        if ($bruto === '') {
            return null;
        }

        // Chave pura ou formatada (espaços, pontos, traços)
        $digitos = preg_replace('/\D/', '', $bruto);
        if (strlen($digitos) === 44) {
            return $digitos;
        }

        // URL do QR Code: o parâmetro "p" começa com a chave.
        // O portal da NFC-e coloca a consulta no fragmento (#/consulta?p=...), por isso
        // olhamos tanto a query quanto o fragmento.
        $partesUrl = [parse_url($bruto, PHP_URL_QUERY)];
        $fragmento = parse_url($bruto, PHP_URL_FRAGMENT);
        if (is_string($fragmento) && ($pos = strpos($fragmento, '?')) !== false) {
            $partesUrl[] = substr($fragmento, $pos + 1);
        }

        foreach ($partesUrl as $parte) {
            if (!is_string($parte) || $parte === '') {
                continue;
            }
            parse_str($parte, $params);
            if (!empty($params['p']) && is_string($params['p'])) {
                $p = preg_replace('/\D/', '', $params['p']);
                if (strlen($p) >= 44) {
                    return substr($p, 0, 44);
                }
            }
        }

        // Qualquer sequência isolada de 44 dígitos no texto
        if (preg_match('/(?<!\d)(\d{44})(?!\d)/', $bruto, $m)) {
            return $m[1];
        }

        return null;
    }

    /** Detecta NF-e (modelo 55) ou NFC-e (modelo 65) pela própria chave. */
    public static function tipoDaChave(string $chave): string
    {
        return self::MODELOS[substr($chave, 20, 2)] ?? 'desconhecido';
    }

    /**
     * Registra uma chave recebida. É idempotente: se já existir, devolve o registro atual.
     *
     * @return array{registro: array, novo: bool}
     */
    public function receber(string $chave, ?string $origem = 'app'): array
    {
        $importada = $this->notaImportada($chave);
        $status = $importada ? 'importada' : 'pendente';

        $stmt = $this->executar(
            'INSERT OR IGNORE INTO notas_recebidas (chave, tipo, origem, status, processada_em)
             VALUES (?, ?, ?, ?, ?)',
            [$chave, self::tipoDaChave($chave), $origem, $status, $importada ? $this->agora() : null]
        );
        $novo = $stmt->rowCount() > 0;

        $registro = $this->porChave($chave);
        if ($registro === null) {
            throw new \RuntimeException('Falha ao registrar a chave na fila.');
        }

        // A chave pode ter sido importada depois que entrou na fila.
        if (!$novo && $registro['status'] !== 'importada' && $importada) {
            $this->executar(
                'UPDATE notas_recebidas SET status = ?, processada_em = ? WHERE id = ?',
                ['importada', $this->agora(), (int) $registro['id']]
            );
            $registro = $this->porChave($chave);
        }

        return ['registro' => $registro, 'novo' => $novo];
    }

    public function porId(int $id): ?array
    {
        return $this->um('SELECT * FROM notas_recebidas WHERE id = ?', [$id]);
    }

    public function porChave(string $chave): ?array
    {
        return $this->um('SELECT * FROM notas_recebidas WHERE chave = ?', [$chave]);
    }

    /**
     * @return array{0: array, 1: int} [itens, total]
     */
    public function listar(?string $status, ?string $tipo, int $limite, int $offset): array
    {
        $where = [];
        $params = [];
        if ($status !== null) {
            $where[] = 'status = :status';
            $params[':status'] = $status;
        }
        if ($tipo !== null) {
            $where[] = 'tipo = :tipo';
            $params[':tipo'] = $tipo;
        }
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $total = (int) $this->valor('SELECT COUNT(*) FROM notas_recebidas' . $whereSql, $params);
        $itens = $this->todos(
            'SELECT * FROM notas_recebidas' . $whereSql . ' ORDER BY recebida_em DESC, id DESC LIMIT :limite OFFSET :offset',
            $params + [':limite' => $limite, ':offset' => $offset]
        );

        return [$itens, $total];
    }

    /** Atualiza o status da fila. Retorna null se o registro não existir. */
    public function atualizarStatus(int $id, string $status, ?string $mensagem): ?array
    {
        if (!$this->porId($id)) {
            return null;
        }
        $processadaEm = in_array($status, ['importada', 'erro'], true) ? $this->agora() : null;
        $this->executar(
            'UPDATE notas_recebidas SET status = ?, mensagem = ?, processada_em = ? WHERE id = ?',
            [$status, $mensagem, $processadaEm, $id]
        );
        return $this->porId($id);
    }

    /** Marca como importada a chave que o importar.php acabou de processar. */
    public function marcarImportada(string $chave): void
    {
        $this->executar(
            "UPDATE notas_recebidas SET status = 'importada', mensagem = NULL, processada_em = ?
             WHERE chave = ? AND status != 'importada'",
            [$this->agora(), $chave]
        );
    }

    public function contarPorStatus(string $status): int
    {
        return (int) $this->valor('SELECT COUNT(*) FROM notas_recebidas WHERE status = ?', [$status]);
    }

    /** Uma nota é considerada importada quando existe em compras. */
    public function notaImportada(string $chave): bool
    {
        return (int) $this->valor('SELECT COUNT(*) FROM compras WHERE chave = ?', [$chave]) > 0;
    }

    private function agora(): string
    {
        return date('Y-m-d H:i:s');
    }
}
