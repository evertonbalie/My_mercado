<?php
namespace Api\Services;

use PDO;

final class ApiKeyService extends Service
{
    public function __construct(PDO $pdo)
    {
        parent::__construct($pdo);
        $this->garantirTabela();
    }

    private function garantirTabela(): void
    {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS api_chaves (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nome TEXT NOT NULL,
                chave TEXT NOT NULL UNIQUE,
                ativa INTEGER NOT NULL DEFAULT 1,
                criada_em DATETIME DEFAULT CURRENT_TIMESTAMP,
                ultimo_uso_em DATETIME
            )"
        );
    }

    public function listar(): array
    {
        return $this->todos('SELECT id, nome, chave, ativa, criada_em, ultimo_uso_em FROM api_chaves ORDER BY id DESC');
    }

    public function criar(string $nome): array
    {
        $nome = trim($nome);
        if ($nome === '') {
            $nome = 'Chave sem nome';
        }
        $chave = bin2hex(random_bytes(24));
        $this->executar('INSERT INTO api_chaves (nome, chave, ativa) VALUES (?, ?, 1)', [$nome, $chave]);
        return $this->buscar((int) $this->pdo->lastInsertId());
    }

    public function buscar(int $id): ?array
    {
        return $this->um('SELECT id, nome, chave, ativa, criada_em, ultimo_uso_em FROM api_chaves WHERE id = ?', [$id]);
    }

    public function alternar(int $id): ?array
    {
        $this->executar('UPDATE api_chaves SET ativa = CASE WHEN ativa = 1 THEN 0 ELSE 1 END WHERE id = ?', [$id]);
        return $this->buscar($id);
    }

    public function renomear(int $id, string $nome): ?array
    {
        $nome = trim($nome);
        if ($nome === '') {
            return $this->buscar($id);
        }
        $this->executar('UPDATE api_chaves SET nome = ? WHERE id = ?', [$nome, $id]);
        return $this->buscar($id);
    }

    public function excluir(int $id): void
    {
        $this->executar('DELETE FROM api_chaves WHERE id = ?', [$id]);
    }

    public function validar(string $chave): bool
    {
        $row = $this->um('SELECT id FROM api_chaves WHERE chave = ? AND ativa = 1 LIMIT 1', [$chave]);
        if (!$row) {
            return false;
        }
        $this->executar("UPDATE api_chaves SET ultimo_uso_em = datetime('now','localtime') WHERE id = ?", [(int) $row['id']]);
        return true;
    }

    /** Migra chaves do config.php para o banco (uma vez, sem duplicar). */
    public function migrarDoConfig(array $chaves): void
    {
        foreach ($chaves as $i => $chave) {
            $chave = trim((string) $chave);
            if ($chave === '') {
                continue;
            }
            $existe = $this->um('SELECT id FROM api_chaves WHERE chave = ? LIMIT 1', [$chave]);
            if (!$existe) {
                $nome = $i === 0 ? 'Chave padrão (migrada do config)' : 'Chave migrada ' . ($i + 1);
                $this->executar('INSERT INTO api_chaves (nome, chave, ativa) VALUES (?, ?, 1)', [$nome, $chave]);
            }
        }
    }
}
