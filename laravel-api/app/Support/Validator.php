<?php

namespace App\Support;

use App\Exceptions\ApiException;
use DateTimeImmutable;

/**
 * Validação simples que acumula erros por campo e lança 422 em validar().
 *
 *   $v = new Validator($req->all());
 *   $qtd = $v->numero('quantidade', obrigatorio: true, min: 0);
 *   $v->validar();
 */
final class Validator
{
    /** @var array<string, string> */
    private array $erros = [];

    public function __construct(private readonly array $dados)
    {
    }

    public function tem(string $campo): bool
    {
        return array_key_exists($campo, $this->dados);
    }

    private function vazio(string $campo): bool
    {
        $v = $this->dados[$campo] ?? null;

        return $v === null || (is_string($v) && trim($v) === '');
    }

    private function faltando(string $campo, bool $obrigatorio): bool
    {
        if ($this->vazio($campo)) {
            if ($obrigatorio) {
                $this->erros[$campo] = 'Campo obrigatório.';
            }

            return true;
        }

        return false;
    }

    public function erro(string $campo, string $mensagem): void
    {
        $this->erros[$campo] = $mensagem;
    }

    public function texto(string $campo, bool $obrigatorio = false, int $min = 0, int $max = 255): ?string
    {
        if ($this->faltando($campo, $obrigatorio)) {
            return null;
        }
        $v = $this->dados[$campo];
        if (! is_string($v) && ! is_int($v) && ! is_float($v)) {
            $this->erros[$campo] = 'Deve ser um texto.';

            return null;
        }
        $v = trim((string) $v);
        $tam = mb_strlen($v);
        if ($tam < $min) {
            $this->erros[$campo] = "Deve ter pelo menos {$min} caracteres.";
        } elseif ($tam > $max) {
            $this->erros[$campo] = "Deve ter no máximo {$max} caracteres.";
        }

        return $v;
    }

    public function inteiro(string $campo, bool $obrigatorio = false, ?int $min = null, ?int $max = null, ?int $padrao = null): ?int
    {
        if ($this->faltando($campo, $obrigatorio)) {
            return $padrao;
        }
        $v = filter_var($this->dados[$campo], FILTER_VALIDATE_INT);
        if ($v === false) {
            $this->erros[$campo] = 'Deve ser um número inteiro.';

            return $padrao;
        }
        if (($min !== null && $v < $min) || ($max !== null && $v > $max)) {
            $this->erros[$campo] = $this->faixa($min, $max);

            return $padrao;
        }

        return $v;
    }

    public function numero(string $campo, bool $obrigatorio = false, ?float $min = null, ?float $max = null, bool $minExclusivo = false): ?float
    {
        if ($this->faltando($campo, $obrigatorio)) {
            return null;
        }
        $bruto = $this->dados[$campo];
        if (is_string($bruto)) {
            $bruto = str_replace(',', '.', trim($bruto));
        }
        if (is_bool($bruto) || ! is_numeric($bruto)) {
            $this->erros[$campo] = 'Deve ser um número.';

            return null;
        }
        $v = (float) $bruto;
        if ($min !== null && ($minExclusivo ? $v <= $min : $v < $min)) {
            $this->erros[$campo] = $minExclusivo ? "Deve ser maior que {$min}." : "Deve ser maior ou igual a {$min}.";

            return null;
        }
        if ($max !== null && $v > $max) {
            $this->erros[$campo] = "Deve ser menor ou igual a {$max}.";

            return null;
        }

        return $v;
    }

    /** @param string[] $opcoes */
    public function enum(string $campo, array $opcoes, bool $obrigatorio = false, ?string $padrao = null): ?string
    {
        if ($this->faltando($campo, $obrigatorio)) {
            return $padrao;
        }
        $v = strtolower(trim((string) $this->dados[$campo]));
        if (! in_array($v, $opcoes, true)) {
            $this->erros[$campo] = 'Valor inválido. Use: ' . implode(', ', $opcoes) . '.';

            return $padrao;
        }

        return $v;
    }

    /** Data no formato AAAA-MM-DD. */
    public function data(string $campo, bool $obrigatorio = false): ?string
    {
        if ($this->faltando($campo, $obrigatorio)) {
            return null;
        }
        $v = trim((string) $this->dados[$campo]);
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if (! $d || $d->format('Y-m-d') !== $v) {
            $this->erros[$campo] = 'Data inválida. Use o formato AAAA-MM-DD.';

            return null;
        }

        return $v;
    }

    /** Aceita 1/0, true/false, sim/nao. */
    public function booleano(string $campo, ?bool $padrao = null): ?bool
    {
        if ($this->faltando($campo, false)) {
            return $padrao;
        }
        $v = $this->dados[$campo];
        if (is_string($v) && in_array(strtolower($v), ['sim', 's'], true)) {
            return true;
        }
        if (is_string($v) && in_array(strtolower($v), ['nao', 'não', 'n'], true)) {
            return false;
        }
        $b = filter_var($v, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        if ($b === null) {
            $this->erros[$campo] = 'Deve ser 1/0 ou true/false.';

            return $padrao;
        }

        return $b;
    }

    /** Código de barras: só dígitos (8 a 14). Retorna '' quando o campo veio vazio/null (para limpar). */
    public function codigoBarras(string $campo, bool $obrigatorio = false): ?string
    {
        if (! $this->tem($campo)) {
            if ($obrigatorio) {
                $this->erros[$campo] = 'Campo obrigatório.';
            }

            return null;
        }
        if ($this->vazio($campo)) {
            if ($obrigatorio) {
                $this->erros[$campo] = 'Campo obrigatório.';

                return null;
            }

            return '';
        }
        $v = preg_replace('/\D/', '', (string) $this->dados[$campo]);
        if (strlen($v) < 8 || strlen($v) > 14) {
            $this->erros[$campo] = 'Código de barras deve ter de 8 a 14 dígitos.';

            return null;
        }

        return $v;
    }

    public function validar(): void
    {
        if ($this->erros) {
            throw ApiException::validacao($this->erros);
        }
    }

    private function faixa(?int $min, ?int $max): string
    {
        return match (true) {
            $min !== null && $max !== null => "Deve estar entre {$min} e {$max}.",
            $min !== null => "Deve ser maior ou igual a {$min}.",
            default => "Deve ser menor ou igual a {$max}.",
        };
    }
}
