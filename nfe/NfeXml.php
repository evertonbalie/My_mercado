<?php
require_once __DIR__ . '/ChaveAcesso.php';

/**
 * Leitura e geração de XML no layout oficial da NF-e / NFC-e versão 4.00
 * (namespace http://www.portalfiscal.inf.br/nfe).
 *
 * Formato interno ("nota canônica") usado em todo o módulo:
 * [
 *   'chave', 'modelo', 'serie', 'numero', 'data_emissao' (Y-m-d H:i:s), 'natureza',
 *   'emitente' => ['cnpj','nome','fantasia','ie','uf','municipio','cmun','logradouro','numero','bairro','cep'],
 *   'destinatario' => ['doc','nome','uf'],
 *   'itens' => [[ 'codigo','ean','descricao','ncm','cfop','unidade','quantidade','valor_unitario','valor_total','valor_desconto' ]],
 *   'valor_produtos','valor_desconto','valor_frete','valor_seguro','valor_outros','valor_total','valor_tributos',
 *   'pagamentos' => [[ 'tipo' => '01', 'valor' => 10.0 ]],
 *   'info_complementar', 'situacao' ('completa' | 'resumo'),
 *   'protocolo' => ['numero','data','cstat','motivo'] (opcional)
 * ]
 */
class NfeXml
{
    public const NS = 'http://www.portalfiscal.inf.br/nfe';

    public const FORMAS_PAGAMENTO = [
        '01' => 'Dinheiro', '02' => 'Cheque', '03' => 'Cartão de Crédito', '04' => 'Cartão de Débito',
        '05' => 'Crédito Loja', '10' => 'Vale Alimentação', '11' => 'Vale Refeição', '12' => 'Vale Presente',
        '13' => 'Vale Combustível', '15' => 'Boleto Bancário', '16' => 'Depósito Bancário',
        '17' => 'PIX', '18' => 'Transferência', '19' => 'Fidelidade/Cashback', '90' => 'Sem pagamento', '99' => 'Outros',
    ];

    // =====================================================================
    // LEITURA
    // =====================================================================

    /**
     * Lê um XML de NF-e/NFC-e (nfeProc, NFe ou resNFe) e devolve a nota canônica.
     * @throws InvalidArgumentException se o arquivo não for uma nota.
     */
    public static function ler(string $conteudo): array
    {
        $conteudo = trim($conteudo);
        // Remove BOM e lixo antes da declaração XML
        $conteudo = preg_replace('/^\xEF\xBB\xBF/', '', $conteudo) ?? $conteudo;
        if ($conteudo === '' || $conteudo[0] !== '<') {
            throw new InvalidArgumentException('O arquivo não é um XML.');
        }

        $dom = new DOMDocument();
        $anterior = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($conteudo, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($anterior);
        if (!$ok) {
            throw new InvalidArgumentException('XML mal formado: não foi possível ler o arquivo.');
        }

        $xp = new DOMXPath($dom);

        $inf = $xp->query('//*[local-name()="infNFe"]')->item(0);
        if ($inf instanceof DOMElement) {
            return self::lerInfNFe($xp, $inf);
        }

        $res = $xp->query('//*[local-name()="resNFe"]')->item(0);
        if ($res instanceof DOMElement) {
            return self::lerResumo($xp, $res);
        }

        throw new InvalidArgumentException('O XML não contém uma NF-e/NFC-e (tag infNFe não encontrada).');
    }

    private static function txt(DOMXPath $xp, string $caminho, ?DOMNode $ctx = null): string
    {
        // Converte "ide/nNF" em XPath com local-name(), independente de namespace.
        $partes = array_map(static fn($p) => '*[local-name()="' . $p . '"]', explode('/', $caminho));
        $no = $xp->query(implode('/', $partes), $ctx)->item(0);
        return $no ? trim($no->textContent) : '';
    }

    /** XPath livre (para caminhos com grupos variáveis). */
    private static function raw(DOMXPath $xp, string $expr, ?DOMNode $ctx = null): string
    {
        $no = $xp->query($expr, $ctx)->item(0);
        return $no ? trim($no->textContent) : '';
    }

    private static function num(DOMXPath $xp, string $caminho, ?DOMNode $ctx = null): float
    {
        $v = self::txt($xp, $caminho, $ctx);
        return $v === '' ? 0.0 : (float) $v;
    }

    private static function dataIso(string $valor): ?string
    {
        if ($valor === '') {
            return null;
        }
        try {
            $d = new DateTime($valor);
            $d->setTimezone(new DateTimeZone('America/Sao_Paulo'));
            return $d->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return null;
        }
    }

    private static function lerInfNFe(DOMXPath $xp, DOMElement $inf): array
    {
        $chave = preg_replace('/\D/', '', $inf->getAttribute('Id')) ?? '';

        $dataEmissao = self::txt($xp, 'ide/dhEmi', $inf) ?: self::txt($xp, 'ide/dEmi', $inf);

        $emitDoc = self::txt($xp, 'emit/CNPJ', $inf) ?: self::txt($xp, 'emit/CPF', $inf);
        $destDoc = self::txt($xp, 'dest/CNPJ', $inf) ?: self::txt($xp, 'dest/CPF', $inf);

        $itens = [];
        foreach ($xp->query('*[local-name()="det"]', $inf) as $det) {
            // Tributos do item: o grupo varia (ICMS00, ICMS20, ICMSSN102...), por isso o "*" no meio.
            $icms = static fn(string $tag) => self::raw($xp, './*[local-name()="imposto"]/*[local-name()="ICMS"]/*/*[local-name()="' . $tag . '"]', $det);
            $ipi = static fn(string $tag) => self::raw($xp, './*[local-name()="imposto"]/*[local-name()="IPI"]/*/*[local-name()="' . $tag . '"]', $det);
            $itens[] = [
                'orig' => $icms('orig'),
                'cst' => $icms('CST') !== '' ? $icms('CST') : $icms('CSOSN'),
                'bc_icms' => (float) $icms('vBC'),
                'valor_icms' => (float) $icms('vICMS'),
                'aliq_icms' => (float) $icms('pICMS'),
                'valor_ipi' => (float) $ipi('vIPI'),
                'aliq_ipi' => (float) $ipi('pIPI'),
                'cest' => self::txt($xp, 'prod/CEST', $det),
                'info_adicional' => self::txt($xp, 'infAdProd', $det),
                // O nº do item é atributo no leiaute oficial; alguns serviços o mandam como elemento.
                'n_item' => (int) ($det->getAttribute('nItem') ?: self::txt($xp, 'nItem', $det)),
                'codigo' => self::txt($xp, 'prod/cProd', $det),
                'ean' => self::eanValido(self::txt($xp, 'prod/cEAN', $det)),
                'descricao' => self::txt($xp, 'prod/xProd', $det),
                'ncm' => self::txt($xp, 'prod/NCM', $det),
                'cfop' => self::txt($xp, 'prod/CFOP', $det),
                'unidade' => self::txt($xp, 'prod/uCom', $det),
                'quantidade' => self::num($xp, 'prod/qCom', $det),
                'valor_unitario' => self::num($xp, 'prod/vUnCom', $det),
                'valor_total' => self::num($xp, 'prod/vProd', $det),
                'valor_desconto' => self::num($xp, 'prod/vDesc', $det),
            ];
        }

        $pagamentos = [];
        foreach ($xp->query('*[local-name()="pag"]/*[local-name()="detPag"]', $inf) as $dp) {
            $pagamentos[] = ['tipo' => self::txt($xp, 'tPag', $dp), 'valor' => self::num($xp, 'vPag', $dp)];
        }

        $protocolo = null;
        $prot = $xp->query('//*[local-name()="protNFe"]/*[local-name()="infProt"]')->item(0);
        if ($prot) {
            $protocolo = [
                'numero' => self::txt($xp, 'nProt', $prot),
                'data' => self::dataIso(self::txt($xp, 'dhRecbto', $prot)),
                'cstat' => self::txt($xp, 'cStat', $prot),
                'motivo' => self::txt($xp, 'xMotivo', $prot),
            ];
        }

        $tot = 'total/ICMSTot';
        return [
            'chave' => $chave,
            'modelo' => self::txt($xp, 'ide/mod', $inf),
            'serie' => self::txt($xp, 'ide/serie', $inf),
            'numero' => self::txt($xp, 'ide/nNF', $inf),
            'data_emissao' => self::dataIso($dataEmissao),
            'natureza' => self::txt($xp, 'ide/natOp', $inf),
            'tipo_operacao' => self::txt($xp, 'ide/tpNF', $inf), // 0 entrada, 1 saída
            'emitente' => [
                'cnpj' => $emitDoc,
                'nome' => self::txt($xp, 'emit/xNome', $inf),
                'fantasia' => self::txt($xp, 'emit/xFant', $inf),
                'ie' => self::txt($xp, 'emit/IE', $inf),
                'uf' => self::txt($xp, 'emit/enderEmit/UF', $inf),
                'municipio' => self::txt($xp, 'emit/enderEmit/xMun', $inf),
                'cmun' => self::txt($xp, 'emit/enderEmit/cMun', $inf),
                'logradouro' => self::txt($xp, 'emit/enderEmit/xLgr', $inf),
                'numero' => self::txt($xp, 'emit/enderEmit/nro', $inf),
                'bairro' => self::txt($xp, 'emit/enderEmit/xBairro', $inf),
                'cep' => self::txt($xp, 'emit/enderEmit/CEP', $inf),
                'complemento' => self::txt($xp, 'emit/enderEmit/xCpl', $inf),
                'fone' => self::txt($xp, 'emit/enderEmit/fone', $inf),
                'im' => self::txt($xp, 'emit/IM', $inf),
                'iest' => self::txt($xp, 'emit/IEST', $inf),
                'crt' => self::txt($xp, 'emit/CRT', $inf),
            ],
            'destinatario' => [
                'doc' => $destDoc,
                'nome' => self::txt($xp, 'dest/xNome', $inf),
                'uf' => self::txt($xp, 'dest/enderDest/UF', $inf),
                'ie' => self::txt($xp, 'dest/IE', $inf),
                'logradouro' => self::txt($xp, 'dest/enderDest/xLgr', $inf),
                'numero' => self::txt($xp, 'dest/enderDest/nro', $inf),
                'complemento' => self::txt($xp, 'dest/enderDest/xCpl', $inf),
                'bairro' => self::txt($xp, 'dest/enderDest/xBairro', $inf),
                'municipio' => self::txt($xp, 'dest/enderDest/xMun', $inf),
                'cep' => self::txt($xp, 'dest/enderDest/CEP', $inf),
                'fone' => self::txt($xp, 'dest/enderDest/fone', $inf),
                'email' => self::txt($xp, 'dest/email', $inf),
            ],
            'data_saida' => self::dataIso(self::txt($xp, 'ide/dhSaiEnt', $inf)),
            'impostos' => [
                'bc_icms' => self::num($xp, "$tot/vBC", $inf),
                'icms' => self::num($xp, "$tot/vICMS", $inf),
                'bc_icms_st' => self::num($xp, "$tot/vBCST", $inf),
                'icms_st' => self::num($xp, "$tot/vST", $inf),
                'ii' => self::num($xp, "$tot/vII", $inf),
                'ipi' => self::num($xp, "$tot/vIPI", $inf),
                'pis' => self::num($xp, "$tot/vPIS", $inf),
                'cofins' => self::num($xp, "$tot/vCOFINS", $inf),
                'icms_uf_remet' => self::num($xp, "$tot/vICMSUFRemet", $inf),
                'icms_uf_dest' => self::num($xp, "$tot/vICMSUFDest", $inf),
                'fcp_uf_dest' => self::num($xp, "$tot/vFCPUFDest", $inf),
            ],
            'transporte' => [
                'mod_frete' => self::txt($xp, 'transp/modFrete', $inf),
                'nome' => self::txt($xp, 'transp/transporta/xNome', $inf),
                'doc' => self::txt($xp, 'transp/transporta/CNPJ', $inf) ?: self::txt($xp, 'transp/transporta/CPF', $inf),
                'ie' => self::txt($xp, 'transp/transporta/IE', $inf),
                'endereco' => self::txt($xp, 'transp/transporta/xEnder', $inf),
                'municipio' => self::txt($xp, 'transp/transporta/xMun', $inf),
                'uf' => self::txt($xp, 'transp/transporta/UF', $inf),
                'placa' => self::txt($xp, 'transp/veicTransp/placa', $inf),
                'placa_uf' => self::txt($xp, 'transp/veicTransp/UF', $inf),
                'antt' => self::txt($xp, 'transp/veicTransp/RNTC', $inf),
                'volumes' => self::txt($xp, 'transp/vol/qVol', $inf),
                'especie' => self::txt($xp, 'transp/vol/esp', $inf),
                'marca' => self::txt($xp, 'transp/vol/marca', $inf),
                'numeracao' => self::txt($xp, 'transp/vol/nVol', $inf),
                'peso_bruto' => self::txt($xp, 'transp/vol/pesoB', $inf),
                'peso_liquido' => self::txt($xp, 'transp/vol/pesoL', $inf),
            ],
            'duplicatas' => array_map(static fn($d) => [
                'numero' => self::txt($xp, 'nDup', $d),
                'vencimento' => self::txt($xp, 'dVenc', $d),
                'valor' => self::num($xp, 'vDup', $d),
            ], iterator_to_array($xp->query('*[local-name()="cobr"]/*[local-name()="dup"]', $inf))),
            'info_fisco' => self::txt($xp, 'infAdic/infAdFisco', $inf),
            'qrcode' => self::raw($xp, '//*[local-name()="infNFeSupl"]/*[local-name()="qrCode"]'),
            'url_consulta' => self::raw($xp, '//*[local-name()="infNFeSupl"]/*[local-name()="urlChave"]'),
            'itens' => $itens,
            'valor_produtos' => self::num($xp, "$tot/vProd", $inf),
            'valor_desconto' => self::num($xp, "$tot/vDesc", $inf),
            'valor_frete' => self::num($xp, "$tot/vFrete", $inf),
            'valor_seguro' => self::num($xp, "$tot/vSeg", $inf),
            'valor_outros' => self::num($xp, "$tot/vOutro", $inf),
            'valor_total' => self::num($xp, "$tot/vNF", $inf),
            'valor_tributos' => self::num($xp, "$tot/vTotTrib", $inf),
            'pagamentos' => $pagamentos,
            'info_complementar' => self::txt($xp, 'infAdic/infCpl', $inf),
            'situacao' => 'completa',
            'protocolo' => $protocolo,
        ];
    }

    /** resNFe: resumo devolvido pela Distribuição DF-e antes da manifestação. Não tem itens. */
    private static function lerResumo(DOMXPath $xp, DOMElement $res): array
    {
        $chave = self::txt($xp, 'chNFe', $res);
        $info = ChaveAcesso::valida($chave) ? ChaveAcesso::decompor($chave) : ['modelo' => '55', 'serie' => '', 'numero' => ''];
        return [
            'chave' => $chave,
            'modelo' => $info['modelo'],
            'serie' => $info['serie'],
            'numero' => $info['numero'],
            'data_emissao' => self::dataIso(self::txt($xp, 'dhEmi', $res)),
            'natureza' => '',
            'tipo_operacao' => self::txt($xp, 'tpNF', $res),
            'emitente' => [
                'cnpj' => self::txt($xp, 'CNPJ', $res) ?: self::txt($xp, 'CPF', $res),
                'nome' => self::txt($xp, 'xNome', $res),
                'ie' => self::txt($xp, 'IE', $res),
                'uf' => $info['uf'] ?? '',
            ],
            'destinatario' => ['doc' => '', 'nome' => ''],
            'itens' => [],
            'valor_produtos' => self::num($xp, 'vNF', $res),
            'valor_desconto' => 0.0,
            'valor_frete' => 0.0,
            'valor_seguro' => 0.0,
            'valor_outros' => 0.0,
            'valor_total' => self::num($xp, 'vNF', $res),
            'valor_tributos' => 0.0,
            'pagamentos' => [],
            'info_complementar' => '',
            'situacao' => 'resumo',
            'protocolo' => ['numero' => self::txt($xp, 'nProt', $res), 'data' => null, 'cstat' => self::txt($xp, 'cSitNFe', $res), 'motivo' => ''],
        ];
    }

    /** "SEM GTIN" e códigos internos não são EAN. */
    public static function eanValido(string $ean): string
    {
        $ean = trim($ean);
        return preg_match('/^(\d{8}|\d{12}|\d{13}|\d{14})$/', $ean) ? $ean : '';
    }

    // =====================================================================
    // GERAÇÃO
    // =====================================================================

    private static function dec($v, int $casas = 2): string
    {
        return number_format((float) $v, $casas, '.', '');
    }

    /** Remove caracteres que o leiaute não aceita e corta no tamanho máximo do campo. */
    private static function limparTexto(?string $s, int $max = 120): string
    {
        $s = preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string) $s) ?? '';
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        return mb_substr($s, 0, $max, 'UTF-8');
    }

    /**
     * Gera o XML (nfeProc versão 4.00) a partir da nota canônica.
     *
     * Quando a nota não veio da SEFAZ (consulta pública, digitação manual), o XML é uma
     * reconstrução: segue o leiaute oficial para que ERPs e contadores consigam ler, mas não
     * tem assinatura digital nem protocolo, e por isso não tem validade fiscal. Isso é
     * registrado em infAdic/infCpl.
     */
    public static function gerar(array $n): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $el = static function (DOMElement $pai, string $tag, $valor = null) use ($dom): DOMElement {
            $e = $dom->createElementNS(self::NS, $tag);
            if ($valor !== null) {
                $e->appendChild($dom->createTextNode((string) $valor));
            }
            $pai->appendChild($e);
            return $e;
        };

        $chave = (string) ($n['chave'] ?? '');
        $info = ChaveAcesso::valida($chave) ? ChaveAcesso::decompor($chave) : null;
        $modelo = (string) ($n['modelo'] ?? ($info['modelo'] ?? '65'));
        $emit = $n['emitente'] ?? [];
        $dest = $n['destinatario'] ?? [];
        $uf = strtoupper((string) ($emit['uf'] ?? ($info['uf'] ?? 'PA'))) ?: 'PA';

        $proc = $dom->createElementNS(self::NS, 'nfeProc');
        $proc->setAttribute('versao', '4.00');
        $dom->appendChild($proc);

        $nfe = $el($proc, 'NFe');
        $inf = $el($nfe, 'infNFe');
        $inf->setAttribute('versao', '4.00');
        $inf->setAttribute('Id', 'NFe' . $chave);

        // --- ide ---
        $dh = !empty($n['data_emissao']) ? new DateTime($n['data_emissao'], new DateTimeZone('America/Sao_Paulo')) : new DateTime('now', new DateTimeZone('America/Sao_Paulo'));
        $ide = $el($inf, 'ide');
        $el($ide, 'cUF', $info['cuf'] ?? ChaveAcesso::cufDaUf($uf));
        $el($ide, 'cNF', $info['codigo'] ?? '00000000');
        $el($ide, 'natOp', self::limparTexto($n['natureza'] ?? '', 60) ?: 'VENDA');
        $el($ide, 'mod', $modelo);
        $el($ide, 'serie', (string) (int) ($n['serie'] ?? ($info['serie'] ?? 1)));
        $el($ide, 'nNF', (string) (int) ($n['numero'] ?? ($info['numero'] ?? 0)));
        $el($ide, 'dhEmi', $dh->format('Y-m-d\TH:i:sP'));
        $el($ide, 'tpNF', '1');
        $el($ide, 'idDest', '1');
        $el($ide, 'cMunFG', ($emit['cmun'] ?? '') ?: '1501402'); // Belém, quando não informado
        $el($ide, 'tpImp', $modelo === '65' ? '4' : '1');
        $el($ide, 'tpEmis', $info['tp_emis'] ?? '1');
        $el($ide, 'cDV', $info['dv'] ?? '0');
        $el($ide, 'tpAmb', '1');
        $el($ide, 'finNFe', '1');
        $el($ide, 'indFinal', '1');
        $el($ide, 'indPres', '1');
        $el($ide, 'procEmi', '0');
        $el($ide, 'verProc', 'My_mercado 1.0');

        // --- emit ---
        $emitDoc = Documento::limpar($emit['cnpj'] ?? ($info['emitente_doc'] ?? ''));
        $e = $el($inf, 'emit');
        $el($e, strlen($emitDoc) === 11 ? 'CPF' : 'CNPJ', $emitDoc);
        $el($e, 'xNome', self::limparTexto($emit['nome'] ?? '', 60) ?: 'NAO INFORMADO');
        if (!empty($emit['fantasia'])) {
            $el($e, 'xFant', self::limparTexto($emit['fantasia'], 60));
        }
        $end = $el($e, 'enderEmit');
        $el($end, 'xLgr', self::limparTexto($emit['logradouro'] ?? '', 60) ?: 'NAO INFORMADO');
        $el($end, 'nro', self::limparTexto($emit['numero'] ?? '', 60) ?: 'SN');
        $el($end, 'xBairro', self::limparTexto($emit['bairro'] ?? '', 60) ?: 'NAO INFORMADO');
        $el($end, 'cMun', ($emit['cmun'] ?? '') ?: '1501402');
        $el($end, 'xMun', self::limparTexto($emit['municipio'] ?? '', 60) ?: 'NAO INFORMADO');
        $el($end, 'UF', $uf);
        if (!empty($emit['cep'])) {
            $el($end, 'CEP', Documento::limpar($emit['cep']));
        }
        $el($end, 'cPais', '1058');
        $el($end, 'xPais', 'BRASIL');
        $el($e, 'IE', Documento::limpar($emit['ie'] ?? '') ?: 'ISENTO');
        $el($e, 'CRT', '3');

        // --- dest ---
        $destDoc = Documento::limpar($dest['doc'] ?? '');
        if ($destDoc !== '') {
            $d = $el($inf, 'dest');
            $el($d, strlen($destDoc) === 11 ? 'CPF' : 'CNPJ', $destDoc);
            if (!empty($dest['nome'])) {
                $el($d, 'xNome', self::limparTexto($dest['nome'], 60));
            }
            $el($d, 'indIEDest', '9');
        }

        // --- det ---
        $somaProd = 0.0;
        $somaDesc = 0.0;
        foreach (array_values($n['itens'] ?? []) as $i => $it) {
            $qtd = (float) ($it['quantidade'] ?? 0);
            $vun = (float) ($it['valor_unitario'] ?? 0);
            $vprod = isset($it['valor_total']) && (float) $it['valor_total'] > 0 ? (float) $it['valor_total'] : round($qtd * $vun, 2);
            $vdesc = (float) ($it['valor_desconto'] ?? 0);
            $somaProd += $vprod;
            $somaDesc += $vdesc;
            $ean = self::eanValido((string) ($it['ean'] ?? '')) ?: 'SEM GTIN';
            $un = self::limparTexto($it['unidade'] ?? 'UN', 6) ?: 'UN';

            $det = $el($inf, 'det');
            $det->setAttribute('nItem', (string) ($i + 1));
            $p = $el($det, 'prod');
            $el($p, 'cProd', self::limparTexto($it['codigo'] ?? '', 60) ?: (string) ($i + 1));
            $el($p, 'cEAN', $ean);
            $el($p, 'xProd', self::limparTexto($it['descricao'] ?? '', 120) ?: 'ITEM ' . ($i + 1));
            $el($p, 'NCM', preg_match('/^\d{8}$/', (string) ($it['ncm'] ?? '')) ? $it['ncm'] : '00000000');
            $el($p, 'CFOP', preg_match('/^\d{4}$/', (string) ($it['cfop'] ?? '')) ? $it['cfop'] : '5102');
            $el($p, 'uCom', $un);
            $el($p, 'qCom', self::dec($qtd, 4));
            $el($p, 'vUnCom', self::dec($vun, 10));
            $el($p, 'vProd', self::dec($vprod));
            $el($p, 'cEANTrib', $ean);
            $el($p, 'uTrib', $un);
            $el($p, 'qTrib', self::dec($qtd, 4));
            $el($p, 'vUnTrib', self::dec($vun, 10));
            if ($vdesc > 0) {
                $el($p, 'vDesc', self::dec($vdesc));
            }
            $el($p, 'indTot', '1');
            // Os tributos por item não aparecem na consulta pública; fica só o total aproximado.
            $imp = $el($det, 'imposto');
            $el($imp, 'vTotTrib', '0.00');
        }

        // --- total ---
        $vProd = (float) ($n['valor_produtos'] ?? 0) ?: $somaProd;
        $vDesc = (float) ($n['valor_desconto'] ?? 0) ?: $somaDesc;
        $vFrete = (float) ($n['valor_frete'] ?? 0);
        $vSeg = (float) ($n['valor_seguro'] ?? 0);
        $vOutro = (float) ($n['valor_outros'] ?? 0);
        $vNF = (float) ($n['valor_total'] ?? 0) ?: round($vProd - $vDesc + $vFrete + $vSeg + $vOutro, 2);

        $tot = $el($el($inf, 'total'), 'ICMSTot');
        foreach ([
            'vBC' => 0, 'vICMS' => 0, 'vICMSDeson' => 0, 'vFCP' => 0, 'vBCST' => 0, 'vST' => 0,
            'vFCPST' => 0, 'vFCPSTRet' => 0, 'vProd' => $vProd, 'vFrete' => $vFrete, 'vSeg' => $vSeg,
            'vDesc' => $vDesc, 'vII' => 0, 'vIPI' => 0, 'vIPIDevol' => 0, 'vPIS' => 0, 'vCOFINS' => 0,
            'vOutro' => $vOutro, 'vNF' => $vNF, 'vTotTrib' => (float) ($n['valor_tributos'] ?? 0),
        ] as $tag => $valor) {
            $el($tot, $tag, self::dec($valor));
        }

        $transp = $el($inf, 'transp');
        $el($transp, 'modFrete', '9');

        // --- pag ---
        $pag = $el($inf, 'pag');
        $pagamentos = $n['pagamentos'] ?? [];
        if (!$pagamentos) {
            $pagamentos = [['tipo' => '99', 'valor' => $vNF]];
        }
        foreach ($pagamentos as $pg) {
            $dp = $el($pag, 'detPag');
            $tipo = str_pad((string) ($pg['tipo'] ?? '99'), 2, '0', STR_PAD_LEFT);
            $el($dp, 'tPag', isset(self::FORMAS_PAGAMENTO[$tipo]) ? $tipo : '99');
            if ($tipo === '99') {
                $el($dp, 'xPag', 'NAO INFORMADO');
            }
            $el($dp, 'vPag', self::dec($pg['valor'] ?? $vNF));
        }

        // --- infAdic ---
        $obs = trim((string) ($n['info_complementar'] ?? ''));
        if (empty($n['protocolo']['numero'])) {
            $obs = trim($obs . ' | Documento reconstruido pelo My_mercado (' . ($n['origem'] ?? 'manual')
                . '). Sem assinatura digital e sem protocolo de autorizacao: serve para controle interno, nao tem validade fiscal.', ' |');
        }
        if ($obs !== '') {
            $el($el($inf, 'infAdic'), 'infCpl', self::limparTexto($obs, 5000));
        }

        // --- protNFe (só quando conhecemos o protocolo de autorização) ---
        if (!empty($n['protocolo']['numero'])) {
            $prot = $el($proc, 'protNFe');
            $prot->setAttribute('versao', '4.00');
            $ip = $el($prot, 'infProt');
            $el($ip, 'tpAmb', '1');
            $el($ip, 'verAplic', 'SEFAZ');
            $el($ip, 'chNFe', $chave);
            if (!empty($n['protocolo']['data'])) {
                $el($ip, 'dhRecbto', (new DateTime($n['protocolo']['data'], new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d\TH:i:sP'));
            }
            $el($ip, 'nProt', $n['protocolo']['numero']);
            $el($ip, 'cStat', $n['protocolo']['cstat'] ?: '100');
            $el($ip, 'xMotivo', $n['protocolo']['motivo'] ?: 'Autorizado o uso da NF-e');
        }

        return $dom->saveXML();
    }
}
