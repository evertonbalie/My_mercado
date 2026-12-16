<?php
/**
 * Desenho de códigos de barras (sem biblioteca externa).
 *  - EAN-13 / EAN-8 / UPC-A (UPC-A é desenhado como EAN-13 com 0 na frente);
 *  - CODE-128 (conjunto C para números com quantidade par de dígitos, conjunto B para o resto).
 * Cada padrão é uma sequência de larguras alternando barra, espaço, barra...
 */
class CodigoBarras
{
    public const CODE128 = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    // EAN: dígito -> larguras (espaço, barra, espaço, barra) no conjunto L; G e R derivam dele.
    private const EAN_L = ['3211', '2221', '2122', '1411', '1132', '1231', '1114', '1312', '1213', '3112'];
    // Paridade (L/G) dos 6 primeiros dígitos do EAN-13, definida pelo 1º dígito.
    private const EAN_PARIDADE = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];

    /** CODE-128 conjunto C (só dígitos; completa com 0 à esquerda se ímpar). */
    public static function code128c(string $digitos): string
    {
        $digitos = preg_replace('/\D/', '', $digitos) ?? '';
        if (strlen($digitos) % 2) {
            $digitos = '0' . $digitos;
        }
        $codigos = [105]; // Start C
        foreach (str_split($digitos, 2) as $par) {
            $codigos[] = (int) $par;
        }
        return self::code128Montar($codigos);
    }

    /** CODE-128 conjunto B (texto ASCII 32–126; o resto vira espaço). */
    public static function code128b(string $texto): string
    {
        $codigos = [104]; // Start B
        foreach (str_split($texto) as $ch) {
            $o = ord($ch);
            $codigos[] = ($o >= 32 && $o <= 126) ? $o - 32 : 0;
        }
        return self::code128Montar($codigos);
    }

    private static function code128Montar(array $codigos): string
    {
        $soma = $codigos[0];
        for ($i = 1, $n = count($codigos); $i < $n; $i++) {
            $soma += $codigos[$i] * $i;
        }
        $codigos[] = $soma % 103;
        $codigos[] = 106; // Stop
        return implode('', array_map(static fn($c) => self::CODE128[$c], $codigos));
    }

    /** EAN-13 (13 dígitos) ou EAN-8 (8 dígitos). Começa com barra (guarda). */
    public static function ean(string $digitos): string
    {
        $inverter = static fn(string $l) => strrev($l); // G = L espelhado
        $p = '111'; // guarda inicial
        if (strlen($digitos) === 8) {
            for ($i = 0; $i < 4; $i++) {
                $p .= self::EAN_L[(int) $digitos[$i]];
            }
            $p .= '11111';
            for ($i = 4; $i < 8; $i++) {
                $p .= self::EAN_L[(int) $digitos[$i]];
            }
            return $p . '111';
        }
        $paridade = self::EAN_PARIDADE[(int) $digitos[0]];
        for ($i = 1; $i <= 6; $i++) {
            $l = self::EAN_L[(int) $digitos[$i]];
            $p .= $paridade[$i - 1] === 'G' ? $inverter($l) : $l;
        }
        $p .= '11111';
        for ($i = 7; $i <= 12; $i++) {
            $p .= self::EAN_L[(int) $digitos[$i]];
        }
        return $p . '111';
    }

    /** SVG do código: EAN quando é um EAN/UPC válido, senão CODE-128. */
    public static function svg(?string $codigo, int $altura = 34, float $modulo = 1.0): string
    {
        $codigo = trim((string) $codigo);
        if ($codigo === '') {
            return '';
        }
        $digitos = preg_replace('/\D/', '', $codigo) ?? '';
        $ehNumero = $digitos === $codigo;
        if ($ehNumero && strlen($codigo) === 12 && self::dvOk('0' . $codigo)) {
            $digitos = '0' . $codigo; // UPC-A
        }
        if ($ehNumero && in_array(strlen($digitos), [8, 13], true) && self::dvOk($digitos)) {
            $larguras = self::ean($digitos);
        } elseif ($ehNumero && strlen($codigo) % 2 === 0) {
            $larguras = self::code128c($codigo);
        } else {
            $larguras = self::code128b($codigo);
        }

        $margem = max(6, (int) round($modulo * 10));
        $margemVertical = max(2, (int) round($modulo * 3));
        $x = (float) $margem;
        $rects = '';
        foreach (str_split($larguras) as $i => $w) {
            $w = (int) $w * $modulo;
            if ($i % 2 === 0) {
                $rects .= sprintf('<rect x="%s" y="%d" width="%s" height="%d"/>', $x, $margemVertical, $w, $altura);
            }
            $x += $w;
        }
        $larguraTotal = $x + $margem;
        $alturaTotal = $altura + (2 * $margemVertical);
        return sprintf(
            '<svg class="codigo-barras" xmlns="http://www.w3.org/2000/svg" width="%s" height="%d" viewBox="0 0 %s %d" role="img" aria-label="Código de barras %s" shape-rendering="crispEdges"><rect width="100%%" height="100%%" fill="#fff"/><g fill="#000">%s</g></svg>',
            $larguraTotal, $alturaTotal, $larguraTotal, $alturaTotal, htmlspecialchars($codigo, ENT_QUOTES), $rects
        );
    }

    private static function dvOk(string $c): bool
    {
        $soma = 0;
        $d = strrev(substr($c, 0, -1));
        for ($i = 0, $n = strlen($d); $i < $n; $i++) {
            $soma += (int) $d[$i] * ($i % 2 === 0 ? 3 : 1);
        }
        return ((10 - $soma % 10) % 10) === (int) substr($c, -1);
    }
}
