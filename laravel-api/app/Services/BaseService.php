<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Base dos services. Usa a conexão do Laravel (PDO do SQLite de meus_precos.db).
 * Os helpers devolvem arrays associativos, como na API antiga.
 */
abstract class BaseService
{
    /** Executa INSERT/UPDATE/DELETE e devolve as linhas afetadas. */
    protected function executar(string $sql, array $params = []): int
    {
        return DB::connection('mercado')->affectingStatement($sql, $params);
    }

    /** @return array<int, array<string, mixed>> */
    protected function todos(string $sql, array $params = []): array
    {
        return array_map(fn ($r) => (array) $r, DB::connection('mercado')->select($sql, $params));
    }

    /** @return array<string, mixed>|null */
    protected function um(string $sql, array $params = []): ?array
    {
        $r = DB::connection('mercado')->selectOne($sql, $params);

        return $r === null ? null : (array) $r;
    }

    protected function valor(string $sql, array $params = []): mixed
    {
        $r = DB::connection('mercado')->selectOne($sql, $params);

        return $r === null ? null : array_values((array) $r)[0];
    }

    /** Transação; se já houver uma aberta, o Laravel cria um savepoint. */
    protected function transacao(callable $fn): mixed
    {
        return DB::connection('mercado')->transaction($fn);
    }

    protected function ultimoId(): int
    {
        return (int) DB::connection('mercado')->getPdo()->lastInsertId();
    }
}
