<?php
namespace Api;

/**
 * Erro que vira resposta JSON: {"error": {"code", "message", "details"}}.
 */
final class ApiException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $codigo,
        string $mensagem,
        public readonly ?array $detalhes = null
    ) {
        parent::__construct($mensagem);
    }

    public static function requisicaoInvalida(string $mensagem, ?array $detalhes = null): self
    {
        return new self(400, 'requisicao_invalida', $mensagem, $detalhes);
    }

    public static function naoAutorizado(string $mensagem = 'API key ausente ou inválida.'): self
    {
        return new self(401, 'nao_autorizado', $mensagem);
    }

    public static function naoEncontrado(string $mensagem = 'Recurso não encontrado.'): self
    {
        return new self(404, 'nao_encontrado', $mensagem);
    }

    public static function metodoNaoPermitido(array $permitidos): self
    {
        return new self(405, 'metodo_nao_permitido', 'Método não permitido. Use: ' . implode(', ', $permitidos) . '.');
    }

    public static function conflito(string $mensagem): self
    {
        return new self(409, 'conflito', $mensagem);
    }

    /** @param array<string, string> $detalhes campo => mensagem */
    public static function validacao(array $detalhes, string $mensagem = 'Dados inválidos.'): self
    {
        return new self(422, 'validacao', $mensagem, $detalhes);
    }
}
