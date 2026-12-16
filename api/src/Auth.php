<?php
namespace Api;

use Api\Services\ApiKeyService;

final class Auth
{
    /** Aceita "X-API-Key: <chave>" ou "Authorization: Bearer <chave>". */
    public static function exigir(Request $req): void
    {
        $chave = $req->header('x-api-key');
        if ($chave === null && preg_match('/^Bearer\s+(.+)$/i', $req->header('authorization') ?? '', $m)) {
            $chave = $m[1];
        }
        $chave = trim((string) $chave);

        if ($chave !== '') {
            // Chaves gerenciadas pelo banco (tela api_chaves.php)
            try {
                $svc = new ApiKeyService(Database::conexao());
                $svc->migrarDoConfig((array) Config::get('api_keys', []));
                if ($svc->validar($chave)) {
                    return;
                }
            } catch (\Throwable $e) {
                // fallback para config se banco indisponível
            }

            // Compatibilidade: chaves estáticas do config.php
            foreach ((array) Config::get('api_keys', []) as $valida) {
                if ($valida !== '' && hash_equals((string) $valida, $chave)) {
                    return;
                }
            }
        }
        throw ApiException::naoAutorizado();
    }
}
