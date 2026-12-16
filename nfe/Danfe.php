<?php
require_once __DIR__ . '/NotasRepositorio.php';
require_once __DIR__ . '/CodigoBarras.php';

/**
 * Representações impressas da nota (HTML pronto para tela, impressão e PDF via dompdf).
 *
 * Modelos:
 *  - completo : DANFE retrato A4 no padrão do Manual de Orientação (canhoto, código de barras
 *               da chave, cálculo do imposto, transportador, produtos com ICMS/IPI, dados adicionais).
 *  - cupom    : DANFE NFC-e para bobina térmica de 80 mm.
 *  (o modelo "simplificado" continua em nota_ver.php)
 *
 * Usa só tabelas e CSS simples para que o dompdf renderize igual ao navegador.
 */
class Danfe
{
    public const MODELOS = [
        'completo' => 'DANFE completo (A4)',
        'simplificado' => 'DANFE simplificado',
        'cupom' => 'Cupom NFC-e 80 mm',
    ];

    private const MOD_FRETE = [
        '0' => '0-Por conta do Emit', '1' => '1-Por conta do Dest', '2' => '2-Por conta de Terceiros',
        '3' => '3-Próprio por conta do Rem', '4' => '4-Próprio por conta do Dest', '9' => '9-Sem Frete',
    ];

    // =====================================================================
    // Dados: junta o que está no banco com o que só existe no XML
    // =====================================================================

    public static function dados(NotasRepositorio $repo, int $id): ?array
    {
        $row = $repo->porId($id);
        if (!$row) {
            return null;
        }
        $base = $repo->notaCanonica($id);
        $xml = null;
        if ($caminho = $repo->caminhoXml($row)) {
            try {
                $xml = NfeXml::ler((string) file_get_contents($caminho));
            } catch (Throwable $e) {
                $xml = null;
            }
        }
        $d = $xml ? array_replace_recursive($base, array_filter($xml, static fn($v) => $v !== null && $v !== '' && $v !== [])) : $base;
        if ($xml && !empty($xml['itens'])) {
            $d['itens'] = $xml['itens'];
        }
        // Notas antigas podem não ter o CNPJ do emitente gravado: ele está na chave (posições 7 a 20).
        if (empty($d['emitente']['cnpj']) && !empty($row['chave']) && strlen((string) $row['chave']) === 44) {
            $d['emitente']['cnpj'] = substr((string) $row['chave'], 6, 14);
        }
        foreach ($d['itens'] as &$it) {
            // Importações antigas da SEFA gravaram "UNDVl"/"KGVl" (texto da tela emendado).
            $it['unidade'] = preg_replace('/VL$/i', '', (string) ($it['unidade'] ?? '')) ?: 'UN';
        }
        unset($it);
        $d['row'] = $row;
        $d['oficial'] = !empty($xml['protocolo']['numero']) && in_array($row['origem'], ['sefaz_dfe', 'upload_xml', 'meudanfe'], true);
        return $d;
    }

    public static function modeloPadrao(array $row): string
    {
        return $row['modelo'] === '65' ? 'cupom' : 'completo';
    }

    // =====================================================================
    // Utilidades
    // =====================================================================

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    private static function n($v, int $casas = 2): string
    {
        return number_format((float) $v, $casas, ',', '.');
    }

    private static function data(?string $v, string $fmt = 'd/m/Y'): string
    {
        $ts = $v ? strtotime($v) : false;
        return ($ts && $ts > 0) ? date($fmt, $ts) : '';
    }

    /** 3746221 -> 003.746.221 */
    private static function numeroNota($n): string
    {
        $s = str_pad(preg_replace('/\D/', '', (string) $n) ?: '0', 9, '0', STR_PAD_LEFT);
        return substr($s, 0, 3) . '.' . substr($s, 3, 3) . '.' . substr($s, 6, 3);
    }

    private static function doc(?string $d): string
    {
        return Documento::formatar($d);
    }

    private static function cep(?string $c): string
    {
        $c = preg_replace('/\D/', '', (string) $c) ?? '';
        return strlen($c) === 8 ? substr($c, 0, 5) . '-' . substr($c, 5) : $c;
    }

    /** Campo do DANFE: rótulo pequeno em cima, valor em negrito embaixo. */
    private static function campo(string $rotulo, $valor, string $alinhar = 'left', string $extra = ''): string
    {
        return '<td class="c" ' . $extra . '><div class="r">' . self::e($rotulo) . '</div>'
            . '<div class="v" style="text-align:' . $alinhar . '">' . ($valor === '' || $valor === null ? '&nbsp;' : self::e($valor)) . '</div></td>';
    }

    // =====================================================================
    // Código de barras CODE-128C da chave (exigido no DANFE), em PNG
    // =====================================================================

    /** Sequência de larguras (barra, espaço, barra...) do CODE-128 conjunto C. */
    public static function code128c(string $digitos): string
    {
        return CodigoBarras::code128c($digitos);
    }

    public static function codigoBarrasPng(string $chave, int $modulo = 2, int $altura = 50): string
    {
        $padrao = self::code128c($chave);
        $quiet = 10 * $modulo;
        $largura = array_sum(str_split($padrao)) * $modulo + 2 * $quiet;
        $img = imagecreate($largura, $altura);
        $branco = imagecolorallocate($img, 255, 255, 255);
        $preto = imagecolorallocate($img, 0, 0, 0);
        imagefill($img, 0, 0, $branco);
        $x = $quiet;
        foreach (str_split($padrao) as $i => $w) {
            $px = (int) $w * $modulo;
            if ($i % 2 === 0) {
                imagefilledrectangle($img, $x, 0, $x + $px - 1, $altura - 1, $preto);
            }
            $x += $px;
        }
        ob_start();
        imagepng($img);
        imagedestroy($img);
        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }

    // =====================================================================
    // DANFE completo (retrato, A4)
    // =====================================================================

    public static function htmlCompleto(array $d, bool $paraPdf = false): string
    {
        $row = $d['row'];
        $emit = $d['emitente'] ?? [];
        $dest = $d['destinatario'] ?? [];
        $imp = $d['impostos'] ?? [];
        $tr = $d['transporte'] ?? [];
        $prot = $d['protocolo'] ?? [];
        $chave = (string) ($row['chave'] ?? '');
        $numero = self::numeroNota($row['numero']);
        $serie = str_pad((string) (int) ($row['serie'] ?: 1), 3, '0', STR_PAD_LEFT);
        $emitNome = (string) ($emit['nome'] ?? $row['emitente_nome']);
        $destNome = (string) ($dest['nome'] ?? $row['destinatario_nome']);
        $tpNF = (string) ($d['tipo_operacao'] ?? '1') === '0' ? '0' : '1';

        $endEmit = trim(($emit['logradouro'] ?? '') . ', ' . ($emit['numero'] ?? '') . (!empty($emit['complemento']) ? ' - ' . $emit['complemento'] : ''), ' ,-');
        $endEmit2 = trim(($emit['bairro'] ?? '') . (!empty($emit['cep']) ? ' - ' . self::cep($emit['cep']) : ''), ' -');
        $endEmit3 = trim(($emit['municipio'] ?? '') . ' - ' . ($emit['uf'] ?? $row['emitente_uf']) . (!empty($emit['fone']) ? ' Fone/Fax: ' . $emit['fone'] : ''), ' -');
        foreach (['endEmit', 'endEmit2', 'endEmit3'] as $v) {
            if (stripos($$v, 'NAO INFORMADO') !== false) {
                $$v = '';
            }
        }
        $endDest = trim(($dest['logradouro'] ?? '') . (!empty($dest['numero']) ? ', ' . $dest['numero'] : '') . (!empty($dest['complemento']) ? ' - ' . $dest['complemento'] : ''));

        $chaveFmt = $chave !== '' ? trim(chunk_split($chave, 4, ' ')) : 'SEM CHAVE (LANÇAMENTO MANUAL)';
        $barras = ($chave !== '' && function_exists('imagecreate')) ? self::codigoBarrasPng($chave) : '';
        $protTxt = !empty($prot['numero']) ? $prot['numero'] . (!empty($prot['data']) ? ' - ' . self::data($prot['data'], 'd/m/Y H:i:s') : '') : '';
        $saida = $d['data_saida'] ?? null;
        $vTotal = (float) $row['valor_total'];

        $canhotoTexto = 'RECEBEMOS DE ' . $emitNome . ' OS PRODUTOS E/OU SERVIÇOS CONSTANTES DA NOTA FISCAL ELETRÔNICA INDICADA ABAIXO. EMISSÃO: '
            . self::data($row['data_emissao']) . ' VALOR TOTAL: R$ ' . self::n($vTotal)
            . ($destNome !== '' ? ' DESTINATÁRIO: ' . $destNome : '')
            . ($endDest !== '' ? ' - ' . $endDest . ' ' . ($dest['bairro'] ?? '') . ' ' . ($dest['municipio'] ?? '') . '-' . ($dest['uf'] ?? '') : '');

        ob_start();
        ?>
<div class="danfe">
    <!-- CANHOTO -->
    <table class="t">
        <tr>
            <td class="c" colspan="2" style="height:30px; font-size:7.5pt"><?= self::e($canhotoTexto) ?></td>
            <td class="c" rowspan="2" style="width:22%; text-align:center">
                <div style="font-size:15pt; font-weight:bold">NF-e</div>
                <div style="font-size:10pt; font-weight:bold">Nº. <?= $numero ?><br>Série <?= $serie ?></div>
            </td>
        </tr>
        <tr>
            <td class="c" style="width:20%; height:26px"><div class="r">DATA DE RECEBIMENTO</div></td>
            <td class="c"><div class="r">IDENTIFICAÇÃO E ASSINATURA DO RECEBEDOR</div></td>
        </tr>
    </table>
    <div class="corte"></div>

    <!-- CABEÇALHO -->
    <table class="t">
        <tr>
            <td class="c" style="width:41%; text-align:center; vertical-align:top">
                <div class="r" style="font-style:italic; text-align:center">IDENTIFICAÇÃO DO EMITENTE</div>
                <div style="font-weight:bold; font-size:10pt; margin:14px 0 3px"><?= self::e($emitNome) ?></div>
                <div style="font-size:8.5pt"><?= self::e($endEmit) ?><br><?= self::e($endEmit2) ?><br><?= self::e($endEmit3) ?></div>
            </td>
            <td class="c" style="width:17%; text-align:center; vertical-align:top">
                <div style="font-size:15pt; font-weight:bold">DANFE</div>
                <div style="font-size:7.5pt">Documento Auxiliar da Nota Fiscal Eletrônica</div>
                <table style="width:100%; margin:4px 0; border-collapse:collapse"><tr>
                    <td style="font-size:7.5pt; text-align:left; padding:0">0 - ENTRADA<br>1 - SAÍDA</td>
                    <td style="padding:0; width:22px"><div style="border:1px solid #000; font-weight:bold; font-size:11pt; text-align:center; width:18px"><?= $tpNF ?></div></td>
                </tr></table>
                <div style="font-weight:bold; font-size:9.5pt">Nº. <?= $numero ?><br>Série <?= $serie ?></div>
                <div style="font-style:italic; font-size:7.5pt">Folha 1/1</div>
            </td>
            <td class="c" style="vertical-align:top; padding:0">
                <div style="text-align:center; padding:3px 3px 2px; height:46px">
                    <?php if ($barras): ?><img src="<?= $barras ?>" style="width:96%; height:44px" alt="Código de barras da chave"><?php endif; ?>
                </div>
                <div style="border-top:1px solid #000; padding:1px 3px">
                    <div class="r">CHAVE DE ACESSO</div>
                    <div style="font-weight:bold; font-size:8pt; text-align:center; white-space:nowrap"><?= self::e($chaveFmt) ?></div>
                </div>
                <div style="border-top:1px solid #000; padding:2px 3px; text-align:center; font-size:8pt">
                    Consulta de autenticidade no portal nacional da NF-e<br>www.nfe.fazenda.gov.br/portal ou no site da Sefaz Autorizadora
                </div>
            </td>
        </tr>
    </table>
    <table class="t">
        <tr>
            <?= self::campo('NATUREZA DA OPERAÇÃO', $d['natureza'] ?: $row['natureza'] ?: 'VENDA', 'center', 'style="width:58%"') ?>
            <?= self::campo('PROTOCOLO DE AUTORIZAÇÃO DE USO', $protTxt, 'center') ?>
        </tr>
    </table>
    <table class="t">
        <tr>
            <?= self::campo('INSCRIÇÃO ESTADUAL', ($emit['ie'] ?? '') === 'ISENTO' ? 'ISENTO' : ($emit['ie'] ?? ''), 'center', 'style="width:25%"') ?>
            <?= self::campo('INSCRIÇÃO MUNICIPAL', $emit['im'] ?? '', 'center', 'style="width:25%"') ?>
            <?= self::campo('INSCRIÇÃO ESTADUAL DO SUBST. TRIBUT.', $emit['iest'] ?? '', 'center', 'style="width:25%"') ?>
            <?= self::campo('CNPJ / CPF', self::doc(($emit['cnpj'] ?? '') ?: $row['emitente_cnpj']), 'right') ?>
        </tr>
    </table>

    <!-- DESTINATÁRIO -->
    <div class="sec">DESTINATÁRIO / REMETENTE</div>
    <table class="t">
        <tr>
            <?= self::campo('NOME / RAZÃO SOCIAL', $destNome ?: ($row['destinatario_doc'] ? '' : 'CONSUMIDOR NÃO IDENTIFICADO'), 'left', 'style="width:62%"') ?>
            <?= self::campo('CNPJ / CPF', self::doc($dest['doc'] ?? $row['destinatario_doc']), 'right', 'style="width:22%"') ?>
            <?= self::campo('DATA DA EMISSÃO', self::data($row['data_emissao']), 'center') ?>
        </tr>
    </table>
    <table class="t">
        <tr>
            <?= self::campo('ENDEREÇO', $endDest, 'left', 'style="width:48%"') ?>
            <?= self::campo('BAIRRO / DISTRITO', $dest['bairro'] ?? '', 'center', 'style="width:22%"') ?>
            <?= self::campo('CEP', self::cep($dest['cep'] ?? ''), 'center', 'style="width:14%"') ?>
            <?= self::campo('DATA DA SAÍDA/ENTRADA', self::data($saida), 'center') ?>
        </tr>
    </table>
    <table class="t">
        <tr>
            <?= self::campo('MUNICÍPIO', $dest['municipio'] ?? '', 'left', 'style="width:41%"') ?>
            <?= self::campo('UF', $dest['uf'] ?? '', 'center', 'style="width:5%"') ?>
            <?= self::campo('FONE / FAX', $dest['fone'] ?? '', 'center', 'style="width:16%"') ?>
            <?= self::campo('INSCRIÇÃO ESTADUAL', $dest['ie'] ?? '', 'center', 'style="width:22%"') ?>
            <?= self::campo('HORA DA SAÍDA/ENTRADA', self::data($saida, 'H:i:s'), 'center') ?>
        </tr>
    </table>

    <?php if (!empty($d['duplicatas'])): ?>
    <div class="sec">FATURA / DUPLICATAS</div>
    <table class="t"><tr>
        <?php foreach (array_slice($d['duplicatas'], 0, 6) as $dup): ?>
            <td class="c" style="font-size:7.5pt">Nº <?= self::e($dup['numero']) ?><br>Venc. <?= self::data($dup['vencimento']) ?><br><b>R$ <?= self::n($dup['valor']) ?></b></td>
        <?php endforeach; ?>
    </tr></table>
    <?php endif; ?>

    <!-- CÁLCULO DO IMPOSTO -->
    <div class="sec">CÁLCULO DO IMPOSTO</div>
    <table class="t">
        <tr>
            <?= self::campo('BASE DE CÁLC. DO ICMS', self::n($imp['bc_icms'] ?? 0), 'right') ?>
            <?= self::campo('VALOR DO ICMS', self::n($imp['icms'] ?? 0), 'right') ?>
            <?= self::campo('BASE DE CÁLC. ICMS S.T.', self::n($imp['bc_icms_st'] ?? 0), 'right') ?>
            <?= self::campo('VALOR DO ICMS SUBST.', self::n($imp['icms_st'] ?? 0), 'right') ?>
            <?= self::campo('V. IMP. IMPORTAÇÃO', self::n($imp['ii'] ?? 0), 'right') ?>
            <?= self::campo('V. ICMS UF REMET.', self::n($imp['icms_uf_remet'] ?? 0), 'right') ?>
            <?= self::campo('V. FCP UF DEST.', self::n($imp['fcp_uf_dest'] ?? 0), 'right') ?>
            <?= self::campo('VALOR DO PIS', self::n($imp['pis'] ?? 0), 'right') ?>
            <?= self::campo('V. TOTAL PRODUTOS', self::n($row['valor_produtos']), 'right') ?>
        </tr>
        <tr>
            <?= self::campo('VALOR DO FRETE', self::n($row['valor_frete']), 'right') ?>
            <?= self::campo('VALOR DO SEGURO', self::n($d['valor_seguro'] ?? 0), 'right') ?>
            <?= self::campo('DESCONTO', self::n($row['valor_desconto']), 'right') ?>
            <?= self::campo('OUTRAS DESPESAS', self::n($row['valor_outros']), 'right') ?>
            <?= self::campo('VALOR TOTAL IPI', self::n($imp['ipi'] ?? 0), 'right') ?>
            <?= self::campo('V. ICMS UF DEST.', self::n($imp['icms_uf_dest'] ?? 0), 'right') ?>
            <?= self::campo('V. TOT. TRIB.', self::n($d['valor_tributos'] ?? 0), 'right') ?>
            <?= self::campo('VALOR DA COFINS', self::n($imp['cofins'] ?? 0), 'right') ?>
            <?= self::campo('V. TOTAL DA NOTA', self::n($vTotal), 'right') ?>
        </tr>
    </table>

    <!-- TRANSPORTADOR -->
    <div class="sec">TRANSPORTADOR / VOLUMES TRANSPORTADOS</div>
    <table class="t">
        <tr>
            <?= self::campo('NOME / RAZÃO SOCIAL', $tr['nome'] ?? '', 'left', 'style="width:30%"') ?>
            <?= self::campo('FRETE', self::MOD_FRETE[$tr['mod_frete'] ?? '9'] ?? ($tr['mod_frete'] ?? ''), 'left', 'style="width:14%"') ?>
            <?= self::campo('CÓDIGO ANTT', $tr['antt'] ?? '', 'center', 'style="width:14%"') ?>
            <?= self::campo('PLACA DO VEÍCULO', $tr['placa'] ?? '', 'center', 'style="width:14%"') ?>
            <?= self::campo('UF', $tr['placa_uf'] ?? '', 'center', 'style="width:5%"') ?>
            <?= self::campo('CNPJ / CPF', self::doc($tr['doc'] ?? ''), 'right') ?>
        </tr>
    </table>
    <table class="t">
        <tr>
            <?= self::campo('ENDEREÇO', $tr['endereco'] ?? '', 'left', 'style="width:44%"') ?>
            <?= self::campo('MUNICÍPIO', $tr['municipio'] ?? '', 'left', 'style="width:28%"') ?>
            <?= self::campo('UF', $tr['uf'] ?? '', 'center', 'style="width:5%"') ?>
            <?= self::campo('INSCRIÇÃO ESTADUAL', $tr['ie'] ?? '', 'center') ?>
        </tr>
    </table>
    <table class="t">
        <tr>
            <?= self::campo('QUANTIDADE', $tr['volumes'] ?? '', 'left') ?>
            <?= self::campo('ESPÉCIE', $tr['especie'] ?? '', 'left') ?>
            <?= self::campo('MARCA', $tr['marca'] ?? '', 'left') ?>
            <?= self::campo('NUMERAÇÃO', $tr['numeracao'] ?? '', 'center') ?>
            <?= self::campo('PESO BRUTO', ($tr['peso_bruto'] ?? '') !== '' ? self::n($tr['peso_bruto'], 3) : '', 'right') ?>
            <?= self::campo('PESO LÍQUIDO', ($tr['peso_liquido'] ?? '') !== '' ? self::n($tr['peso_liquido'], 3) : '', 'right') ?>
        </tr>
    </table>

    <!-- PRODUTOS -->
    <div class="sec">DADOS DOS PRODUTOS / SERVIÇOS</div>
    <table class="t itens">
        <thead><tr>
            <th style="width:7%">CÓDIGO PRODUTO</th><th>DESCRIÇÃO DO PRODUTO / SERVIÇO</th><th style="width:6%">NCM/SH</th>
            <th style="width:4%">O/CST</th><th style="width:4%">CFOP</th><th style="width:3%">UN</th><th style="width:6%">QUANT</th>
            <th style="width:6%">VALOR UNIT</th><th style="width:6%">VALOR TOTAL</th><th style="width:5%">VALOR DESC</th>
            <th style="width:5%">B.CÁLC ICMS</th><th style="width:5%">VALOR ICMS</th><th style="width:4%">VALOR IPI</th>
            <th style="width:4%">ALÍQ. ICMS</th><th style="width:4%">ALÍQ. IPI</th>
        </tr></thead>
        <tbody>
        <?php if (empty($d['itens'])): ?>
            <tr><td colspan="15" style="text-align:center; padding:10px">Itens não disponíveis (resumo da nota).</td></tr>
        <?php endif; ?>
        <?php foreach ($d['itens'] as $it): ?>
            <tr>
                <td style="text-align:center"><?= self::e($it['codigo'] ?: ($it['ean'] ?? '')) ?></td>
                <td><?= self::e($it['descricao']) ?><?= !empty($it['info_adicional']) ? '<br><i>' . self::e($it['info_adicional']) . '</i>' : '' ?></td>
                <td style="text-align:center"><?= self::e($it['ncm'] ?? '') ?></td>
                <td style="text-align:center"><?= ($it['orig'] ?? '') !== '' || ($it['cst'] ?? '') !== '' ? self::e(($it['orig'] ?? '') . '/' . ($it['cst'] ?? '')) : '' ?></td>
                <td style="text-align:center"><?= self::e($it['cfop'] ?? '') ?></td>
                <td style="text-align:center"><?= self::e($it['unidade'] ?? '') ?></td>
                <td class="nr"><?= self::n($it['quantidade'], 4) ?></td>
                <td class="nr"><?= self::n($it['valor_unitario'], 4) ?></td>
                <td class="nr"><?= self::n($it['valor_total']) ?></td>
                <td class="nr"><?= self::n($it['valor_desconto'] ?? 0) ?></td>
                <td class="nr"><?= self::n($it['bc_icms'] ?? 0) ?></td>
                <td class="nr"><?= self::n($it['valor_icms'] ?? 0) ?></td>
                <td class="nr"><?= self::n($it['valor_ipi'] ?? 0) ?></td>
                <td class="nr"><?= self::n($it['aliq_icms'] ?? 0) ?></td>
                <td class="nr"><?= self::n($it['aliq_ipi'] ?? 0) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php for ($i = count($d['itens']); $i < 14; $i++): ?>
            <tr class="vazio"><?= str_repeat('<td>&nbsp;</td>', 15) ?></tr>
        <?php endfor; ?>
        </tbody>
    </table>

    <!-- DADOS ADICIONAIS -->
    <div class="sec">DADOS ADICIONAIS</div>
    <table class="t">
        <tr>
            <td class="c" style="width:66%; height:110px; vertical-align:top">
                <div class="r">INFORMAÇÕES COMPLEMENTARES</div>
                <div style="font-size:8pt">
                    <?php $info = (string) ($d['info_complementar'] ?? $row['observacao'] ?? ''); ?>
                    <?= $info !== '' ? 'Inf. Contribuinte: ' . self::e($info) . '<br>' : '' ?>
                    <?php if (!empty($dest['email'])): ?>Email do Destinatário: <?= self::e($dest['email']) ?><br><?php endif; ?>
                    Valor Aproximado dos Tributos : R$ <?= self::n($d['valor_tributos'] ?? 0) ?>
                    <?php if (!$d['oficial']): ?><br><b>Representação gerada pelo My_mercado para controle interno. Não substitui o DANFE do emitente.</b><?php endif; ?>
                </div>
            </td>
            <td class="c" style="vertical-align:top">
                <div class="r">RESERVADO AO FISCO</div>
                <div style="font-size:8pt"><?= self::e($d['info_fisco'] ?? '') ?></div>
            </td>
        </tr>
    </table>
    <div style="font-size:7pt; font-style:italic; margin-top:2px">Impresso em <?= (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('d/m/Y \à\s H:i:s') ?></div>
</div>
        <?php
        return self::documento('DANFE ' . $numero, self::cssCompleto($paraPdf), (string) ob_get_clean(), $paraPdf);
    }

    private static function cssCompleto(bool $pdf): string
    {
        return '
        @page { size: A4 portrait; margin: 8mm 7mm; }
        body { font-family: "Times New Roman", Times, serif; color:#000; margin:0; ' . ($pdf ? '' : 'background:#e9ecef; padding:16px;') . ' }
        .danfe { background:#fff; ' . ($pdf ? '' : 'width:196mm; margin:0 auto; padding:7mm; box-shadow:0 2px 10px rgba(0,0,0,.15);') . ' }
        table.t { width:100%; border-collapse:collapse; table-layout:fixed; margin-top:-1px; }
        td.c { border:1px solid #000; padding:1px 3px; vertical-align:top; overflow:hidden; }
        .r { font-size:5.6pt; text-transform:uppercase; line-height:1.15; white-space:nowrap; overflow:hidden; }
        .v { font-size:9pt; font-weight:bold; line-height:1.2; min-height:11px; white-space:nowrap; overflow:hidden; }
        .sec { font-size:7.5pt; font-weight:bold; margin:5px 0 1px; }
        .corte { border-top:1px dashed #000; margin:6px 0 8px; }
        table.itens th { font-size:5.8pt; font-weight:normal; border:1px solid #000; padding:1px; text-align:center; vertical-align:middle; }
        table.itens td { font-size:7pt; border-left:1px dashed #555; border-right:1px dashed #555; padding:1px 2px; vertical-align:top; }
        table.itens tbody tr:last-child td { border-bottom:1px solid #000; }
        table.itens tbody tr:first-child td { border-top:1px solid #000; }
        table.itens tbody { border:1px solid #000; }
        table.itens tr.vazio td { height:12px; }
        .nr { text-align:right; white-space:nowrap; }
        @media print { body { background:#fff; padding:0; } .danfe { box-shadow:none; width:auto; padding:0; } }';
    }

    // =====================================================================
    // Cupom NFC-e (bobina 80 mm)
    // =====================================================================

    public static function htmlCupom(array $d, bool $paraPdf = false): string
    {
        $row = $d['row'];
        $emit = $d['emitente'] ?? [];
        $dest = $d['destinatario'] ?? [];
        $prot = $d['protocolo'] ?? [];
        $chave = (string) ($row['chave'] ?? '');
        $itens = $d['itens'] ?? [];
        $qtdItens = count($itens);
        $end = trim(($emit['logradouro'] ?? '') . ', ' . ($emit['numero'] ?? '') . ' ' . ($emit['bairro'] ?? '') . ' ' . ($emit['municipio'] ?? '') . ' ' . ($emit['uf'] ?? $row['emitente_uf']), ' ,');
        if (stripos($end, 'NAO INFORMADO') !== false) {
            $end = (string) ($row['emitente_uf'] ?? '');
        }
        $pagamentos = $d['pagamentos'] ?? [];
        $urlConsulta = $d['url_consulta'] ?? '';
        if ($urlConsulta === '' && ($row['emitente_uf'] ?? 'PA') === 'PA') {
            $urlConsulta = 'www.sefa.pa.gov.br/nfce/consulta';
        }

        ob_start();
        ?>
<div class="cupom">
    <div class="ce b"><?= self::e($emit['nome'] ?? $row['emitente_nome']) ?></div>
    <div class="ce">CNPJ: <?= self::e(self::doc(($emit['cnpj'] ?? '') ?: $row['emitente_cnpj'])) ?><?= !empty($emit['ie']) && $emit['ie'] !== 'ISENTO' ? ' IE: ' . self::e($emit['ie']) : '' ?></div>
    <?php if ($end !== ''): ?><div class="ce"><?= self::e($end) ?></div><?php endif; ?>
    <div class="linha"></div>
    <div class="ce b">DANFE NFC-e - Documento Auxiliar da Nota Fiscal de Consumidor Eletrônica</div>
    <?php if (!$d['oficial']): ?><div class="ce pq">Representação gerada pelo My_mercado (controle interno)</div><?php endif; ?>
    <div class="linha"></div>
    <table class="it">
        <thead><tr><th style="text-align:left">#</th><th style="text-align:left">DESCRIÇÃO</th><th>QTD</th><th>UN</th><th>VL UNIT</th><th>VL TOTAL</th></tr></thead>
        <tbody>
        <?php foreach ($itens as $i => $it): ?>
            <tr><td><?= $i + 1 ?></td><td colspan="5"><?= self::e($it['descricao']) ?></td></tr>
            <?php $cod = ($it['ean'] ?? '') ?: (($it['codigo'] ?? '') !== (string) ($i + 1) ? ($it['codigo'] ?? '') : ''); ?>
            <tr class="v2"><td></td><td style="font-size:7pt"><?= self::e($cod) ?></td>
                <td class="nr"><?= self::n($it['quantidade'], 3) ?></td><td style="text-align:center"><?= self::e($it['unidade']) ?></td>
                <td class="nr"><?= self::n($it['valor_unitario']) ?></td><td class="nr"><?= self::n($it['valor_total']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="linha"></div>
    <table class="tot">
        <tr><td>Qtd. total de itens</td><td class="nr"><?= $qtdItens ?></td></tr>
        <tr><td>Valor total R$</td><td class="nr"><?= self::n($row['valor_produtos']) ?></td></tr>
        <?php if ((float) $row['valor_desconto'] > 0): ?><tr><td>Desconto R$</td><td class="nr">-<?= self::n($row['valor_desconto']) ?></td></tr><?php endif; ?>
        <?php if ((float) $row['valor_frete'] + (float) $row['valor_outros'] > 0): ?><tr><td>Acréscimos R$</td><td class="nr"><?= self::n((float) $row['valor_frete'] + (float) $row['valor_outros']) ?></td></tr><?php endif; ?>
        <tr class="b grande"><td>VALOR A PAGAR R$</td><td class="nr"><?= self::n($row['valor_total']) ?></td></tr>
        <tr><td class="b">FORMA DE PAGAMENTO</td><td class="nr b">VALOR PAGO R$</td></tr>
        <?php if ($pagamentos): foreach ($pagamentos as $p): ?>
            <tr><td><?= self::e(NfeXml::FORMAS_PAGAMENTO[str_pad((string) $p['tipo'], 2, '0', STR_PAD_LEFT)] ?? 'Outros') ?></td><td class="nr"><?= self::n($p['valor']) ?></td></tr>
        <?php endforeach; else: ?>
            <tr><td><?= self::e($row['forma_pagamento'] ?: 'Não informado') ?></td><td class="nr"><?= self::n($row['valor_total']) ?></td></tr>
        <?php endif; ?>
    </table>
    <?php if (!empty($d['valor_tributos'])): ?>
        <div class="ce pq">Tributos totais incidentes (Lei Federal 12.741/2012): R$ <?= self::n($d['valor_tributos']) ?></div>
    <?php endif; ?>
    <div class="linha"></div>
    <div class="ce b">Consulte pela Chave de Acesso em</div>
    <div class="ce pq"><?= self::e($urlConsulta) ?></div>
    <div class="ce chave"><?= self::e($chave !== '' ? trim(chunk_split($chave, 4, ' ')) : 'SEM CHAVE (LANÇAMENTO MANUAL)') ?></div>
    <div class="linha"></div>
    <div class="ce b"><?php
        $dDoc = $dest['doc'] ?? $row['destinatario_doc'];
        echo $dDoc ? 'CONSUMIDOR - ' . (strlen(Documento::limpar($dDoc)) === 11 ? 'CPF ' : 'CNPJ ') . self::e(self::doc($dDoc)) . (!empty($dest['nome']) ? ' - ' . self::e($dest['nome']) : '') : 'CONSUMIDOR NÃO IDENTIFICADO';
    ?></div>
    <div class="linha"></div>
    <div class="ce b">NFC-e nº <?= self::e(str_pad((string) $row['numero'], 9, '0', STR_PAD_LEFT)) ?> Série <?= self::e(str_pad((string) (int) ($row['serie'] ?: 1), 3, '0', STR_PAD_LEFT)) ?> <?= self::data($row['data_emissao'], 'd/m/Y H:i:s') ?></div>
    <?php if (!empty($prot['numero'])): ?>
        <div class="ce">Protocolo de autorização: <?= self::e($prot['numero']) ?></div>
        <?php if (!empty($prot['data'])): ?><div class="ce">Data de autorização: <?= self::data($prot['data'], 'd/m/Y H:i:s') ?></div><?php endif; ?>
    <?php endif; ?>
    <?php if (!empty($d['info_complementar'])): ?>
        <div class="linha"></div><div class="pq"><?= self::e($d['info_complementar']) ?></div>
    <?php endif; ?>
</div>
        <?php
        $css = '
        @page { margin: 3mm; }
        body { font-family: "Courier New", Courier, monospace; color:#000; margin:0; ' . ($paraPdf ? '' : 'background:#e9ecef; padding:16px;') . ' }
        .cupom { background:#fff; font-size:8.5pt; ' . ($paraPdf ? '' : 'width:72mm; margin:0 auto; padding:5mm 4mm; box-shadow:0 2px 10px rgba(0,0,0,.15);') . ' }
        .ce { text-align:center; } .b { font-weight:bold; } .pq { font-size:7pt; } .grande td { font-size:10pt; }
        .linha { border-top:1px dashed #000; margin:4px 0; }
        table { width:100%; border-collapse:collapse; } th { font-size:7pt; border-bottom:1px solid #000; }
        td { font-size:8pt; vertical-align:top; padding:0 1px; } tr.v2 td { padding-bottom:3px; }
        .nr { text-align:right; white-space:nowrap; } .chave { font-size:8pt; font-weight:bold; margin-top:2px; }
        @media print { body { background:#fff; padding:0; } .cupom { box-shadow:none; width:auto; padding:0; } }';
        return self::documento('NFC-e ' . $row['numero'], $css, (string) ob_get_clean(), $paraPdf);
    }

    private static function documento(string $titulo, string $css, string $corpo, bool $pdf): string
    {
        return '<!DOCTYPE html><html lang="pt-br"><head><meta charset="UTF-8"><title>' . self::e($titulo) . '</title><style>'
            . $css . '</style></head><body>' . $corpo . '</body></html>';
    }

    // =====================================================================
    // PDF (dompdf)
    // =====================================================================

    public static function pdf(array $d, string $modelo): string
    {
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        $opcoes = new \Dompdf\Options();
        $opcoes->set('isRemoteEnabled', false);
        $opcoes->set('defaultFont', $modelo === 'cupom' ? 'Courier' : 'Times-Roman');
        $dompdf = new \Dompdf\Dompdf($opcoes);
        if ($modelo === 'cupom') {
            // Bobina de 80 mm: 1ª passagem numa página bem alta só para medir o conteúdo,
            // 2ª passagem com a altura exata (sem papel sobrando no fim).
            $html = self::htmlCupom($d, true);
            $fundo = 0.0;
            $medidor = new \Dompdf\Dompdf($opcoes);
            $medidor->setCallbacks([['event' => 'end_frame', 'f' => static function ($frame) use (&$fundo) {
                $caixa = $frame->get_border_box();
                $fundo = max($fundo, (float) $caixa['y'] + (float) $caixa['h']);
            }]]);
            $medidor->loadHtml($html, 'UTF-8');
            $medidor->setPaper([0, 0, 226.77, 14000]);
            $medidor->render();

            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->setPaper([0, 0, 226.77, $fundo + 14]); // 80 mm de largura; +margem inferior
        } else {
            $dompdf->loadHtml(self::htmlCompleto($d, true), 'UTF-8');
            $dompdf->setPaper('A4', 'portrait');
        }
        $dompdf->render();
        return (string) $dompdf->output();
    }
}
