<?php

namespace App\Support;

final class Paginacao
{
    public const PADRAO = 50;

    public const MAXIMO = 200;

    private function __construct(
        public readonly int $pagina,
        public readonly int $porPagina,
    ) {
    }

    /** Lê page/per_page da query string. Use junto com o Validator do controller. */
    public static function daQuery(Validator $v, int $maximo = self::MAXIMO): self
    {
        $pagina = $v->inteiro('page', min: 1, padrao: 1);
        $porPagina = $v->inteiro('per_page', min: 1, max: $maximo, padrao: self::PADRAO);

        return new self($pagina ?? 1, $porPagina ?? self::PADRAO);
    }

    public function offset(): int
    {
        return ($this->pagina - 1) * $this->porPagina;
    }

    public function meta(int $total): array
    {
        return [
            'page' => $this->pagina,
            'per_page' => $this->porPagina,
            'total' => $total,
            'total_pages' => (int) ceil($total / $this->porPagina),
        ];
    }
}
