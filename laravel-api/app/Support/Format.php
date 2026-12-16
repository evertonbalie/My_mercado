<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Converte valores crus do SQLite para os tipos do JSON.
 */
final class Format
{
    public static function dinheiro(mixed $v): ?float
    {
        return ($v === null || $v === '') ? null : round((float) $v, 2);
    }

    public static function quantidade(mixed $v): ?float
    {
        return ($v === null || $v === '') ? null : round((float) $v, 3);
    }

    public static function inteiro(mixed $v): ?int
    {
        return ($v === null || $v === '') ? null : (int) $v;
    }

    public static function texto(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }

    /** "2026-09-12 18:12:27" (hora local) -> "2026-09-12T18:12:27-03:00". Valores fora do padrão viram null. */
    public static function dataHoraLocal(mixed $v): ?string
    {
        if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $v)) {
            return null;
        }

        return (new DateTimeImmutable($v))->format(DATE_ATOM);
    }

    /** Datas gravadas com CURRENT_TIMESTAMP do SQLite (UTC) -> ISO 8601 no fuso local. */
    public static function dataHoraUtc(mixed $v): ?string
    {
        if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v)) {
            return null;
        }

        return (new DateTimeImmutable($v, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))
            ->format(DATE_ATOM);
    }

    /** "2026-05-13" -> "2026-05-13"; '' ou inválida -> null. */
    public static function data(mixed $v): ?string
    {
        if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return null;
        }

        return $v;
    }
}
