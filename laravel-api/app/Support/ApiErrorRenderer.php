<?php

namespace App\Support;

use App\Exceptions\ApiException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Converte qualquer exceção das rotas /api/* no formato de erro da API.
 */
final class ApiErrorRenderer
{
    public static function render(Throwable $e, Request $request): JsonResponse
    {
        if ($e instanceof ApiException) {
            return ApiResponse::erro($e);
        }

        if ($e instanceof MethodNotAllowedHttpException) {
            $allow = (string) ($e->getHeaders()['Allow'] ?? '');
            $permitidos = array_values(array_filter(array_map('trim', explode(',', $allow))));

            return ApiResponse::erro(ApiException::metodoNaoPermitido($permitidos));
        }

        if ($e instanceof NotFoundHttpException) {
            return ApiResponse::erro(ApiException::naoEncontrado(
                "Rota não encontrada: {$request->method()} /{$request->path()}"
            ));
        }

        if ($e instanceof ThrottleRequestsException) {
            $segundos = (int) ($e->getHeaders()['Retry-After'] ?? 60);

            return ApiResponse::erro(new ApiException(429, 'muitas_requisicoes',
                "Limite de requisições excedido. Tente novamente em {$segundos} segundos."))
                ->withHeaders($e->getHeaders());
        }

        if ($e instanceof HttpException) {
            return ApiResponse::erro(new ApiException($e->getStatusCode(), 'erro_http', $e->getMessage() ?: 'Erro na requisição.'));
        }

        Log::error('Erro na API', [
            'metodo' => $request->method(),
            'caminho' => $request->path(),
            'excecao' => $e::class,
            'mensagem' => $e->getMessage(),
        ]);

        $mensagem = config('mercado.debug') ? $e->getMessage() : 'Erro interno no servidor.';

        return ApiResponse::erro(new ApiException(500, 'erro_interno', $mensagem));
    }
}
