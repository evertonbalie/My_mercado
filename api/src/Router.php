<?php
namespace Api;

use PDO;

final class Router
{
    /** @var array<int, array{metodo: string, regex: string, handler: array{0: class-string, 1: string}}> */
    private array $rotas = [];

    /** @param array{0: class-string, 1: string} $handler [Controller::class, 'metodo'] */
    public function add(string $metodo, string $padrao, array $handler): void
    {
        // {id} vira grupo nomeado; {id:\d+} aceita regex própria
        $regex = preg_replace_callback(
            '#\{(\w+)(?::([^}]+))?\}#',
            fn($m) => '(?P<' . $m[1] . '>' . ($m[2] ?? '[^/]+') . ')',
            $padrao
        );
        $this->rotas[] = ['metodo' => $metodo, 'regex' => '#^' . $regex . '$#', 'handler' => $handler];
    }

    public function get(string $padrao, array $handler): void { $this->add('GET', $padrao, $handler); }
    public function post(string $padrao, array $handler): void { $this->add('POST', $padrao, $handler); }
    public function patch(string $padrao, array $handler): void { $this->add('PATCH', $padrao, $handler); }
    public function delete(string $padrao, array $handler): void { $this->add('DELETE', $padrao, $handler); }

    public function despachar(Request $req, PDO $pdo): Response
    {
        $metodosDoCaminho = [];

        foreach ($this->rotas as $rota) {
            if (!preg_match($rota['regex'], $req->caminho, $m)) {
                continue;
            }
            if ($rota['metodo'] !== $req->metodo) {
                $metodosDoCaminho[] = $rota['metodo'];
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            [$classe, $acao] = $rota['handler'];
            return (new $classe($pdo))->$acao($req, $params);
        }

        if ($metodosDoCaminho) {
            throw ApiException::metodoNaoPermitido(array_values(array_unique($metodosDoCaminho)));
        }
        throw ApiException::naoEncontrado("Rota não encontrada: {$req->metodo} {$req->caminho}");
    }
}
