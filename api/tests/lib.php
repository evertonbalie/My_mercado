<?php
// Utilitários dos testes: sobe um servidor PHP embutido sobre uma CÓPIA do banco,
// para nunca alterar o meus_precos.db real.

const RAIZ_PROJETO = __DIR__ . '/../..';

function copiarDiretorio(string $origem, string $destino): void
{
    @mkdir($destino, 0777, true);
    foreach (scandir($origem) as $item) {
        if ($item === '.' || $item === '..' || $item === 'logs') {
            continue;
        }
        $o = "$origem/$item";
        $d = "$destino/$item";
        is_dir($o) ? copiarDiretorio($o, $d) : copy($o, $d);
    }
}

function removerDiretorio(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        is_dir("$dir/$item") ? removerDiretorio("$dir/$item") : apagarArquivo("$dir/$item");
    }
    for ($i = 0; $i < 20 && is_dir($dir) && !@rmdir($dir); $i++) {
        usleep(100000);
    }
}

/** No Windows o servidor recém-encerrado pode segurar o arquivo por alguns instantes. */
function apagarArquivo(string $arquivo): void
{
    for ($i = 0; $i < 20 && is_file($arquivo) && !@unlink($arquivo); $i++) {
        usleep(100000);
    }
}

final class ServidorTeste
{
    public readonly string $url;
    private $processo;
    private string $prefixo = '';

    /**
     * @param string $docroot pasta servida
     * @param ?string $router script roteador (null = servir arquivos normalmente)
     * @param array $env variáveis de ambiente extras
     */
    public function __construct(string $docroot, ?string $router, array $env = [], string $prefixo = '')
    {
        $porta = $this->portaLivre();
        $this->url = "http://127.0.0.1:$porta";
        $this->prefixo = $prefixo;
        $cmd = escapeshellarg(PHP_BINARY) . " -S 127.0.0.1:$porta -t " . escapeshellarg($docroot)
            . ($router ? ' ' . escapeshellarg($router) : '');
        $nulo = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $this->processo = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $nulo, 'w'], 2 => ['file', $nulo, 'w']],
            $pipes, $docroot, $env + getenv(), ['bypass_shell' => true]);

        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', $porta, $errno, $errstr, 0.1)) {
                return;
            }
            usleep(100000);
        }
        throw new RuntimeException('Servidor de teste não subiu.');
    }

    private function portaLivre(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $porta = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        return $porta;
    }

    /** @return array{status: int, headers: array, corpo: string, json: mixed} */
    public function req(string $metodo, string $caminho, array $headers = [], mixed $corpo = null): array
    {
        $linhas = [];
        $conteudo = null;
        if (is_array($corpo) && ($headers['Content-Type'] ?? '') === 'form') {
            $conteudo = http_build_query($corpo);
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
        } elseif ($corpo !== null) {
            $conteudo = is_string($corpo) ? $corpo : json_encode($corpo);
            $headers['Content-Type'] ??= 'application/json';
        }
        foreach ($headers as $k => $v) {
            $linhas[] = "$k: $v";
        }
        $ctx = stream_context_create(['http' => [
            'method' => $metodo,
            'header' => implode("\r\n", $linhas),
            'content' => $conteudo ?? '',
            'ignore_errors' => true,
            'timeout' => 15,
        ]]);
        $resposta = file_get_contents($this->url . $this->prefixo . $caminho, false, $ctx);
        $hdrs = $http_response_header ?? [];
        preg_match('#HTTP/\S+ (\d+)#', $hdrs[0] ?? '', $m);
        $mapa = [];
        foreach (array_slice($hdrs, 1) as $h) {
            [$k, $v] = array_map('trim', explode(':', $h, 2) + [1 => '']);
            $mapa[strtolower($k)] = $v;
        }
        return ['status' => (int) ($m[1] ?? 0), 'headers' => $mapa, 'corpo' => (string) $resposta, 'json' => json_decode((string) $resposta, true)];
    }

    public function __destruct()
    {
        if (is_resource($this->processo)) {
            $status = proc_get_status($this->processo);
            if (PHP_OS_FAMILY === 'Windows') {
                exec('taskkill /F /T /PID ' . $status['pid'] . ' 2>NUL');
            } else {
                proc_terminate($this->processo);
            }
            proc_close($this->processo);
        }
    }
}
