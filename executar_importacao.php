<?php
// executar_importacao.php
session_write_close(); // Libera a sessão para não travar o navegador
set_time_limit(0); // Remove limite de tempo de execução do PHP
ini_set('max_execution_time', 0);

header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('Connection: keep-alive'); // Avisa o navegador para não fechar a tela
header('X-Accel-Buffering: no'); // Evita que o Nginx/Apache segure o texto

// Desliga o buffer de saída do PHP para o flush chegar ao navegador na hora
@ini_set('zlib.output_compression', '0');
while (ob_get_level()) ob_end_clean();

// Importação por chave (tela Notas Fiscais): só dígitos e valores de lista fechada chegam ao comando.
$comando = "php importar.php";
$chave = preg_replace('/\D/', '', (string) ($_GET['chave'] ?? '')) ?? '';
if (strlen($chave) === 44) {
    $comando .= ' --chave=' . $chave;
}
$comprador = $_GET['comprador'] ?? '';
if (in_array($comprador, ['CPF', 'CNPJ', 'OUTRO'], true)) {
    $comando .= ' --comprador=' . $comprador;
}
$categoria = $_GET['categoria'] ?? '';
if (in_array($categoria, ['revenda', 'insumo', 'uso_consumo', 'pessoal', 'controle'], true)) {
    $comando .= ' --categoria=' . $categoria;
}
$comando .= ' 2>&1';
$proc = popen($comando, 'r');

if (!is_resource($proc)) {
    echo "data: 🔴 Falha ao iniciar o processo de importação.\n\n";
    echo "data: END\n\n";
    flush();
    exit;
}

while (!feof($proc)) {
    $linha = fgets($proc);
    if ($linha === false) {
        continue;
    }

    $texto = rtrim($linha, "\r\n");

    // O importar.php emite um "." a cada 2s enquanto espera a nota. Enviamos
    // isso como comentário SSE (": ping"), que é invisível no console mas
    // mantém a conexão viva durante a espera manual (captcha + digitação da
    // chave). Sem isso o servidor derruba o EventSource por inatividade.
    if ($texto === '.') {
        echo ": ping\n\n";
    } else {
        echo "data: " . $texto . "\n\n";
    }
    flush(); // Força o envio imediato para a tela
}
pclose($proc);
echo "data: END\n\n";
flush();
?>