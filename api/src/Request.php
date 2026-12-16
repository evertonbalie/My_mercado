<?php
namespace Api;

final class Request
{
    private ?array $corpo = null;

    private function __construct(
        public readonly string $metodo,
        public readonly string $caminho,
        private readonly array $query,
        private readonly array $headers
    ) {
    }

    public static function capturar(): self
    {
        $metodo = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $caminho = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $caminho = rawurldecode($caminho);

        // Remove o prefixo onde a API está instalada (ex.: /My_mercado/api ou /api)
        $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        if ($base !== '' && str_starts_with($caminho, $base)) {
            $caminho = substr($caminho, strlen($base));
        }
        if (str_starts_with($caminho, '/index.php')) {
            $caminho = substr($caminho, strlen('/index.php'));
        }
        $caminho = '/' . trim($caminho, '/');

        $headers = [];
        foreach ($_SERVER as $chave => $valor) {
            if (str_starts_with($chave, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($chave, 5)))] = $valor;
            }
        }
        if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && !isset($headers['authorization'])) {
            $headers['authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        return new self($metodo, $caminho, $_GET, $headers);
    }

    public function header(string $nome): ?string
    {
        return $this->headers[strtolower($nome)] ?? null;
    }

    public function query(): array
    {
        return $this->query;
    }

    /** Corpo da requisição: JSON ou formulário (application/x-www-form-urlencoded / multipart). */
    public function corpo(): array
    {
        if ($this->corpo !== null) {
            return $this->corpo;
        }

        $tipo = strtolower($this->header('content-type') ?? '');
        $bruto = file_get_contents('php://input') ?: '';

        if (str_contains($tipo, 'application/json') || ($tipo === '' && $bruto !== '')) {
            if (trim($bruto) === '') {
                return $this->corpo = [];
            }
            $dados = json_decode($bruto, true);
            if (!is_array($dados)) {
                throw ApiException::requisicaoInvalida('JSON inválido no corpo da requisição: ' . json_last_error_msg() . '.');
            }
            return $this->corpo = $dados;
        }

        return $this->corpo = $_POST;
    }
}
