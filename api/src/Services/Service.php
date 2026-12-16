<?php
namespace Api\Services;

use PDO;
use PDOStatement;

/**
 * Base dos Services. Recebe o PDO de fora para funcionar tanto na API
 * quanto nas telas antigas, que abrem a própria conexão.
 */
abstract class Service
{
    public function __construct(protected readonly PDO $pdo)
    {
    }

    /** Executa com bind tipado (int vira PARAM_INT, necessário para LIMIT/OFFSET). */
    protected function executar(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $nome => $valor) {
            $chave = is_int($nome) ? $nome + 1 : $nome;
            $tipo = match (true) {
                is_int($valor) => PDO::PARAM_INT,
                is_bool($valor) => PDO::PARAM_BOOL,
                $valor === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($chave, $valor, $tipo);
        }
        $stmt->execute();
        return $stmt;
    }

    protected function todos(string $sql, array $params = []): array
    {
        return $this->executar($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    protected function um(string $sql, array $params = []): ?array
    {
        return $this->executar($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    protected function valor(string $sql, array $params = []): mixed
    {
        return $this->executar($sql, $params)->fetchColumn();
    }

    /** Roda dentro de uma transação. Se já houver uma aberta, só participa dela. */
    protected function transacao(callable $fn): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $fn();
        }
        $this->pdo->beginTransaction();
        try {
            $resultado = $fn();
            $this->pdo->commit();
            return $resultado;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
