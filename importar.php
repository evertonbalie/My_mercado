<?php
// importar.php
error_reporting(E_ALL & ~E_DEPRECATED);
require_once('vendor/autoload.php');
require_once('banco.php');
require_once __DIR__ . '/api/bootstrap.php';
require_once __DIR__ . '/nfe/NotasRepositorio.php';

// ---------------------------------------------------------
// Parâmetros vindos da tela "Notas Fiscais" (importação por chave):
//   php importar.php --chave=44digitos --comprador=CNPJ|CPF|OUTRO --categoria=revenda
// Sem parâmetros, funciona como antes (você digita a chave no site).
// ---------------------------------------------------------
$argsCli = getopt('', ['chave::', 'comprador::', 'categoria::']);
$chaveEsperada = isset($argsCli['chave']) ? (preg_replace('/\D/', '', (string) $argsCli['chave']) ?? '') : '';
if ($chaveEsperada !== '' && !ChaveAcesso::valida($chaveEsperada)) {
    echo "🔴 Chave de acesso inválida: $chaveEsperada\n";
    exit;
}
$compradorCli = in_array($argsCli['comprador'] ?? '', array_keys(NotasRepositorio::TIPOS_COMPRADOR), true) ? $argsCli['comprador'] : null;
$categoriaCli = isset(NotasRepositorio::CATEGORIAS[$argsCli['categoria'] ?? '']) ? $argsCli['categoria'] : null;

/** Copia a chave para a área de transferência do Windows (basta Ctrl+V no site da SEFA). */
function copiarParaAreaDeTransferencia(string $texto): bool
{
    if (stripos(PHP_OS, 'WIN') !== 0) {
        return false;
    }
    $proc = proc_open('clip', [0 => ['pipe', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pipes);
    if (!is_resource($proc)) {
        return false;
    }
    fwrite($pipes[0], $texto);
    fclose($pipes[0]);
    return proc_close($proc) === 0;
}

/** CPF/CNPJ do consumidor impresso na NFC-e ("CONSUMIDOR - CPF: 000.000.000-00"). */
function extrairConsumidorNfce(string $texto): string
{
    if (preg_match('/CONSUMIDOR.{0,80}?(?:CPF|CNPJ)\s*[:\-]?\s*([\d.\/\-]{11,18})/isu', $texto, $m)) {
        return preg_replace('/\D/', '', $m[1]) ?? '';
    }
    if (preg_match('/\bCPF\s*(?:do\s+consumidor)?\s*[:\-]?\s*(\d{3}\.?\d{3}\.?\d{3}-?\d{2})/iu', $texto, $m)) {
        return preg_replace('/\D/', '', $m[1]) ?? '';
    }
    return '';
}

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\WebDriverBy;

/**
 * Fila de chaves recebidas pelo app Android via API REST.
 * Se a API ainda não estiver configurada, o importador continua funcionando normalmente.
 */
function filaDeNotas(): ?Api\Services\NotaService
{
    try {
        return new Api\Services\NotaService(Api\Database::conexao());
    } catch (Throwable $e) {
        return null;
    }
}

// =========================================================
// POR QUE O CLOUDFLARE BLOQUEAVA (e como resolvemos)
// ---------------------------------------------------------
// O captcha da SEFA e o Cloudflare Turnstile, configurado com
// retry:'never' - se ele falhar uma vez, nao tenta de novo e a tela
// mostra "Falha na verificacao / Nao foi possivel carregar o captcha".
//
// Testando passo a passo, o gatilho e um so: enquanto o ChromeDriver
// esta conectado ao navegador (sessao CDP aberta), o Turnstile ignora
// o clique em "Confirme que e humano" e acaba expirando em erro.
// Sem o ChromeDriver conectado, o mesmo clique passa direto.
//
// Por isso o roteiro agora e:
//   1. Abrimos um Chrome comum, com perfil proprio e persistente,
//      ja na pagina da consulta. NENHUM ChromeDriver ligado.
//   2. Voce digita a chave, resolve o captcha e clica em CONSULTAR.
//      O script acompanha pela porta de depuracao usando so HTTP
//      (endpoint /json), que nao abre sessao CDP e nao e detectado.
//   3. Quando a nota aparece (a rota muda para #/resumo), ai sim
//      subimos o ChromeDriver e anexamos para ler os dados. Nesse
//      ponto o captcha ja foi resolvido e a deteccao nao importa.
//
// O perfil e persistente de proposito: o cookie do Cloudflare fica
// guardado e nas proximas importacoes o captcha costuma passar sozinho.
// =========================================================

$host = '127.0.0.1:4444';
$port = 4444;                 // porta do ChromeDriver
$portaDebug = 9222;           // porta de depuração do Chrome
$perfilChrome = __DIR__ . DIRECTORY_SEPARATOR . 'chrome_perfil';
$urlConsulta = 'https://app.sefa.pa.gov.br/consulta-nfce/#/consulta';

// Redireciona stdin/stdout/stderr para NUL no Windows (evita travar por buffer cheio)
$descriptorspec = [
    0 => ['file', 'NUL', 'r'],
    1 => ['file', 'NUL', 'w'],
    2 => ['file', 'NUL', 'w']
];

/**
 * Lê a lista de abas pela porta de depuração usando HTTP puro.
 * Não abre sessão CDP, então o Cloudflare não enxerga automação.
 */
function alvosDevTools($portaDebug)
{
    $ctx = stream_context_create(['http' => ['timeout' => 3]]);
    $json = @file_get_contents("http://127.0.0.1:$portaDebug/json", false, $ctx);
    if ($json === false) {
        return [];
    }
    $lista = json_decode($json, true);
    return is_array($lista) ? $lista : [];
}

/** Devolve a URL da aba da consulta NFC-e, ou null se ela não estiver aberta. */
function urlDaAbaNfce($portaDebug)
{
    foreach (alvosDevTools($portaDebug) as $alvo) {
        $tipo = isset($alvo['type']) ? $alvo['type'] : '';
        $url = isset($alvo['url']) ? $alvo['url'] : '';
        if ($tipo === 'page' && strpos($url, 'consulta-nfce') !== false) {
            return $url;
        }
    }
    return null;
}

function normalizarValorNfce($valor): float
{
    $valor = trim((string) $valor);
    $valor = preg_replace('/[^\d.,-]/', '', $valor) ?? '';

    if (strpos($valor, ',') !== false) {
        $valor = str_replace('.', '', $valor);
        $valor = str_replace(',', '.', $valor);
    } elseif (substr_count($valor, '.') !== 1 || strlen(substr($valor, strpos($valor, '.') + 1)) !== 2) {
        $valor = str_replace('.', '', $valor);
    }

    return (float) $valor;
}

function extrairCnpjNfce(string $texto, string $html): string
{
    foreach ([$texto, strip_tags($html)] as $fonte) {
        if (preg_match('/CNPJ\s*[:\-]?\s*(\d{2}\.\d{3}\.\d{3}\/\d{4}-\d{2})/iu', $fonte, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/CNPJ[^\d]{0,30}(\d{14})/iu', $fonte, $m) === 1) {
            return $m[1];
        }
    }
    return '';
}

function extrairTotalNfce(string $texto, string $html): float
{
    // 1. Elemento do rodapé da consulta SEFAZ (ex.: <span class="totalNumb txtMax">520,19</span>)
    if (preg_match('/class="[^"]*\btotalNumb\b[^"]*\btxtMax\b[^"]*"[^>]*>\s*([\d.,]+)\s*</iu', $html, $m) === 1) {
        $valor = normalizarValorNfce($m[1]);
        if ($valor > 0) {
            return $valor;
        }
    }

    // 2. Rótulos do total da nota. NÃO usar "Vl. Total": esse rótulo aparece em cada item
    //    e fazia a importação pegar o maior item (ex.: 71,60) no lugar do total (520,19).
    //    O separador aceita "R$:", "R$ ", ":" etc. entre o rótulo e o número.
    $fontes = [$texto, strip_tags($html)];
    $padroes = [
        '/Valor\s+a\s+pagar\s*(?:R\$)?[\s:]*([\d.,]+)/iu',
        '/(?:Valor\s+total|Total\s+da\s+nota)\s*(?:R\$)?[\s:]*([\d.,]+)/iu',
    ];

    foreach ($padroes as $padrao) {
        foreach ($fontes as $fonte) {
            if (preg_match_all($padrao, $fonte, $matches) > 0) {
                // O total da nota vem depois dos itens: usa a última ocorrência válida.
                foreach (array_reverse($matches[1]) as $valor) {
                    $numero = normalizarValorNfce($valor);
                    if ($numero > 0) {
                        return $numero;
                    }
                }
            }
        }
    }
    return 0.0;
}

function gerarXhtmlNfce(array $nota, array $itens): string
{
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->formatOutput = true;
    $dom->preserveWhiteSpace = false;

    $criar = static function (string $tag, string $texto = '', array $atributos = []) use ($dom): DOMElement {
        $elemento = $dom->createElement($tag);
        if ($texto !== '') {
            $elemento->appendChild($dom->createTextNode($texto));
        }
        foreach ($atributos as $nome => $valor) {
            $elemento->setAttribute($nome, (string) $valor);
        }
        return $elemento;
    };

    $html = $criar('html', '', [
        'xmlns' => 'http://www.w3.org/1999/xhtml',
        'xml:lang' => 'pt-BR',
        'lang' => 'pt-BR',
    ]);

    $head = $criar('head');
    $head->appendChild($criar('meta', '', ['http-equiv' => 'Content-Type', 'content' => 'text/html; charset=utf-8']));
    $head->appendChild($criar('title', 'NFC-e ' . (string) ($nota['numero'] ?? '')));
    $estilo = $dom->createElement('style', 'body{font-family:Arial,sans-serif;margin:24px;color:#222}table{border-collapse:collapse;width:100%;margin-bottom:20px}th,td{border:1px solid #ccc;padding:6px 8px;text-align:left}th{background:#f2f2f2}.cabecalho td:first-child{width:180px;font-weight:bold}.num{text-align:right}h1{font-size:20px}');
    $estilo->setAttribute('type', 'text/css');
    $head->appendChild($estilo);
    $html->appendChild($head);

    $body = $criar('body');
    $bloco = $criar('div', '', [
        'id' => 'nfce',
        'data-chave' => (string) ($nota['chave'] ?? ''),
        'data-numero' => (string) ($nota['numero'] ?? ''),
        'data-cnpj' => (string) ($nota['cnpj'] ?? ''),
        'data-emissao' => (string) ($nota['emissao'] ?? ''),
        'data-total' => number_format((float) ($nota['total'] ?? 0), 2, '.', ''),
    ]);

    $emissao = (string) ($nota['emissao'] ?? '');
    if ($emissao !== '') {
        $dataEmissao = DateTime::createFromFormat('Y-m-d H:i:s', $emissao);
        if ($dataEmissao instanceof DateTime) {
            $emissao = $dataEmissao->format('d/m/Y H:i:s');
        }
    }

    $bloco->appendChild($criar('h1', 'NFC-e nº ' . (string) ($nota['numero'] ?? '')));

    $cabecalho = $criar('table', '', ['class' => 'cabecalho']);
    $corpoCabecalho = $criar('tbody');
    $linhas = [
        'Estabelecimento' => (string) ($nota['emitente'] ?? ''),
        'CNPJ' => (string) ($nota['cnpj'] ?? ''),
        'Chave de acesso' => (string) ($nota['chave'] ?? ''),
        'Número' => (string) ($nota['numero'] ?? ''),
        'Emissão' => $emissao,
        'Valor total' => 'R$ ' . number_format((float) ($nota['total'] ?? 0), 2, ',', '.'),
    ];
    foreach ($linhas as $rotulo => $valor) {
        $linha = $criar('tr');
        $linha->appendChild($criar('td', (string) $rotulo));
        $linha->appendChild($criar('td', $valor));
        $corpoCabecalho->appendChild($linha);
    }
    $cabecalho->appendChild($corpoCabecalho);
    $bloco->appendChild($cabecalho);

    $bloco->appendChild($criar('h2', 'Itens'));

    $tabelaItens = $criar('table', '', ['class' => 'itens']);
    $cabecaItens = $criar('thead');
    $linhaCabeca = $criar('tr');
    foreach (['#', 'Produto', 'Qtd.', 'Un.', 'Valor unitário', 'Valor total'] as $coluna) {
        $linhaCabeca->appendChild($criar('th', $coluna));
    }
    $cabecaItens->appendChild($linhaCabeca);
    $tabelaItens->appendChild($cabecaItens);

    $corpoItens = $criar('tbody');
    $totalCalculado = 0.0;
    foreach ($itens as $indice => $item) {
        $quantidade = (float) ($item['quantidade'] ?? 0);
        $preco = (float) ($item['preco'] ?? 0);
        $subtotal = $quantidade * $preco;
        $totalCalculado += $subtotal;

        $linha = $criar('tr', '', [
            'data-quantidade' => number_format($quantidade, 4, '.', ''),
            'data-valor-unitario' => number_format($preco, 4, '.', ''),
            'data-valor-total' => number_format($subtotal, 4, '.', ''),
        ]);
        $linha->appendChild($criar('td', (string) ($indice + 1), ['class' => 'num']));
        $linha->appendChild($criar('td', (string) ($item['nome'] ?? '')));
        $linha->appendChild($criar('td', number_format($quantidade, 3, ',', '.'), ['class' => 'num']));
        $linha->appendChild($criar('td', (string) ($item['unidade'] ?? '')));
        $linha->appendChild($criar('td', 'R$ ' . number_format($preco, 2, ',', '.'), ['class' => 'num']));
        $linha->appendChild($criar('td', 'R$ ' . number_format($subtotal, 2, ',', '.'), ['class' => 'num']));
        $corpoItens->appendChild($linha);
    }
    $tabelaItens->appendChild($corpoItens);
    $bloco->appendChild($tabelaItens);

    $totais = $criar('p', 'Total calculado dos itens: R$ ' . number_format($totalCalculado, 2, ',', '.'));
    $bloco->appendChild($totais);
    $body->appendChild($bloco);
    $html->appendChild($body);
    $dom->appendChild($html);

    $xml = $dom->saveXML();
    $doctype = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-strict.dtd">';
    $pos = strpos($xml, '?>');
    if ($pos === false) {
        return $xml;
    }
    return substr($xml, 0, $pos + 2) . "\n" . $doctype . "\n" . ltrim(substr($xml, $pos + 2));
}

function exportarXhtmlNfce(array $nota, array $itens, string $diretorio): ?string
{
    if (!is_dir($diretorio) && !mkdir($diretorio, 0775, true) && !is_dir($diretorio)) {
        return null;
    }

    $chave = preg_replace('/\D/', '', (string) ($nota['chave'] ?? '')) ?? '';
    if (strlen($chave) !== 44) {
        $numero = preg_replace('/\D/', '', (string) ($nota['numero'] ?? '')) ?: 'sem-numero';
        $chave = 'nfce-' . $numero . '-' . date('YmdHis');
    }

    $caminho = rtrim($diretorio, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $chave . '.xhtml';
    $xml = gerarXhtmlNfce($nota, $itens);

    if ($xml === '' || file_put_contents($caminho, $xml, LOCK_EX) === false) {
        return null;
    }
    return $caminho;
}

// ---------------------------------------------------------
// 1. Abre o Chrome limpo (sem nenhuma flag de automação)
// ---------------------------------------------------------
$conexaoDebug = @fsockopen('127.0.0.1', $portaDebug, $errno, $errstr, 1);
if (is_resource($conexaoDebug)) {
    fclose($conexaoDebug);
    echo "🟢 Chrome já aberto na porta $portaDebug. Reaproveitando (cookies do Cloudflare preservados).\n";
} else {
    $caminhosChrome = [
        getenv('PROGRAMFILES') . '\\Google\\Chrome\\Application\\chrome.exe',
        getenv('PROGRAMFILES(X86)') . '\\Google\\Chrome\\Application\\chrome.exe',
        getenv('LOCALAPPDATA') . '\\Google\\Chrome\\Application\\chrome.exe',
    ];

    $chromePath = null;
    foreach ($caminhosChrome as $caminho) {
        if ($caminho && file_exists($caminho)) {
            $chromePath = $caminho;
            break;
        }
    }

    if ($chromePath === null) {
        echo "🔴 chrome.exe não encontrado. Instale o Google Chrome ou ajuste o caminho em importar.php.\n";
        exit;
    }

    // Perfil dedicado: do Chrome 136 em diante a porta de depuração é
    // recusada quando se tenta usar o perfil padrão do usuário.
    if (!is_dir($perfilChrome)) {
        mkdir($perfilChrome, 0777, true);
    }

    echo "🔵 Abrindo o Chrome...\n";

    // Sem --enable-automation, sem --no-sandbox, sem --disable-gpu:
    // todos são sinais que o Cloudflare usa para marcar o navegador.
    $cmdChrome = '"' . $chromePath . '"'
        . ' --remote-debugging-port=' . $portaDebug
        . ' --user-data-dir="' . $perfilChrome . '"'
        . ' --start-maximized'
        . ' --no-first-run'
        . ' --no-default-browser-check'
        . ' --disable-blink-features=AutomationControlled'
        . ' "' . $urlConsulta . '"';

    $chromeProcess = proc_open($cmdChrome, $descriptorspec, $pipesChrome, null, null, ['bypass_shell' => true]);

    if (!is_resource($chromeProcess)) {
        echo "🔴 Falha ao abrir o Chrome.\n";
        exit;
    }

    $pronto = false;
    for ($i = 0; $i < 40; $i++) {
        usleep(500000);
        $teste = @fsockopen('127.0.0.1', $portaDebug, $errno, $errstr, 1);
        if (is_resource($teste)) {
            fclose($teste);
            $pronto = true;
            break;
        }
        if ($i > 0 && $i % 10 === 0) {
            echo ".\n"; // heartbeat SSE enquanto o Chrome inicia
            flush();
        }
    }

    if (!$pronto) {
        echo "🔴 O Chrome não respondeu na porta de depuração $portaDebug.\n";
        exit;
    }
}

// ---------------------------------------------------------
// 2. Espera você resolver o captcha e consultar a nota
//    (acompanhando só pela URL da aba, sem conectar no navegador)
// ---------------------------------------------------------
$filaNotas = filaDeNotas();
$chavesPendentes = [];
if ($filaNotas) {
    try {
        [$chavesPendentes] = $filaNotas->listar('pendente', null, 20, 0);
    } catch (Throwable $e) {
        $chavesPendentes = [];
    }
}
if ($chavesPendentes) {
    echo "\n📱 Chaves recebidas pelo app (aguardando importação):\n";
    foreach ($chavesPendentes as $pendente) {
        $recebida = Api\Format::dataHoraUtc($pendente['recebida_em'] ?? null) ?? $pendente['recebida_em'];
        echo "   - {$pendente['chave']} ({$pendente['tipo']}, recebida em {$recebida})\n";
    }
    echo "   Digite uma delas na consulta da SEFA. No final, ela sai da fila automaticamente.\n";
}

echo "\n👉 AÇÃO NECESSÁRIA NO NAVEGADOR QUE ABRIU:\n";
echo "   1. Marque \"Confirme que é humano\" (se aparecer).\n";
if ($chaveEsperada !== '') {
    $copiou = copiarParaAreaDeTransferencia($chaveEsperada);
    echo "   2. Cole a chave (Ctrl+V) e clique em CONSULTAR." . ($copiou ? " A chave já está copiada:" : " Chave:") . "\n";
    echo "      $chaveEsperada\n";
} else {
    echo "   2. Digite a Chave de Acesso e clique em CONSULTAR.\n";
}
echo "   3. Espere a nota aparecer. O resto é automático.\n\n";
echo "⏳ Aguardando a nota...\n";
flush();

$notaNaTela = false;
$limiteEspera = 150; // 150 x 2s = 5 minutos

for ($i = 0; $i < $limiteEspera; $i++) {
    $urlAtual = urlDaAbaNfce($portaDebug);

    if ($urlAtual === null) {
        echo "\n🔴 A aba da consulta NFC-e foi fechada.\n";
        exit;
    }

    // A rota #/resumo é a tela da nota (ver config/routes.js do site)
    if (stripos($urlAtual, '#/resumo') !== false) {
        $notaNaTela = true;
        break;
    }

    echo ".\n"; // heartbeat: mantém o EventSource vivo durante a espera manual
    flush();
    sleep(2);
}

if (!$notaNaTela) {
    echo "\n🔴 Tempo limite esgotado. A nota não foi aberta.\n";
    echo "   Se o captcha mostrou \"Falha na verificação\", recarregue a página (F5) e tente de novo.\n";
    exit;
}

echo "\n✅ Nota aberta na tela! Conectando para ler os dados...\n";
// Dá um tempo para a nota terminar de renderizar dentro do iframe
sleep(3);

// ---------------------------------------------------------
// 3. Agora sim: sobe o ChromeDriver e anexa ao Chrome
//    (o captcha já foi resolvido, detecção não é mais problema)
// ---------------------------------------------------------
$chromeDriverProcess = null;
$connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 1);
if (!is_resource($connection)) {
    $chromedriverPath = __DIR__ . DIRECTORY_SEPARATOR . 'chromedriver.exe';

    if (!file_exists($chromedriverPath)) {
        echo "🔴 chromedriver.exe não encontrado em: $chromedriverPath\n";
        exit;
    }

    $cmd = '"' . $chromedriverPath . '" --port=' . $port . ' --allowed-ips=';
    $chromeDriverProcess = proc_open($cmd, $descriptorspec, $pipes, null, null, ['bypass_shell' => true]);

    if (!is_resource($chromeDriverProcess)) {
        echo "🔴 Falha ao iniciar o ChromeDriver.\n";
        exit;
    }

    usleep(1500000);

    // Encerra só o ChromeDriver no fim. O Chrome fica aberto de propósito,
    // para reaproveitar o captcha já resolvido na próxima importação.
    register_shutdown_function(function() use ($chromeDriverProcess) {
        if (is_resource($chromeDriverProcess)) {
            proc_terminate($chromeDriverProcess);
            proc_close($chromeDriverProcess);
        }
    });
} else {
    fclose($connection);
}

$options = new ChromeOptions();
$options->setExperimentalOption('debuggerAddress', '127.0.0.1:' . $portaDebug);
$capabilities = DesiredCapabilities::chrome();
$capabilities->setCapability(ChromeOptions::CAPABILITY, $options);

try {
    $driver = RemoteWebDriver::create($host, $capabilities, 60000, 60000);

    // ---------------------------------------------------------
    // 4. Localiza o iFrame onde a nota está renderizada
    // ---------------------------------------------------------
    $notaCarregou = false;
    $tentativas = 0;
    $limiteTentativas = 15; // a nota já está na tela, isso é só para achar o iframe

    while (!$notaCarregou && $tentativas < $limiteTentativas) {
        try {
            $driver->switchTo()->defaultContent();
            $iframes = $driver->findElements(WebDriverBy::tagName('iframe'));

            foreach ($iframes as $iframe) {
                $driver->switchTo()->frame($iframe);
                $textoIframe = $driver->findElement(WebDriverBy::tagName('body'))->getText();

                if (stripos($textoIframe, 'CNPJ') !== false && stripos($textoIframe, 'Total') !== false) {
                    $notaCarregou = true;
                    echo "✅ Nota detectada! Iniciando leitura...\n";
                    break; // mantém o foco neste iFrame
                }

                $driver->switchTo()->defaultContent();
            }

            // A nota também pode estar direto na página, sem iframe
            if (!$notaCarregou && count($iframes) === 0) {
                $textoPrincipal = $driver->findElement(WebDriverBy::tagName('body'))->getText();
                if (stripos($textoPrincipal, 'CNPJ') !== false && stripos($textoPrincipal, 'Total') !== false) {
                    $notaCarregou = true;
                    echo "✅ Nota detectada na própria página! Iniciando leitura...\n";
                }
            }
        } catch (Exception $e) {
            $driver->switchTo()->defaultContent();
        }

        if (!$notaCarregou) {
            echo ".\n"; // heartbeat durante a busca do iframe da nota
            flush();
            sleep(2);
            $tentativas++;
        }
    }

    if (!$notaCarregou) {
        echo "\n🔴 A nota está na tela mas não consegui ler o conteúdo dela.\n";
        exit;
    }

    echo "⏳ Analisando a estrutura da página...
";

    // O loop acima já deixou o driver dentro do contexto correto da nota.
    $textoPagina = $driver->findElement(WebDriverBy::tagName('body'))->getText();
    // Pega o HTML oculto caso o texto visível falhe
    $htmlPagina = $driver->getPageSource();

    // --- Extração dos Dados Gerais (Cabeçalho) ---
    $nomeLocal = "Estabelecimento Desconhecido";
    $chaveAcesso = "";
    $numeroNota = "000";

    // A. NOME DO LOCAL (Nova Lógica Baseada na sua Descoberta)
    $achouNome = false;

    // TENTATIVA 1: Busca direta pelo ID 'u20' (Onde está o Freitas Gomes)
    if (!$achouNome) {
        try {
            $elementoNome = $driver->findElement(WebDriverBy::id('u20'));
            $nomeLocal = trim($elementoNome->getText());
            $achouNome = true;
        } catch (Exception $e) { /* Não achou ID u20, tenta o próximo */ }
    }

    // TENTATIVA 2: Busca pela classe 'txtTopo' (Comum na SEFA)
    if (!$achouNome) {
        try {
            $elementoNome = $driver->findElement(WebDriverBy::className('txtTopo'));
            $nomeLocal = trim($elementoNome->getText());
            $achouNome = true;
        } catch (Exception $e) { /* Não achou classe txtTopo */ }
    }

    // TENTATIVA 3: Busca por texto perto do CNPJ (Fallback antigo)
    if (!$achouNome) {
        $linhasTexto = explode("\n", $textoPagina);
        for ($i = 0; $i < count($linhasTexto); $i++) {
            if (stripos($linhasTexto[$i], 'CNPJ') !== false) {
                // Pega linha anterior
                if (isset($linhasTexto[$i - 1])) {
                    $candidato = trim($linhasTexto[$i - 1]);
                    if (strlen($candidato) > 2 && stripos($candidato, 'DOCUMENTO') === false) {
                        $nomeLocal = $candidato;
                        $achouNome = true;
                    }
                }
                break;
            }
        }
    }

    // B. Busca Chave de Acesso (44 dígitos numéricos)
    // Removemos espaços para a regex funcionar (ex: "1234 5678" vira "12345678")
    $textoSemEspaco = str_replace([' ', '.', '-'], '', $textoPagina);
    
    if (preg_match('/[0-9]{44}/', $textoSemEspaco, $matches)) {
        $chaveAcesso = $matches[0];
    } elseif (preg_match('/[0-9]{44}/', $htmlPagina, $matches)) {
        // Tenta buscar no HTML se não achou no texto
        $chaveAcesso = $matches[0];
    }

    // C. Busca Número da Nota
    // Procura por "Número: 123" ou "Nº 123"
    if (preg_match('/(?:N[úu]mero|Nº)[:\s]*([0-9]+)/iu', $textoPagina, $matchesNum)) {
        $numeroNota = $matchesNum[1];
    }

    // D. Busca Data de Emissão
    $dataEmissaoDB = null; // Fica nulo se não achar
    // Procura o padrão comum de emissão: "Emissão: 01/05/2026 14:30:00"
    if (preg_match('/(?:Emissão|Data de Emissão)[:\s]*(\d{2}\/\d{2}\/\d{4}\s+\d{2}:\d{2}:\d{2})/iu', $textoPagina, $matchesData)) {
        $dataExtraida = $matchesData[1];
        // Converte do padrão Brasileiro (d/m/Y H:i:s) para o padrão de Banco de Dados (Y-m-d H:i:s)
        $dataEmissaoDB = date('Y-m-d H:i:s', strtotime(str_replace('/', '-', $dataExtraida)));
        
    }

    $cnpjEmitente = extrairCnpjNfce($textoPagina, $htmlPagina);
    $totalNota = extrairTotalNfce($textoPagina, $htmlPagina);

    echo "\n📊 DADOS EXTRAÍDOS DO CABEÇALHO:\n";
    echo "🏢 Local: $nomeLocal\n";
    echo "🏢 CNPJ: " . ($cnpjEmitente !== '' ? $cnpjEmitente : 'Não encontrado') . "\n";
    echo "🔑 Chave: $chaveAcesso\n";
    echo "📄 Nota:  $numeroNota\n";
    echo "📅 Emissão: " . ($dataEmissaoDB ?? 'Não encontrada') . "\n";
    echo "💰 Total: R$ " . number_format($totalNota, 2, ',', '.') . "\n";
    echo "---------------------------------\n";

    // ---------------------------------------------------------
    // 2. EXTRAÇÃO DOS PRODUTOS
    // ---------------------------------------------------------
    
    // Procura as linhas da tabela (tr)
    $linhas = $driver->findElements(WebDriverBy::cssSelector("tr[id^='Item']"));
    
    // Fallback: se não achar pelo ID, pega todas as linhas de tabela
    if(count($linhas) == 0) {
        $linhas = $driver->findElements(WebDriverBy::cssSelector("table tbody tr"));
    }

    $banco = new Banco();
    $contador = 0;
    $itensXhtml = [];
    $itensNota = [];

    foreach ($linhas as $linha) {
        try {
            $textoCompleto = $linha->getText(); 

            // Nome do Produto
            try {
                $nome = $linha->findElement(WebDriverBy::className('txtTit'))->getText();
            } catch(Exception $ex) {
                // Se não tiver classe específica, pega a primeira linha
                $partes = explode("\n", $textoCompleto);
                $nome = $partes[0];
            }

            // Preço Unitário
            $preco = 0;
            // Tenta achar "Vl. Unit." via Regex
            if (preg_match('/Vl\.?\s*Unit\.?[:\s]*R?\$?\s*([\d.,]+)/i', $textoCompleto, $matches)) {
                $valorTexto = $matches[1];
            } else {
                try {
                    // Tenta pela classe CSS comum
                    $valorTexto = $linha->findElement(WebDriverBy::className('RvlUnit'))->getText();
                } catch (Exception $e) {
                    // Tenta pegar qualquer valor monetário na linha
                    if (preg_match('/(\d+,\d{2})/', $textoCompleto, $matches)) {
                         $valorTexto = $matches[1];
                    } else {
                        continue; // Se não achou preço, pula
                    }
                }
            }

            // Limpeza do valor (Ex: "3,50" -> 3.50)
            $precoLimpo = str_replace(['R$', ' ', '.'], '', $valorTexto); 
            $precoLimpo = str_replace(',', '.', $precoLimpo);
            $preco = floatval($precoLimpo);

            // Unidade (UN, KG, CX)
            $unidade = "UN";
            if (preg_match('/(?:UN|Unidade)[:\s]*([A-Z]+)/i', $textoCompleto, $matchesUnid)) {
                $unidade = $matchesUnid[1];
            }
            // O texto da linha emenda "UN: UND" com "Vl. Unit." -> "UNDVl"
            $unidade = strtoupper(preg_replace('/Vl$/i', '', $unidade) ?: 'UN');

            // --- CAPTURA DA QUANTIDADE (ESTRITA) ---
            $quantidade = null; // Começa nulo. Se não achar, vai barrar a inserção.
            
            if (preg_match('/(?:Qtde?|Quantidade|Qtd)\.?[:\s]*([\d.,]+)/iu', $textoCompleto, $matchesQtd)) {
                $qtdTexto = $matchesQtd[1]; 
                $qtdTexto = str_replace('.', '', $qtdTexto); // Remove ponto de milhar
                $qtdTexto = str_replace(',', '.', $qtdTexto); // Troca vírgula por ponto
                $quantidade = floatval($qtdTexto);
            }

            // --- VALIDAÇÃO E SALVAMENTO ---
            // 1. Verifica se achou Nome e Preço
            if (empty($nome) || $preco <= 0) {
                continue; // Pula linhas vazias ou sem preço
            }

            // 2. A TRAVA DE ESTOQUE QUE VOCÊ PEDIU
            if ($quantidade === null || $quantidade <= 0) {
                echo "🛑 DIVERGÊNCIA: Quantidade não encontrada para o produto '$nome'. Item ignorado!\n";
                continue; // Interrompe este item e vai para o próximo da lista
            }

            $itensXhtml[] = [
                'nome' => $nome,
                'quantidade' => $quantidade,
                'unidade' => $unidade,
                'preco' => $preco,
            ];

            // Código do produto e EAN: a SEFA mostra "(Código: 123)" e muitos nomes terminam com o EAN
            $codigoProduto = '';
            if (preg_match('/C[óo]digo[:\s]*([0-9A-Za-z]+)/iu', $textoCompleto, $mCod)) {
                $codigoProduto = $mCod[1];
            }
            $eanProduto = '';
            if (preg_match('/\b(\d{8}|\d{12,14})\s*$/', trim($nome), $mEan)) {
                $eanProduto = $mEan[1];
            } elseif (preg_match('/^(\d{8}|\d{12,14})$/', $codigoProduto)) {
                $eanProduto = $codigoProduto;
            }
            $itensNota[] = [
                'codigo' => $codigoProduto,
                'ean' => $eanProduto,
                'descricao' => $nome,
                'unidade' => $unidade,
                'quantidade' => $quantidade,
                'valor_unitario' => $preco,
                'valor_total' => round($quantidade * $preco, 2),
            ];

            // 3. Se passou por todas as travas, insere no banco
            $inseriu = $banco->inserir($nome, $preco, $unidade, $chaveAcesso, $numeroNota, $nomeLocal,$quantidade, $dataEmissaoDB);
            
            if ($inseriu) {
                $infoProduto = $banco->ultimoProduto['novo'] ? ' 🆕 produto cadastrado no estoque'
                    : ($banco->ultimoProduto['nome'] !== $nome ? " (já cadastrado como \"{$banco->ultimoProduto['nome']}\")" : '');
                echo "✅ $nome | Qtd: $quantidade | R$ $preco$infoProduto\n";
                $contador++;
            } else {
                echo "⚠️ $nome (Duplicado - Chave e Qtd já existem)\n";
            }
        } catch (Exception $e) {
            // Erro em uma linha específica não para o script
            echo "Erro ao ler linha: " . $e->getMessage() . "\n";
        }
    }

    echo "\n🎉 Processo finalizado! $contador itens salvos.\n";

    $caminhoXhtml = exportarXhtmlNfce(
        [
            'chave' => $chaveAcesso,
            'numero' => $numeroNota,
            'emitente' => $nomeLocal,
            'cnpj' => $cnpjEmitente,
            'emissao' => $dataEmissaoDB,
            'total' => $totalNota,
        ],
        $itensXhtml,
        __DIR__ . DIRECTORY_SEPARATOR . 'nfce'
    );

    if ($caminhoXhtml !== null) {
        echo "📄 XHTML gerado: $caminhoXhtml\n";
    } else {
        echo "⚠️ Não foi possível gerar o XHTML da nota.\n";
    }

    // ---------------------------------------------------------
    // Controle de notas fiscais + XML no leiaute NF-e 4.00
    // ---------------------------------------------------------
    if ($chaveEsperada !== '' && $chaveAcesso !== $chaveEsperada) {
        echo "⚠️ Atenção: a nota lida ($chaveAcesso) não é a chave pedida ($chaveEsperada). Salvando a que está na tela.\n";
    }
    if ($itensNota) {
        try {
            $infoChave = ChaveAcesso::valida($chaveAcesso) ? ChaveAcesso::decompor($chaveAcesso) : [];
            $consumidor = extrairConsumidorNfce($textoPagina);
            $repoNotas = new NotasRepositorio();
            $resultadoNota = $repoNotas->salvar([
                'chave' => $chaveAcesso,
                'modelo' => $infoChave['modelo'] ?? '65',
                'serie' => $infoChave['serie'] ?? '',
                'numero' => $numeroNota,
                'data_emissao' => $dataEmissaoDB,
                'natureza' => 'VENDA',
                'emitente' => [
                    'cnpj' => $cnpjEmitente ?: ($infoChave['emitente_doc'] ?? ''),
                    'nome' => $nomeLocal,
                    'uf' => $infoChave['uf'] ?? 'PA',
                ],
                'destinatario' => ['doc' => $consumidor],
                'itens' => $itensNota,
                'valor_total' => $totalNota > 0 ? $totalNota : null,
                'situacao' => 'completa',
            ], 'sefa_consulta', $compradorCli, $categoriaCli, null, false); // itens já foram para "compras" acima

            $notaSalva = $repoNotas->porId($resultadoNota['id']);
            echo "🧾 Controle de notas: {$resultadoNota['mensagem']} (comprador: {$notaSalva['comprador_tipo']}"
                . ($consumidor !== '' ? ', documento na nota: ' . Documento::formatar($consumidor) : '') . ")\n";
            if (!empty($notaSalva['xml_arquivo'])) {
                echo "📄 XML (leiaute NF-e 4.00) gerado: {$notaSalva['xml_arquivo']}\n";
            }
        } catch (Throwable $e) {
            echo "⚠️ Não foi possível registrar a nota no controle de despesas: {$e->getMessage()}\n";
        }
    }

    if ($chaveAcesso !== '' && $filaNotas) {
        try {
            if ($filaNotas->porChave($chaveAcesso)) {
                $filaNotas->marcarImportada($chaveAcesso);
                echo "📱 Chave {$chaveAcesso} marcada como importada na fila do app.\n";
            }
        } catch (Throwable $e) {
            echo "⚠️ Não foi possível atualizar a fila do app: {$e->getMessage()}\n";
        }
    }

} catch (Exception $e) {
    echo "🔴 ERRO GERAL: " . $e->getMessage() . "\n";
}
?>