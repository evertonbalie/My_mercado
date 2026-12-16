<?php
/**
 * Chave de acesso da NF-e / NFC-e (44 dígitos).
 *
 * Layout (Manual de Orientação do Contribuinte):
 *   cUF(2) AAMM(4) CNPJ/CPF emitente(14) mod(2) serie(3) nNF(9) tpEmis(1) cNF(8) cDV(1)
 */
class ChaveAcesso
{
    public const UFS = [
        '11' => 'RO', '12' => 'AC', '13' => 'AM', '14' => 'RR', '15' => 'PA', '16' => 'AP', '17' => 'TO',
        '21' => 'MA', '22' => 'PI', '23' => 'CE', '24' => 'RN', '25' => 'PB', '26' => 'PE', '27' => 'AL',
        '28' => 'SE', '29' => 'BA', '31' => 'MG', '32' => 'ES', '33' => 'RJ', '35' => 'SP', '41' => 'PR',
        '42' => 'SC', '43' => 'RS', '50' => 'MS', '51' => 'MT', '52' => 'GO', '53' => 'DF',
    ];

    /** Tira tudo que não é dígito (aceita a chave colada com espaços ou a URL do QR Code). */
    public static function limpar(string $bruto): string
    {
        // URL do QR Code: ...?p=CHAVE|2|1|...
        if (preg_match('/(\d{44})/', preg_replace('/\s+/', '', $bruto) ?? '', $m)) {
            return $m[1];
        }
        return preg_replace('/\D/', '', $bruto) ?? '';
    }

    /** Dígito verificador: módulo 11 com pesos 2..9 da direita para a esquerda. */
    public static function calcularDv(string $chave43): int
    {
        $soma = 0;
        $peso = 2;
        for ($i = strlen($chave43) - 1; $i >= 0; $i--) {
            $soma += (int) $chave43[$i] * $peso;
            $peso = $peso === 9 ? 2 : $peso + 1;
        }
        $resto = $soma % 11;
        return ($resto === 0 || $resto === 1) ? 0 : 11 - $resto;
    }

    public static function valida(string $chave): bool
    {
        if (!preg_match('/^\d{44}$/', $chave)) {
            return false;
        }
        if (!isset(self::UFS[substr($chave, 0, 2)])) {
            return false;
        }
        return self::calcularDv(substr($chave, 0, 43)) === (int) $chave[43];
    }

    /**
     * Decompõe a chave. Lança InvalidArgumentException com mensagem amigável se for inválida.
     */
    public static function decompor(string $bruto): array
    {
        $chave = self::limpar($bruto);
        if (strlen($chave) !== 44) {
            throw new InvalidArgumentException('A chave de acesso precisa ter 44 dígitos (encontrei ' . strlen($chave) . ').');
        }
        if (!self::valida($chave)) {
            throw new InvalidArgumentException('Chave de acesso inválida: o dígito verificador não confere. Confira se digitou certo.');
        }

        $doc = substr($chave, 6, 14);
        $modelo = substr($chave, 20, 2);

        return [
            'chave' => $chave,
            'cuf' => substr($chave, 0, 2),
            'uf' => self::UFS[substr($chave, 0, 2)],
            'ano' => 2000 + (int) substr($chave, 2, 2),
            'mes' => (int) substr($chave, 4, 2),
            'emitente_doc' => $doc,
            'modelo' => $modelo,
            'modelo_nome' => $modelo === '65' ? 'NFC-e' : ($modelo === '55' ? 'NF-e' : 'Modelo ' . $modelo),
            'serie' => (string) (int) substr($chave, 22, 3),
            'numero' => (string) (int) substr($chave, 25, 9),
            'tp_emis' => substr($chave, 34, 1),
            'codigo' => substr($chave, 35, 8),
            'dv' => substr($chave, 43, 1),
        ];
    }

    /** Monta uma chave válida (usada quando o XML é gerado a partir de nota digitada sem chave). */
    public static function montar(string $cuf, string $aamm, string $doc, string $modelo, int $serie, int $numero, string $tpEmis = '1', ?string $codigo = null): string
    {
        $codigo = $codigo ?? str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $base = str_pad($cuf, 2, '0', STR_PAD_LEFT)
            . str_pad($aamm, 4, '0', STR_PAD_LEFT)
            . str_pad(preg_replace('/\D/', '', $doc) ?? '', 14, '0', STR_PAD_LEFT)
            . str_pad($modelo, 2, '0', STR_PAD_LEFT)
            . str_pad((string) $serie, 3, '0', STR_PAD_LEFT)
            . str_pad((string) $numero, 9, '0', STR_PAD_LEFT)
            . $tpEmis
            . $codigo;
        return $base . self::calcularDv($base);
    }

    public static function cufDaUf(string $uf): string
    {
        $cuf = array_search(strtoupper($uf), self::UFS, true);
        return $cuf === false ? '15' : (string) $cuf;
    }
}

/** Formatação e validação de CPF / CNPJ. */
class Documento
{
    public static function limpar(?string $doc): string
    {
        return preg_replace('/\D/', '', (string) $doc) ?? '';
    }

    public static function formatar(?string $doc): string
    {
        $d = self::limpar($doc);
        if (strlen($d) === 14) {
            return preg_replace('/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/', '$1.$2.$3/$4-$5', $d);
        }
        if (strlen($d) === 11) {
            return preg_replace('/(\d{3})(\d{3})(\d{3})(\d{2})/', '$1.$2.$3-$4', $d);
        }
        return (string) $doc;
    }

    public static function cpfValido(string $cpf): bool
    {
        $cpf = self::limpar($cpf);
        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }
        for ($t = 9; $t < 11; $t++) {
            $soma = 0;
            for ($i = 0; $i < $t; $i++) {
                $soma += (int) $cpf[$i] * (($t + 1) - $i);
            }
            $dv = ((10 * $soma) % 11) % 10;
            if ((int) $cpf[$t] !== $dv) {
                return false;
            }
        }
        return true;
    }

    public static function cnpjValido(string $cnpj): bool
    {
        $cnpj = self::limpar($cnpj);
        if (strlen($cnpj) !== 14 || preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false;
        }
        foreach ([12, 13] as $t) {
            $soma = 0;
            $peso = $t - 7;
            for ($i = 0; $i < $t; $i++) {
                $soma += (int) $cnpj[$i] * $peso;
                $peso = $peso === 2 ? 9 : $peso - 1;
            }
            $dv = $soma % 11 < 2 ? 0 : 11 - ($soma % 11);
            if ((int) $cnpj[$t] !== $dv) {
                return false;
            }
        }
        return true;
    }
}
