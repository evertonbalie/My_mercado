<?php
/**
 * Regera docs/API.md com respostas REAIS da API.
 *
 *   cd laravel-api
 *   php docs/gerador/gerar.php
 *
 * Passos:
 *   1. Sobe a API num servidor PHP embutido sobre uma CÓPIA do meus_precos.db
 *      (o banco real nunca é alterado) e chama cada endpoint, inclusive os de escrita.
 *   2. Troca cada marcador <<<id>>> do modelo.md pela requisição, pelo curl e pela resposta capturada.
 *   3. Confere se todo teste citado no documento existe em api/tests/api_test.php
 *      e se todos os testes da suíte estão ligados a algum endpoint.
 *
 * Para mudar o texto, edite docs/gerador/modelo.md (nunca o API.md direto, que é sobrescrito).
 * Para incluir um exemplo novo, acrescente uma chamada em capturarRespostas() e o marcador no modelo.
 */

$laravel = dirname(__DIR__, 2);
$raiz = dirname($laravel);
require $raiz . '/api/tests/lib.php';

echo "==> Capturando respostas reais (cópia do banco)\n";
$capturas = capturarRespostas($raiz, $laravel);
echo '    ' . count($capturas) . " chamadas\n";

echo "==> Gerando docs/API.md\n";
[$doc, $naoUsadas] = gerarDocumento($capturas, file_get_contents(__DIR__ . '/modelo.md'));
file_put_contents($laravel . '/docs/API.md', $doc);
echo '    ' . substr_count($doc, "\n") . " linhas\n";

echo "==> Conferindo os testes citados\n";
$problemas = conferirTestes($doc, file_get_contents($raiz . '/api/tests/api_test.php'));
if ($naoUsadas) {
    $problemas[] = 'Capturas sem marcador no modelo: ' . implode(', ', $naoUsadas);
}
if ($problemas) {
    fwrite(STDERR, "\nProblemas encontrados:\n - " . implode("\n - ", $problemas) . "\n");
    exit(1);
}
echo "    ok: todos os testes da suíte estão documentados\n\nPronto: docs/API.md atualizado.\n";

// ---------------------------------------------------------------------------

/** @return array<string, array{metodo: string, caminho: string, corpo: ?array, status: int, resposta: mixed}> */
function capturarRespostas(string $raiz, string $laravel): array
{
    // Chave estática aleatória, válida só neste servidor temporário
    $chave = bin2hex(random_bytes(24));
    $auth = ['X-API-Key' => $chave];

    $banco = sys_get_temp_dir() . '/mercado_doc_' . getmypid() . '.db';
    $bancoApp = sys_get_temp_dir() . '/mercado_doc_app_' . getmypid() . '.db';
    copy($raiz . '/meus_precos.db', $banco);
    copy($laravel . '/database/database.sqlite', $bancoApp);

    // Token só de leitura, para o exemplo de 403 (inserido na cópia do banco do Laravel)
    $app = new PDO("sqlite:$bancoApp");
    $segredo = 'mmk_' . bin2hex(random_bytes(20));
    $app->prepare("INSERT INTO personal_access_tokens (tokenable_type, tokenable_id, name, token, abilities, created_at, updated_at)
        VALUES ('App\\Models\\User', 0, 'documentacao', ?, '[\"leitura\"]', datetime('now'), datetime('now'))")
        ->execute([hash('sha256', $segredo)]);
    $tokenLeitura = $app->lastInsertId() . '|' . $segredo;
    $app = null;

    $pub = realpath($laravel . '/public');
    $srv = new ServidorTeste($pub, $pub . '/index.php', [
        'MERCADO_DB_PATH' => $banco,
        'DB_DATABASE' => $bancoApp,
        'API_KEYS' => $chave,
        'API_RATE_LIMIT' => '100000',
        'CACHE_STORE' => 'array',
    ], '/api');
    $db = new PDO("sqlite:$banco");
    $out = [];

    $cap = function (string $id, string $metodo, string $caminho, ?array $corpo = null, ?array $headers = null) use ($srv, $auth, &$out): array {
        $r = $srv->req($metodo, $caminho, $headers ?? $auth, $corpo);
        $out[$id] = [
            'metodo' => $metodo,
            'caminho' => $caminho,
            'corpo' => $corpo,
            'status' => $r['status'],
            'resposta' => $r['json'] === null ? null : cortarListas($r['json']),
        ];
        return $r;
    };

    try {
        $compra = $db->query("SELECT id, chave FROM compras WHERE length(chave) = 44 ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $ean = $db->query("SELECT codigo_barras FROM estoque_produtos WHERE length(codigo_barras) BETWEEN 8 AND 14 ORDER BY id LIMIT 1")->fetchColumn();

        $cap('health', 'GET', '/v1/health', null, []);
        $cap('produtos_lista', 'GET', '/v1/produtos?busca=arroz&com_estoque=1&per_page=2');
        $cap('produto_detalhe', 'GET', '/v1/produtos/4');
        $cap('produto_codigo', 'GET', '/v1/produtos/codigo/' . $ean);
        $cap('produto_patch', 'PATCH', '/v1/produtos/4', ['preco_venda' => 3.49]);
        $cap('mov_entrada', 'POST', '/v1/produtos/4/movimentacoes', ['operacao' => 'entrada', 'quantidade' => 12, 'validade' => '2027-03-31']);
        $cap('mov_saida', 'POST', '/v1/produtos/4/movimentacoes', ['operacao' => 'saida', 'quantidade' => 2]);
        $cap('produto_lotes', 'GET', '/v1/produtos/4/lotes?todos=1');
        $cap('vencendo', 'GET', '/v1/estoque/vencendo?dias=30');
        $cap('compras_lista', 'GET', '/v1/compras?produto=arroz&order_by=preco&order_dir=asc&per_page=2');
        $cap('compra_detalhe', 'GET', '/v1/compras/' . $compra['id']);
        $cap('nota', 'GET', '/v1/notas/' . $compra['chave']);

        $chaveNfce = '26260199999999000191650010000001231123456780';
        $r = $cap('nota_receber', 'POST', '/v1/notas', ['chave' => $chaveNfce, 'origem' => 'android']);
        $idNota = $r['json']['data']['id'];
        $cap('nota_receber_repetida', 'POST', '/v1/notas', ['chave' => $chaveNfce]);
        $cap('notas_recebidas', 'GET', '/v1/notas/recebidas?status=pendente&per_page=2');
        $cap('nota_recebida_detalhe', 'GET', "/v1/notas/recebidas/$idNota");
        $cap('nota_recebida_patch', 'PATCH', "/v1/notas/recebidas/$idNota", ['status' => 'importada', 'mensagem' => 'Importada pelo importar.php']);

        $cap('precos_estatisticas', 'GET', '/v1/precos/estatisticas?produto=arroz');
        $cap('precos_historico', 'GET', '/v1/precos/historico?produto=arroz');
        $cap('precos_melhores', 'GET', '/v1/precos/melhores?produto=arroz&limit=2');

        $srv->req('POST', '/v1/produtos/4/movimentacoes', $auth, ['operacao' => 'ajuste', 'quantidade' => 10]);
        $r = $cap('venda_criar', 'POST', '/v1/vendas', ['itens' => [['produto_id' => 4, 'quantidade' => 2]], 'valor_recebido' => 10]);
        $idVenda = $r['json']['data']['itens'][0]['id'];
        $dataVenda = $db->query('SELECT date(data_venda) FROM vendas WHERE id = ' . (int) $idVenda)->fetchColumn();
        $cap('vendas_lista', 'GET', "/v1/vendas?data=$dataVenda&per_page=2");
        $cap('venda_detalhe', 'GET', "/v1/vendas/$idVenda");
        $cap('caixa_resumo', 'GET', "/v1/caixa/resumo?data=$dataVenda");
        $cap('venda_estorno', 'DELETE', "/v1/vendas/$idVenda");
        $srv->req('POST', '/v1/vendas', $auth, ['itens' => [['produto_id' => 4, 'quantidade' => 1]], 'valor_recebido' => 5]);
        $cap('caixa_fechamento', 'POST', '/v1/caixa/fechamento', ['data' => $dataVenda]);
        $cap('relatorio', 'GET', '/v1/relatorios/produtos?com_estoque=1&per_page=2');

        $cap('erro_401', 'GET', '/v1/produtos', null, []);
        $cap('erro_403', 'PATCH', '/v1/produtos/4', ['preco_venda' => 3.99], ['Authorization' => "Bearer $tokenLeitura"]);
        $cap('erro_400', 'GET', '/v1/produtos/abc');
        $cap('erro_404', 'GET', '/v1/produtos/999999');
        $cap('erro_405', 'PUT', '/v1/produtos', ['x' => 1]);
        $cap('erro_409', 'PATCH', '/v1/produtos/9', ['codigo_barras' => $ean]);
        $cap('erro_422', 'POST', '/v1/vendas', ['itens' => [['produto_id' => 999999, 'quantidade' => 1], ['produto_id' => 4, 'quantidade' => 0]]]);
    } finally {
        unset($srv);
        $db = null;
        apagarArquivo($banco);
        apagarArquivo($bancoApp);
    }

    return $out;
}

/** Corta toda lista com mais de $n itens, para os exemplos ficarem curtos. */
function cortarListas(mixed $v, int $n = 2): mixed
{
    if (!is_array($v)) {
        return $v;
    }
    if (array_is_list($v) && count($v) > $n) {
        $v = array_slice($v, 0, $n);
    }
    foreach ($v as $k => $x) {
        $v[$k] = cortarListas($x, $n);
    }
    return $v;
}

/** @return array{0: string, 1: string[]} [documento, capturas não usadas] */
function gerarDocumento(array $capturas, string $modelo): array
{
    $frases = [200 => 'OK', 201 => 'Created', 204 => 'No Content', 400 => 'Bad Request', 401 => 'Unauthorized',
        404 => 'Not Found', 405 => 'Method Not Allowed', 409 => 'Conflict', 422 => 'Unprocessable Entity'];
    $semChave = ['health', 'erro_401'];
    $bonito = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
    $compacto = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
    $usados = [];

    $doc = preg_replace_callback('/<<<(\w+)>>>/', function ($m) use ($capturas, $frases, $semChave, $bonito, $compacto, &$usados) {
        $id = $m[1];
        if (!isset($capturas[$id])) {
            fwrite(STDERR, "O modelo usa <<<$id>>>, mas não há captura com esse nome.\n");
            exit(1);
        }
        $usados[] = $id;
        $c = $capturas[$id];
        $comChave = !in_array($id, $semChave, true);

        $somenteLeitura = $id === 'erro_403';
        $http = "{$c['metodo']} /api{$c['caminho']}\n"
            . ($comChave ? 'Authorization: Bearer ' . ($somenteLeitura ? '<token-só-de-leitura>' : '<seu-token>') . "\n" : '');
        $curl = 'curl' . ($c['metodo'] !== 'GET' ? " -X {$c['metodo']}" : '')
            . ($comChave ? ' -H "Authorization: Bearer ' . ($somenteLeitura ? '$T_LEITURA' : '$T') . '"' : '');
        if ($c['corpo'] !== null) {
            $http .= "Content-Type: application/json\n\n" . json_encode($c['corpo'], $bonito) . "\n";
            $curl .= " -H \"Content-Type: application/json\" \\\n     -d '" . json_encode($c['corpo'], $compacto) . "'";
        }
        $curl .= ' "$B' . substr($c['caminho'], 3) . '"';

        $status = $c['status'] . ' ' . ($frases[$c['status']] ?? '');
        $resposta = $c['resposta'] === null ? '(sem corpo)' : json_encode($c['resposta'], $bonito);
        $lang = $c['resposta'] === null ? 'text' : 'json';

        return "**Requisição**\n\n```http\n" . rtrim($http) . "\n```\n\n"
            . "```bash\n$curl\n```\n\n"
            . "**Resposta `$status`**\n\n```$lang\n$resposta\n```";
    }, $modelo);

    return [$doc, array_values(array_diff(array_keys($capturas), $usados))];
}

/** @return string[] problemas encontrados */
function conferirTestes(string $doc, string $suite): array
{
    preg_match_all("/verificar\('([^']+)'/u", $suite, $m);
    $naSuite = array_unique($m[1]);

    preg_match_all('/^\*\*Testes:\*\* (.+)$/mu', $doc, $linhas);
    $noDoc = [];
    foreach ($linhas[1] as $linha) {
        preg_match_all('/`([^`]+)`/u', $linha, $n);
        array_push($noDoc, ...$n[1]);
    }
    $noDoc = array_unique($noDoc);

    $problemas = [];
    if ($x = array_diff($noDoc, $naSuite)) {
        $problemas[] = 'Citados no modelo, mas inexistentes na suíte: ' . implode(' | ', $x);
    }
    if ($x = array_diff($naSuite, $noDoc)) {
        $problemas[] = 'Testes da suíte sem endpoint no modelo: ' . implode(' | ', $x);
    }
    if (preg_match_all('/<<<\w+>>>/', $doc)) {
        $problemas[] = 'Restaram marcadores <<<...>>> no documento.';
    }
    return $problemas;
}
