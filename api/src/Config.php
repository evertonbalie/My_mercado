<?php
namespace Api;

final class Config
{
    private static array $valores = [];

    public static function carregar(array $valores): void
    {
        self::$valores = $valores;
    }

    public static function get(string $chave, mixed $padrao = null): mixed
    {
        return self::$valores[$chave] ?? $padrao;
    }
}
