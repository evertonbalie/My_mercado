<?php

namespace App\Support;

use App\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Formato único de resposta: {"data": ..., "meta": ...} ou {"error": {...}}.
 */
final class ApiResponse
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE;

    public static function ok(mixed $dados, ?array $meta = null): JsonResponse
    {
        $corpo = ['data' => $dados];
        if ($meta !== null) {
            $corpo['meta'] = $meta;
        }

        return self::json($corpo, 200);
    }

    public static function criado(mixed $dados): JsonResponse
    {
        return self::json(['data' => $dados], 201);
    }

    public static function semConteudo(): Response
    {
        return response()->noContent();
    }

    /** Lista paginada: data = itens, meta = page/per_page/total/total_pages (+ extras). */
    public static function paginado(array $itens, Paginacao $paginacao, int $total, array $metaExtra = []): JsonResponse
    {
        return self::ok($itens, $paginacao->meta($total) + $metaExtra);
    }

    public static function erro(ApiException $e): JsonResponse
    {
        $erro = ['code' => $e->codigo, 'message' => $e->getMessage()];
        if ($e->detalhes !== null) {
            $erro['details'] = $e->detalhes;
        }

        return self::json(['error' => $erro], $e->status);
    }

    private static function json(array $corpo, int $status): JsonResponse
    {
        return response()->json($corpo, $status, ['Content-Type' => 'application/json; charset=utf-8'], self::JSON_FLAGS);
    }
}
