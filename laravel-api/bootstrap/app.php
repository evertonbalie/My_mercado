<?php

use App\Http\Middleware\ExigirApiKey;
use App\Support\ApiErrorRenderer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['api.key' => ExigirApiKey::class]);
        // A autenticação roda antes do limitador, que conta as requisições por token
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: ExigirApiKey::class);

        // Painel: visitante vai para o login; logado que abre o login vai para o painel
        $middleware->redirectGuestsTo('/admin/login');
        $middleware->redirectUsersTo('/admin');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Erros das rotas /api/* saem no formato {"error": {code, message, details}}
        $exceptions->render(fn (\Throwable $e, Request $request) => $request->is('api/*')
            ? ApiErrorRenderer::render($e, $request)
            : null);
    })->create();
