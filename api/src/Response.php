<?php
namespace Api;

final class Response
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE;

    private function __construct(
        public readonly int $status,
        private readonly ?array $corpo
    ) {
    }

    /** 200 com {"data": ..., "meta": ...} */
    public static function ok(mixed $dados, ?array $meta = null): self
    {
        $corpo = ['data' => $dados];
        if ($meta !== null) {
            $corpo['meta'] = $meta;
        }
        return new self(200, $corpo);
    }

    public static function criado(mixed $dados): self
    {
        return new self(201, ['data' => $dados]);
    }

    public static function semConteudo(): self
    {
        return new self(204, null);
    }

    /** Lista paginada: data = itens, meta = page/per_page/total/total_pages (+ extras). */
    public static function paginado(array $itens, Paginacao $paginacao, int $total, array $metaExtra = []): self
    {
        return self::ok($itens, $paginacao->meta($total) + $metaExtra);
    }

    public static function erro(ApiException $e): self
    {
        $erro = ['code' => $e->codigo, 'message' => $e->getMessage()];
        if ($e->detalhes !== null) {
            $erro['details'] = $e->detalhes;
        }
        return new self($e->status, ['error' => $erro]);
    }

    public function enviar(): void
    {
        http_response_code($this->status);
        if ($this->corpo === null) {
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($this->corpo, self::JSON_FLAGS);
    }
}
