<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;

/**
 * Documentação da API no navegador:
 *   /docs                docs/API.md renderizado
 *   /docs/swagger        Swagger UI com o openapi.yaml
 *   /docs/openapi.yaml   e /docs/requests.http (arquivos brutos)
 * Desative com API_DOCS=false no .env.
 */
final class DocsController extends Controller
{
    public function __construct()
    {
        abort_unless(config('mercado.docs'), 404);
    }

    public function api(): Response
    {
        $html = Str::markdown(
            (string) file_get_contents(base_path('docs/API.md')),
            ['heading_permalink' => [
                'insert' => 'none',
                'apply_id_to_heading' => true,
                'id_prefix' => '',
                'fragment_prefix' => '',
            ]],
            [new HeadingPermalinkExtension],
        );

        // Os links relativos do API.md apontam para arquivos da pasta docs/
        $html = str_replace(
            ['href="openapi.yaml"', 'href="requests.http"'],
            ['href="' . url('docs/openapi.yaml') . '"', 'href="' . url('docs/requests.http') . '"'],
            $html,
        );

        return response()->view('docs.api', ['conteudo' => $html]);
    }

    public function swagger(): Response
    {
        return response()->view('docs.swagger', ['spec' => url('docs/openapi.yaml')]);
    }

    public function arquivo(string $arquivo): Response
    {
        $conteudo = (string) file_get_contents(base_path('docs/' . $arquivo));

        if ($arquivo === 'openapi.yaml' && ! str_contains($conteudo, 'url: ' . url('api') . "\n")) {
            // Primeiro servidor = o endereço por onde a página foi aberta (funciona também pelo IP da rede)
            $conteudo = preg_replace(
                '/^servers:\R/m',
                "servers:\n  - url: " . url('api') . "\n    description: Este servidor\n",
                $conteudo,
                1,
            );
        }

        return response($conteudo, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
