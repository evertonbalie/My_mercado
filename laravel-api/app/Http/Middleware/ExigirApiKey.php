<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autentica as rotas /api/v1/* (exceto o health).
 *
 * Aceita o token em "Authorization: Bearer <token>" (recomendado) ou "X-API-Key: <token>".
 *
 * 1. Tokens emitidos pelo painel /admin (Laravel Sanctum). No banco fica só o hash SHA-256;
 *    o token tem validade, permissões (leitura/escrita) e registro de último uso.
 * 2. Chaves estáticas de API_KEYS no .env, com acesso total. Use só em testes e automações
 *    locais: não expiram, não têm permissões e não aparecem no painel.
 *
 * GET/HEAD exigem a permissão "leitura"; POST/PATCH/DELETE exigem "escrita".
 */
final class ExigirApiKey
{
    /** Atributo da requisição com a identificação do cliente (usado pelo limitador de requisições). */
    public const CLIENTE = 'api_cliente';

    public function handle(Request $request, Closure $next): Response
    {
        $chave = trim((string) ($request->bearerToken() ?? $request->header('X-API-Key') ?? ''));
        if ($chave === '') {
            throw ApiException::naoAutorizado();
        }

        foreach ((array) config('mercado.api_keys', []) as $estatica) {
            if ($estatica !== '' && hash_equals((string) $estatica, $chave)) {
                $request->attributes->set(self::CLIENTE, 'chave-estatica');

                return $next($request);
            }
        }

        $token = PersonalAccessToken::findToken($chave);
        if (! $token || ($token->expires_at !== null && $token->expires_at->isPast())) {
            throw ApiException::naoAutorizado();
        }

        $permissao = $request->isMethodSafe() ? 'leitura' : 'escrita';
        if (! $token->can($permissao)) {
            throw ApiException::proibido("Este token não tem a permissão '{$permissao}'.");
        }

        // Grava o último uso no máximo uma vez por minuto, para não escrever no banco a cada requisição
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->save();
        }

        $request->attributes->set(self::CLIENTE, 'token:' . $token->getKey());
        $request->setUserResolver(fn () => $token->tokenable);

        return $next($request);
    }
}
