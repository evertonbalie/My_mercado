<?php
require_once __DIR__ . '/ChaveAcesso.php';

/**
 * Download automático do XML de NF-e (modelo 55) pela chave, direto da SEFAZ,
 * usando o webservice nacional "NFeDistribuicaoDFe" (consulta por chave: consChNFe).
 *
 * Requisitos (exigência da Receita, não do sistema):
 *  - Certificado digital A1 (.pfx) do CNPJ (ou CPF) que aparece na nota como destinatário.
 *  - A nota precisa ter sido emitida contra esse CNPJ/CPF.
 *
 * Primeira consulta: a SEFAZ costuma devolver só o resumo (resNFe). Para liberar o XML
 * completo é preciso registrar a "Ciência da Operação" (evento 210210) e consultar de novo,
 * o que é feito por manifestarCiencia().
 *
 * NFC-e (modelo 65) não é distribuída por este serviço: para ela o sistema usa a consulta
 * pública da SEFA (importar.php).
 */
class SefazDistribuicao
{
    private const URL_DIST = [
        1 => 'https://www1.nfe.fazenda.gov.br/NFeDistribuicaoDFe/NFeDistribuicaoDFe.asmx',
        2 => 'https://hom1.nfe.fazenda.gov.br/NFeDistribuicaoDFe/NFeDistribuicaoDFe.asmx',
    ];
    private const URL_EVENTO = [
        1 => 'https://www.nfe.fazenda.gov.br/NFeRecepcaoEvento4/NFeRecepcaoEvento4.asmx',
        2 => 'https://hom1.nfe.fazenda.gov.br/NFeRecepcaoEvento4/NFeRecepcaoEvento4.asmx',
    ];
    private const WSDL_DIST = 'http://www.portalfiscal.inf.br/nfe/wsdl/NFeDistribuicaoDFe';
    private const WSDL_EVENTO = 'http://www.portalfiscal.inf.br/nfe/wsdl/NFeRecepcaoEvento4';
    private const NS = 'http://www.portalfiscal.inf.br/nfe';

    private array $cfg;
    private ?array $certificado = null;

    public function __construct(?array $cfg = null)
    {
        $this->cfg = $cfg ?? self::carregarConfig();
    }

    public static function carregarConfig(): array
    {
        $arquivo = __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
        $cfg = is_file($arquivo) ? (require $arquivo) : [];
        return is_array($cfg) ? $cfg : [];
    }

    /** Há certificado configurado? (não valida a senha) */
    public static function configurado(?array $cfg = null): bool
    {
        $cfg = $cfg ?? self::carregarConfig();
        return !empty($cfg['certificado']['arquivo']) && is_file($cfg['certificado']['arquivo'])
            && !empty($cfg['documento']);
    }

    private function ambiente(): int
    {
        return (int) ($this->cfg['ambiente'] ?? 1) === 2 ? 2 : 1;
    }

    private function documento(): string
    {
        return Documento::limpar($this->cfg['documento'] ?? '');
    }

    // ---------------------------------------------------------------------
    // Certificado
    // ---------------------------------------------------------------------

    private function certificado(): array
    {
        if ($this->certificado !== null) {
            return $this->certificado;
        }
        $arq = $this->cfg['certificado']['arquivo'] ?? '';
        if ($arq === '' || !is_file($arq)) {
            throw new RuntimeException('Certificado digital A1 não configurado. Edite nfe/config.php.');
        }
        $pfx = file_get_contents($arq);
        $certs = [];
        if (!openssl_pkcs12_read($pfx, $certs, (string) ($this->cfg['certificado']['senha'] ?? ''))) {
            $erro = openssl_error_string() ?: '';
            if (stripos($erro, 'unsupported') !== false) {
                throw new RuntimeException('O certificado usa criptografia antiga que o OpenSSL 3 não abre. '
                    . 'Reexporte o .pfx (ex.: openssl pkcs12 -legacy -in antigo.pfx -nodes -out tmp.pem && openssl pkcs12 -export -in tmp.pem -out novo.pfx).');
            }
            throw new RuntimeException('Não foi possível abrir o certificado: senha incorreta ou arquivo inválido.');
        }
        $info = openssl_x509_parse($certs['cert']);
        if ($info && isset($info['validTo_time_t']) && $info['validTo_time_t'] < time()) {
            throw new RuntimeException('O certificado digital venceu em ' . date('d/m/Y', $info['validTo_time_t']) . '.');
        }
        return $this->certificado = ['cert' => $certs['cert'], 'key' => $certs['pkey']];
    }

    // ---------------------------------------------------------------------
    // SOAP
    // ---------------------------------------------------------------------

    private function soap(string $url, string $action, string $corpo): DOMXPath
    {
        $cert = $this->certificado();
        $envelope = '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap12:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:soap12="http://www.w3.org/2003/05/soap-envelope">'
            . '<soap12:Body>' . $corpo . '</soap12:Body></soap12:Envelope>';

        // O cURL precisa do certificado e da chave em arquivos PEM.
        $tmpCert = tempnam(sys_get_temp_dir(), 'nfc');
        $tmpKey = tempnam(sys_get_temp_dir(), 'nfk');
        file_put_contents($tmpCert, $cert['cert']);
        file_put_contents($tmpKey, $cert['key']);

        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $envelope,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_SSLCERT => $tmpCert,
                CURLOPT_SSLKEY => $tmpKey,
                CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                // A cadeia ICP-Brasil da SEFAZ não vem no pacote de CAs padrão do PHP.
                // Para validar, aponte 'cadeia_ca' para o arquivo da cadeia ICP-Brasil.
                CURLOPT_SSL_VERIFYPEER => !empty($this->cfg['cadeia_ca']),
                CURLOPT_SSL_VERIFYHOST => !empty($this->cfg['cadeia_ca']) ? 2 : 0,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/soap+xml; charset=utf-8; action="' . $action . '"',
                ],
            ]);
            if (!empty($this->cfg['cadeia_ca'])) {
                curl_setopt($ch, CURLOPT_CAINFO, $this->cfg['cadeia_ca']);
            }
            $resposta = curl_exec($ch);
            $erro = curl_error($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        } finally {
            @unlink($tmpCert);
            @unlink($tmpKey);
        }

        if ($resposta === false || $resposta === '') {
            throw new RuntimeException('Sem resposta da SEFAZ: ' . ($erro ?: 'conexão falhou'));
        }
        $dom = new DOMDocument();
        if (!@$dom->loadXML($resposta)) {
            throw new RuntimeException('A SEFAZ respondeu algo que não é XML (HTTP ' . $http . ').');
        }
        return new DOMXPath($dom);
    }

    private static function valor(DOMXPath $xp, string $tag, ?DOMNode $ctx = null): string
    {
        $no = $xp->query('.//*[local-name()="' . $tag . '"]', $ctx ?? $xp->document->documentElement)->item(0);
        return $no ? trim($no->textContent) : '';
    }

    // ---------------------------------------------------------------------
    // Distribuição DF-e por chave
    // ---------------------------------------------------------------------

    /**
     * @return array{cstat:string, motivo:string, documentos: array<int, array{schema:string, xml:string}>}
     *   cstat 138 = documento localizado; 137 = nenhum documento; 656 = consumo indevido (aguarde 1h)
     */
    public function consultarChave(string $chave): array
    {
        $chave = ChaveAcesso::limpar($chave);
        $doc = $this->documento();
        $tagDoc = strlen($doc) === 11 ? 'CPF' : 'CNPJ';
        $cufAutor = (string) ($this->cfg['uf_autor'] ?? '15');

        $dist = '<distDFeInt xmlns="' . self::NS . '" versao="1.01">'
            . '<tpAmb>' . $this->ambiente() . '</tpAmb>'
            . '<cUFAutor>' . $cufAutor . '</cUFAutor>'
            . "<$tagDoc>$doc</$tagDoc>"
            . '<consChNFe><chNFe>' . $chave . '</chNFe></consChNFe>'
            . '</distDFeInt>';

        $corpo = '<nfeDistDFeInteresse xmlns="' . self::WSDL_DIST . '"><nfeDadosMsg>' . $dist . '</nfeDadosMsg></nfeDistDFeInteresse>';
        $xp = $this->soap(self::URL_DIST[$this->ambiente()], self::WSDL_DIST . '/nfeDistDFeInteresse', $corpo);

        $ret = $xp->query('//*[local-name()="retDistDFeInt"]')->item(0);
        if (!$ret) {
            $falha = self::valor($xp, 'Text') ?: self::valor($xp, 'faultstring');
            throw new RuntimeException('Resposta inesperada da SEFAZ' . ($falha ? ': ' . $falha : '.'));
        }

        $documentos = [];
        foreach ($xp->query('.//*[local-name()="docZip"]', $ret) as $zip) {
            $bin = base64_decode(trim($zip->textContent), true);
            $xml = $bin !== false ? @gzdecode($bin) : false;
            if ($xml !== false) {
                $documentos[] = ['schema' => $zip->getAttribute('schema'), 'xml' => $xml];
            }
        }

        return [
            'cstat' => self::valor($xp, 'cStat', $ret),
            'motivo' => self::valor($xp, 'xMotivo', $ret),
            'documentos' => $documentos,
        ];
    }

    // ---------------------------------------------------------------------
    // Manifestação do destinatário: Ciência da Operação (210210)
    // ---------------------------------------------------------------------

    /** @return array{cstat:string, motivo:string, ok:bool} ok também quando já estava manifestada (573). */
    public function manifestarCiencia(string $chave): array
    {
        $chave = ChaveAcesso::limpar($chave);
        $doc = $this->documento();
        $tagDoc = strlen($doc) === 11 ? 'CPF' : 'CNPJ';
        $tpEvento = '210210';
        $seq = '1';
        $id = 'ID' . $tpEvento . $chave . str_pad($seq, 2, '0', STR_PAD_LEFT);
        $dh = (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d\TH:i:sP');

        $evento = '<evento xmlns="' . self::NS . '" versao="1.00"><infEvento Id="' . $id . '">'
            . '<cOrgao>91</cOrgao><tpAmb>' . $this->ambiente() . '</tpAmb>'
            . "<$tagDoc>$doc</$tagDoc>"
            . '<chNFe>' . $chave . '</chNFe><dhEvento>' . $dh . '</dhEvento>'
            . '<tpEvento>' . $tpEvento . '</tpEvento><nSeqEvento>' . $seq . '</nSeqEvento><verEvento>1.00</verEvento>'
            . '<detEvento versao="1.00"><descEvento>Ciencia da Operacao</descEvento></detEvento>'
            . '</infEvento></evento>';

        $eventoAssinado = $this->assinar($evento, 'infEvento');
        $env = '<envEvento xmlns="' . self::NS . '" versao="1.00"><idLote>' . substr((string) time(), -10) . '</idLote>'
            . preg_replace('/^<\?xml[^>]*\?>\s*/', '', $eventoAssinado) . '</envEvento>';

        $corpo = '<nfeDadosMsg xmlns="' . self::WSDL_EVENTO . '">' . $env . '</nfeDadosMsg>';
        $xp = $this->soap(self::URL_EVENTO[$this->ambiente()], self::WSDL_EVENTO . '/nfeRecepcaoEvento', $corpo);

        $retEvento = $xp->query('//*[local-name()="retEvento"]/*[local-name()="infEvento"]')->item(0);
        $cstat = $retEvento ? self::valor($xp, 'cStat', $retEvento) : self::valor($xp, 'cStat');
        $motivo = $retEvento ? self::valor($xp, 'xMotivo', $retEvento) : self::valor($xp, 'xMotivo');

        return ['cstat' => $cstat, 'motivo' => $motivo, 'ok' => in_array($cstat, ['135', '136', '573'], true)];
    }

    /** Assinatura XMLDSig enveloped (RSA-SHA1, C14N) exigida pelo leiaute da NF-e. */
    private function assinar(string $xml, string $tagAssinada): string
    {
        $cert = $this->certificado();
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);

        /** @var DOMElement $no */
        $no = $dom->getElementsByTagName($tagAssinada)->item(0);
        $id = $no->getAttribute('Id');
        $digest = base64_encode(sha1($no->C14N(false, false), true));

        $dsig = 'http://www.w3.org/2000/09/xmldsig#';
        $sig = $dom->createElementNS($dsig, 'Signature');
        $no->parentNode->appendChild($sig);

        $signedInfo = $dom->createElementNS($dsig, 'SignedInfo');
        $sig->appendChild($signedInfo);
        $add = static function (DOMElement $pai, string $tag, array $attrs = [], ?string $texto = null) use ($dom, $dsig): DOMElement {
            $e = $dom->createElementNS($dsig, $tag);
            foreach ($attrs as $k => $v) {
                $e->setAttribute($k, $v);
            }
            if ($texto !== null) {
                $e->appendChild($dom->createTextNode($texto));
            }
            $pai->appendChild($e);
            return $e;
        };
        $add($signedInfo, 'CanonicalizationMethod', ['Algorithm' => 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315']);
        $add($signedInfo, 'SignatureMethod', ['Algorithm' => 'http://www.w3.org/2000/09/xmldsig#rsa-sha1']);
        $ref = $add($signedInfo, 'Reference', ['URI' => '#' . $id]);
        $tr = $add($ref, 'Transforms');
        $add($tr, 'Transform', ['Algorithm' => 'http://www.w3.org/2000/09/xmldsig#enveloped-signature']);
        $add($tr, 'Transform', ['Algorithm' => 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315']);
        $add($ref, 'DigestMethod', ['Algorithm' => 'http://www.w3.org/2000/09/xmldsig#sha1']);
        $add($ref, 'DigestValue', [], $digest);

        $assinatura = '';
        if (!openssl_sign($signedInfo->C14N(false, false), $assinatura, $cert['key'], OPENSSL_ALGO_SHA1)) {
            throw new RuntimeException('Falha ao assinar o evento com o certificado.');
        }
        $add($sig, 'SignatureValue', [], base64_encode($assinatura));
        $keyInfo = $add($sig, 'KeyInfo');
        $x509 = $add($keyInfo, 'X509Data');
        $corpoCert = preg_replace('/-----[A-Z ]+-----|\s+/', '', $cert['cert']);
        $add($x509, 'X509Certificate', [], $corpoCert);

        return $dom->saveXML($dom->documentElement);
    }
}
