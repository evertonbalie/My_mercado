<?php
require_once __DIR__ . '/ChaveAcesso.php';
require_once __DIR__ . '/SefazDistribuicao.php';

/**
 * Integração com o Meu Danfe (meudanfe.com.br) para obter o XML de NF-e modelo 55 pela chave.
 *
 * Dois modos:
 *  1. API oficial v2 (https://api.meudanfe.com.br/v2), com Api-Key criada na Área do Cliente
 *     (web.meudanfe.com.br > API / Integração). Totalmente automático.
 *     Custo informado pelo Meu Danfe: R$ 0,03 por busca de NF-e via chave; o download do XML é grátis.
 *  2. Site gratuito (meudanfe.com.br), que exige captcha: o usuário resolve o captcha e clica em
 *     "Baixar XML"; o sistema encontra o arquivo na pasta Downloads e importa (procurarNoDownloads).
 *     O captcha NÃO é automatizado, de propósito (termos de uso do site).
 *
 * O Meu Danfe só busca NF-e modelo 55. NFC-e (65) segue pela consulta da SEFA.
 */
class MeuDanfe
{
    public const URL_SITE = 'https://meudanfe.com.br/';
    private const URL_API = 'https://api.meudanfe.com.br/v2';

    private string $apiKey;

    public function __construct(string $apiKey)
    {
        $this->apiKey = trim($apiKey);
    }

    public static function apiKeyConfigurada(?array $cfg = null): string
    {
        $cfg = $cfg ?? SefazDistribuicao::carregarConfig();
        return trim((string) ($cfg['meudanfe_api_key'] ?? ''));
    }

    // ---------------------------------------------------------------------
    // API oficial
    // ---------------------------------------------------------------------

    private function requisicao(string $metodo, string $caminho): array
    {
        $ch = curl_init(self::URL_API . $caminho);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_HTTPHEADER => ['Api-Key: ' . $this->apiKey, 'Accept: application/json', 'Content-Length: 0'],
        ]);
        if ($metodo === 'PUT') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, '');
        }
        $corpo = curl_exec($ch);
        $erro = curl_error($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($corpo === false) {
            throw new RuntimeException('Sem conexão com a API do Meu Danfe: ' . $erro);
        }
        $mensagens = [
            400 => 'Chave de acesso recusada pelo Meu Danfe.',
            401 => 'Api-Key do Meu Danfe ausente ou inválida. Confira nfe/config.php.',
            402 => 'Sem saldo/créditos na conta do Meu Danfe.',
            403 => 'A Api-Key do Meu Danfe foi substituída. Copie a nova na Área do Cliente.',
            404 => 'Nota não encontrada na sua Área do Cliente do Meu Danfe.',
            429 => 'Muitas consultas seguidas: o Meu Danfe bloqueou temporariamente. Aguarde e tente de novo.',
        ];
        if ($http !== 200) {
            throw new RuntimeException($mensagens[$http] ?? "A API do Meu Danfe respondeu HTTP $http.");
        }
        $json = json_decode($corpo, true);
        if (!is_array($json)) {
            throw new RuntimeException('Resposta inesperada da API do Meu Danfe.');
        }
        return $json;
    }

    /**
     * Busca a NF-e pela chave e devolve o XML autorizado.
     * Faz o PUT /fd/add/{chave} e repete a consulta de status (intervalo de 2 s, acima do
     * mínimo de 1 s exigido pelo Meu Danfe) até OK, NOT_FOUND, ERROR ou o tempo limite.
     *
     * @return array{status:string, mensagem:string, xml:?string}
     */
    public function buscarXml(string $chave, int $limiteSegundos = 40): array
    {
        $chave = ChaveAcesso::limpar($chave);
        $inicio = time();
        do {
            $r = $this->requisicao('PUT', '/fd/add/' . $chave);
            $status = (string) ($r['status'] ?? '');
            if (!in_array($status, ['WAITING', 'SEARCHING'], true)) {
                break;
            }
            sleep(2);
        } while (time() - $inicio < $limiteSegundos);

        if ($status === 'OK') {
            $x = $this->requisicao('GET', '/fd/get/xml/' . $chave);
            $xml = (string) ($x['data'] ?? '');
            if ($xml === '') {
                throw new RuntimeException('O Meu Danfe encontrou a nota mas não devolveu o XML.');
            }
            return ['status' => 'OK', 'mensagem' => 'XML obtido pelo Meu Danfe.', 'xml' => $xml];
        }

        $textos = [
            'NOT_FOUND' => 'O Meu Danfe não encontrou esta NF-e (chave inexistente ou ainda não disponível).',
            'ERROR' => 'O Meu Danfe não conseguiu consultar a nota agora: ' . ($r['statusMessage'] ?? 'erro desconhecido') . '.',
            'WAITING' => 'A consulta ainda está na fila do Meu Danfe. Tente de novo em alguns instantes (não há nova cobrança para a mesma chave).',
            'SEARCHING' => 'O Meu Danfe ainda está consultando a Receita. Tente de novo em alguns instantes.',
        ];
        return ['status' => $status, 'mensagem' => $textos[$status] ?? ('Status do Meu Danfe: ' . $status), 'xml' => null];
    }

    // ---------------------------------------------------------------------
    // Modo gratuito: encontrar o XML baixado pelo navegador
    // ---------------------------------------------------------------------

    public static function pastaDownloads(?array $cfg = null): ?string
    {
        $cfg = $cfg ?? SefazDistribuicao::carregarConfig();
        $candidatas = [];
        if (!empty($cfg['pasta_downloads'])) {
            $candidatas[] = $cfg['pasta_downloads'];
        }
        foreach (['USERPROFILE', 'HOME'] as $var) {
            if (getenv($var)) {
                $candidatas[] = getenv($var) . DIRECTORY_SEPARATOR . 'Downloads';
            }
        }
        if (getenv('HOMEDRIVE') && getenv('HOMEPATH')) {
            $candidatas[] = getenv('HOMEDRIVE') . getenv('HOMEPATH') . DIRECTORY_SEPARATOR . 'Downloads';
        }
        foreach ($candidatas as $pasta) {
            if (is_dir($pasta)) {
                return rtrim($pasta, '\\/');
            }
        }
        return null;
    }

    /**
     * Procura na pasta Downloads um XML desta chave salvo depois de $desde (timestamp).
     * Confere o nome do arquivo e, se preciso, o conteúdo.
     */
    public static function procurarNoDownloads(string $chave, int $desde, ?string $pasta = null): ?string
    {
        $pasta = $pasta ?? self::pastaDownloads();
        if ($pasta === null) {
            return null;
        }
        $chave = ChaveAcesso::limpar($chave);
        $arquivos = glob($pasta . DIRECTORY_SEPARATOR . '*.{xml,XML}', GLOB_BRACE) ?: [];
        usort($arquivos, static fn($a, $b) => filemtime($b) <=> filemtime($a));

        foreach ($arquivos as $arq) {
            if (filemtime($arq) < $desde - 5) {
                break; // lista ordenada: daqui para trás são arquivos antigos
            }
            if (filesize($arq) > 5 * 1024 * 1024) {
                continue;
            }
            if (strpos(basename($arq), $chave) !== false) {
                return $arq;
            }
            $conteudo = (string) @file_get_contents($arq);
            if (strpos($conteudo, $chave) !== false) {
                return $arq;
            }
        }
        return null;
    }
}
