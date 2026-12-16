<?php
// Testes de ponta a ponta da API REST.
// Sobe um servidor PHP embutido apontando para uma CÓPIA do meus_precos.db (o banco real não é alterado).
//
//   php api/tests/api_test.php

require __DIR__ . '/lib.php';
require __DIR__ . '/../bootstrap.php';

$chave = ((array) Api\Config::get('api_keys', []))[0] ?? '';
if ($chave === '') {
    fwrite(STDERR, "Configure ao menos uma chave em api/config.php (api_keys) antes de rodar os testes.\n");
    exit(1);
}

$banco = sys_get_temp_dir() . '/mercado_api_teste_' . getmypid() . '.db';
copy(RAIZ_PROJETO . '/meus_precos.db', $banco);
$api = realpath(__DIR__ . '/..');
// API_ALVO=laravel roda a mesma suíte contra laravel-api/ (public/index.php, prefixo /api)
$bancoApp = null;
if (getenv('API_ALVO') === 'laravel') {
    // Cópias dos dois bancos; a chave de teste entra como chave estática só neste servidor
    $bancoApp = sys_get_temp_dir() . '/mercado_app_teste_' . getmypid() . '.db';
    copy(RAIZ_PROJETO . '/laravel-api/database/database.sqlite', $bancoApp);
    $pub = realpath(RAIZ_PROJETO . '/laravel-api/public');
    $srv = new ServidorTeste($pub, $pub . '/index.php', [
        'MERCADO_DB_PATH' => $banco,
        'DB_DATABASE' => $bancoApp,
        'API_KEYS' => $chave,
        'API_RATE_LIMIT' => '100000',
        'CACHE_STORE' => 'array',
    ], '/api');
} else {
    $srv = new ServidorTeste($api, $api . '/index.php', ['MERCADO_DB_PATH' => $banco]);
}

$auth = ['X-API-Key' => $chave];
$ok = 0;
$falhas = [];

function verificar(string $nome, bool $condicao, mixed $contexto = null): void
{
    global $ok, $falhas;
    if ($condicao) {
        $ok++;
        echo "  ✔ $nome\n";
    } else {
        $falhas[] = $nome;
        echo "  ✘ $nome\n";
        if ($contexto !== null) {
            echo '      ' . mb_substr(is_string($contexto) ? $contexto : json_encode($contexto, JSON_UNESCAPED_UNICODE), 0, 400) . "\n";
        }
    }
}

function get(string $url, ?array $h = null): array { global $srv, $auth; return $srv->req('GET', $url, $h ?? $auth); }
function enviar(string $metodo, string $url, mixed $corpo, array $extra = []): array { global $srv, $auth; return $srv->req($metodo, $url, $auth + $extra, $corpo); }
function erro(array $r): ?string { return $r['json']['error']['code'] ?? null; }

$db = new PDO("sqlite:$banco");
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$estoqueDe = fn(string $nome) => (float) $db->query('SELECT COALESCE(SUM(quantidade),0) FROM estoque_lotes WHERE nome_produto = ' . $db->quote($nome))->fetchColumn();

echo "\nInfraestrutura\n";
$r = get('/v1/health', []);
verificar('GET /health é público e responde 200', $r['status'] === 200 && $r['json']['data']['status'] === 'ok', $r['corpo']);
verificar('Content-Type JSON UTF-8', str_starts_with($r['headers']['content-type'] ?? '', 'application/json; charset=utf-8'));
verificar('horário no fuso de Brasília (-03:00)', str_ends_with($r['json']['data']['hora_servidor'] ?? '', '-03:00'), $r['corpo']);
$r = get('/v1/produtos', []);
verificar('sem API key → 401', $r['status'] === 401 && erro($r) === 'nao_autorizado', $r['corpo']);
$r = get('/v1/produtos', ['X-API-Key' => 'errada']);
verificar('API key errada → 401', $r['status'] === 401);
$r = get('/v1/produtos?per_page=1', ['Authorization' => "Bearer $chave"]);
verificar('Authorization: Bearer aceito', $r['status'] === 200, $r['corpo']);
$r = get('/v1/nao-existe');
verificar('rota inexistente → 404', $r['status'] === 404 && erro($r) === 'nao_encontrado');
$r = $srv->req('PUT', '/v1/produtos', $auth, ['x' => 1]);
verificar('método errado → 405', $r['status'] === 405 && erro($r) === 'metodo_nao_permitido', $r['corpo']);
$r = $srv->req('OPTIONS', '/v1/produtos', ['Origin' => 'http://exemplo.com', 'Access-Control-Request-Method' => 'POST']);
verificar('OPTIONS (preflight CORS) → 204 com headers', $r['status'] === 204 && isset($r['headers']['access-control-allow-origin']), $r['headers']);
$r = enviar('POST', '/v1/vendas', '{invalido');
verificar('JSON malformado → 400', $r['status'] === 400 && erro($r) === 'requisicao_invalida', $r['corpo']);

echo "\nProdutos\n";
$r = get('/v1/produtos?per_page=5');
verificar('lista paginada com meta', $r['status'] === 200 && count($r['json']['data']) === 5 && $r['json']['meta']['per_page'] === 5 && $r['json']['meta']['total'] > 5, $r['corpo']);
$p = $r['json']['data'][0];
verificar('tipos: id int, preço e estoque float', is_int($p['id']) && is_float($p['preco_venda']) && is_float($p['estoque_total']), $p);
$r = get('/v1/produtos?busca=VINAGRE&com_estoque=1');
verificar('filtro busca + com_estoque', $r['status'] === 200 && count(array_filter($r['json']['data'], fn($x) => $x['estoque_total'] <= 0 || !str_contains($x['nome_produto'], 'VINAGRE'))) === 0, $r['corpo']);
$r = get('/v1/produtos?per_page=500');
verificar('per_page acima do máximo → 422', $r['status'] === 422 && isset($r['json']['error']['details']['per_page']), $r['corpo']);
$r = get('/v1/produtos?com_estoque=talvez');
verificar('booleano inválido → 422', $r['status'] === 422);
$r = get('/v1/produtos/4');
verificar('detalhe com lotes e última compra', $r['status'] === 200 && $r['json']['data']['id'] === 4 && is_array($r['json']['data']['lotes']) && array_key_exists('ultima_compra', $r['json']['data']), $r['corpo']);
$nomeA = $r['json']['data']['nome_produto'];
$r = get('/v1/produtos/999999');
verificar('produto inexistente → 404', $r['status'] === 404);
$r = get('/v1/produtos/abc');
verificar('id não numérico → 400', $r['status'] === 400, $r['corpo']);

echo "\nCódigo de barras / PATCH\n";
$r = enviar('PATCH', '/v1/produtos/4', ['preco_venda' => 3.49, 'codigo_barras' => '7891234567895']);
verificar('PATCH preço e código → 200', $r['status'] === 200 && $r['json']['data']['preco_venda'] === 3.49 && $r['json']['data']['codigo_barras'] === '7891234567895', $r['corpo']);
verificar('código propagado para compras', (int) $db->query("SELECT COUNT(*) FROM compras WHERE produto = " . $db->quote($nomeA) . " AND codigo_barras = '7891234567895'")->fetchColumn() > 0 || (int) $db->query("SELECT COUNT(*) FROM compras WHERE produto = " . $db->quote($nomeA))->fetchColumn() === 0);
$r = get('/v1/produtos/codigo/7891234567895');
verificar('GET /produtos/codigo/{ean} encontra', $r['status'] === 200 && $r['json']['data']['id'] === 4, $r['corpo']);
$r = get('/v1/produtos/codigo/7890000000000');
verificar('código desconhecido → 404', $r['status'] === 404);
$r = get('/v1/produtos/codigo/12');
verificar('código curto → 422', $r['status'] === 422);
$r = enviar('PATCH', '/v1/produtos/9', ['codigo_barras' => '7891234567895']);
verificar('código já usado por outro produto → 409', $r['status'] === 409 && erro($r) === 'conflito', $r['corpo']);
$r = enviar('PATCH', '/v1/produtos/4', ['preco_venda' => -1]);
verificar('preço negativo → 422', $r['status'] === 422 && isset($r['json']['error']['details']['preco_venda']), $r['corpo']);
$r = enviar('PATCH', '/v1/produtos/4', []);
verificar('PATCH sem campos → 422', $r['status'] === 422, $r['corpo']);

echo "\nMovimentações de estoque\n";
$antes = $estoqueDe($nomeA);
$r = enviar('POST', '/v1/produtos/4/movimentacoes', ['operacao' => 'entrada', 'quantidade' => 5, 'validade' => '2099-01-31']);
verificar('entrada → 201 e soma no estoque', $r['status'] === 201 && $estoqueDe($nomeA) === $antes + 5 && $r['json']['data']['produto']['estoque_total'] === $antes + 5, $r['corpo']);
$r = enviar('POST', '/v1/produtos/4/movimentacoes', ['operacao' => 'ajuste', 'quantidade' => 2, 'validade' => '2099-01-31']);
// Controle por lote desligado (EstoqueService::USAR_LOTES = false): saldo único, a validade é ignorada.
verificar('ajuste define o saldo do produto', $r['status'] === 201 && $estoqueDe($nomeA) === 2.0, $r['corpo']);
$r = enviar('POST', '/v1/produtos/4/movimentacoes', ['operacao' => 'saida', 'quantidade' => 1]);
verificar('saída baixa 1', $r['status'] === 201 && $estoqueDe($nomeA) === 1.0 && $r['json']['data']['quantidade_nao_baixada'] === 0.0, $r['corpo']);
$r = enviar('POST', '/v1/produtos/4/movimentacoes', ['operacao' => 'saida', 'quantidade' => 10000]);
verificar('saída maior que o estoque zera e informa o que faltou', $r['status'] === 201 && $estoqueDe($nomeA) === 0.0 && $r['json']['data']['quantidade_nao_baixada'] === 9999.0, $r['corpo']);
$r = enviar('POST', '/v1/produtos/4/movimentacoes', ['operacao' => 'entrada', 'quantidade' => '3', 'validade' => '2099-02-28'], ['Content-Type' => 'form']);
verificar('aceita formulário (x-www-form-urlencoded)', $r['status'] === 201 && $estoqueDe($nomeA) === 3.0, $r['corpo']);
$r = enviar('POST', '/v1/produtos/4/movimentacoes', ['operacao' => 'transferir', 'quantidade' => 0, 'validade' => '2099-02-30']);
verificar('operação/quantidade/data inválidas → 422 com detalhes', $r['status'] === 422 && count($r['json']['error']['details']) >= 2, $r['corpo']);
$r = get('/v1/produtos/4/lotes');
verificar('lotes com saldo', $r['status'] === 200 && count(array_filter($r['json']['data'], fn($l) => $l['quantidade'] <= 0)) === 0, $r['corpo']);
$r = get('/v1/produtos/4/lotes?todos=1');
verificar('lotes ?todos=1 (saldo único)', $r['status'] === 200 && count($r['json']['data']) === 1, $r['corpo']);
$r = get('/v1/estoque/vencendo?dias=90');
verificar('estoque vencendo', $r['status'] === 200 && $r['json']['meta']['dias'] === 90 && count(array_filter($r['json']['data'], fn($l) => $l['dias_para_vencer'] > 90)) === 0, $r['corpo']);
$r = get('/v1/estoque/vencendo?dias=abc');
verificar('dias inválido → 422', $r['status'] === 422);

echo "\nCompras / notas / preços\n";
$r = get('/v1/compras?per_page=3&order_by=preco&order_dir=asc');
$precos = array_column($r['json']['data'] ?? [], 'preco');
verificar('lista ordenada por preço asc', $r['status'] === 200 && $precos === array_values(array_sort($precos)), $r['corpo']);
$r = get('/v1/compras?data_inicio=2026-09-01&data_fim=2026-09-30&per_page=200');
verificar('filtro por período de emissão', $r['status'] === 200 && count(array_filter($r['json']['data'], fn($c) => !str_starts_with((string) $c['data_emissao'], '2026-09'))) === 0, $r['corpo']);
$r = get('/v1/compras?order_by=senha');
verificar('order_by fora da whitelist → 422', $r['status'] === 422);
$r = get('/v1/compras?data_inicio=2026-10-01&data_fim=2026-01-01');
verificar('data_fim antes de data_inicio → 422', $r['status'] === 422);
$compra = $db->query("SELECT id, chave FROM compras WHERE length(chave) = 44 ORDER BY id DESC LIMIT 1")->fetch();
$r = get('/v1/compras/' . $compra['id']);
verificar('detalhe de compra', $r['status'] === 200 && $r['json']['data']['id'] === (int) $compra['id'], $r['corpo']);
$r = get('/v1/compras/999999');
verificar('compra inexistente → 404', $r['status'] === 404);
$r = get('/v1/notas/' . $compra['chave']);
verificar('nota agrupada com itens e total', $r['status'] === 200 && $r['json']['data']['quantidade_itens'] === count($r['json']['data']['itens']) && is_float($r['json']['data']['valor_total']), $r['corpo']);
$r = get('/v1/notas/123');
verificar('chave curta → 422', $r['status'] === 422);
$r = get('/v1/notas/' . str_repeat('9', 44));
verificar('nota inexistente → 404', $r['status'] === 404);

echo "\nNotas recebidas do app\n";
$chaveNfce = '262601' . '99999999000191' . '65' . '001' . '000000123' . '1' . '12345678' . '0';
$chaveNfe = '262601' . '99999999000191' . '55' . '002' . '000000124' . '1' . '12345679' . '0';

$r = enviar('POST', '/v1/notas', ['chave' => $chaveNfce, 'origem' => 'android']);
$idRecebida = $r['json']['data']['id'] ?? 0;
verificar('POST /notas recebe NFC-e → 201 pendente', $r['status'] === 201 && ($r['json']['data']['chave'] ?? null) === $chaveNfce && ($r['json']['data']['tipo'] ?? null) === 'nfce' && ($r['json']['data']['status'] ?? null) === 'pendente' && ($r['json']['data']['ja_recebida'] ?? null) === false, $r['corpo']);

$r = enviar('POST', '/v1/notas', ['chave' => $chaveNfce]);
verificar('reenvio da mesma chave → 200 e ja_recebida', $r['status'] === 200 && ($r['json']['data']['id'] ?? null) === $idRecebida && ($r['json']['data']['ja_recebida'] ?? null) === true, $r['corpo']);

$urlQr = 'https://app.sefa.pa.gov.br/consulta-nfce/#/consulta?p=' . $chaveNfe . '|2|1|1|ABC';
$r = enviar('POST', '/v1/notas', ['url' => $urlQr, 'origem' => 'android'], ['Content-Type' => 'form']);
verificar('aceita URL do QR Code e formulário → detecta NF-e', $r['status'] === 201 && ($r['json']['data']['chave'] ?? null) === $chaveNfe && ($r['json']['data']['tipo'] ?? null) === 'nfe', $r['corpo']);

$r = enviar('POST', '/v1/notas', ['chave' => '123']);
verificar('chave fora de 44 dígitos → 422', $r['status'] === 422 && isset($r['json']['error']['details']['chave']), $r['corpo']);
$r = enviar('POST', '/v1/notas', []);
verificar('POST /notas sem chave → 422', $r['status'] === 422 && isset($r['json']['error']['details']['chave']), $r['corpo']);
$r = enviar('POST', '/v1/notas', ['chave' => str_repeat('9', 45)]);
verificar('45 dígitos → 422', $r['status'] === 422, $r['corpo']);

$r = get('/v1/notas/recebidas?status=pendente');
verificar('lista fila pendente com meta', $r['status'] === 200 && $r['json']['meta']['pendentes'] >= 2 && in_array($chaveNfce, array_column($r['json']['data'], 'chave'), true), $r['corpo']);
$r = get('/v1/notas/recebidas?tipo=nfe');
verificar('filtro por tipo', $r['status'] === 200 && count(array_filter($r['json']['data'], fn($n) => $n['tipo'] !== 'nfe')) === 0, $r['corpo']);
$r = get('/v1/notas/recebidas?status=feito');
verificar('status inválido na listagem → 422', $r['status'] === 422, $r['corpo']);

$r = get("/v1/notas/recebidas/$idRecebida");
verificar('detalhe da chave recebida', $r['status'] === 200 && $r['json']['data']['id'] === $idRecebida && $r['json']['data']['chave'] === $chaveNfce, $r['corpo']);
$r = get('/v1/notas/recebidas/999999');
verificar('chave recebida inexistente → 404', $r['status'] === 404);
$r = get('/v1/notas/recebidas/abc');
verificar('id inválido → 400', $r['status'] === 400);

$r = enviar('PATCH', "/v1/notas/recebidas/$idRecebida", ['status' => 'processando']);
verificar('PATCH processando → 200', $r['status'] === 200 && $r['json']['data']['status'] === 'processando' && $r['json']['data']['processada_em'] === null, $r['corpo']);
$r = enviar('PATCH', "/v1/notas/recebidas/$idRecebida", ['status' => 'importada', 'mensagem' => 'Importada pelo importar.php']);
verificar('PATCH importada preenche processada_em', $r['status'] === 200 && $r['json']['data']['status'] === 'importada' && $r['json']['data']['processada_em'] !== null, $r['corpo']);
$r = get('/v1/notas/recebidas?status=importada');
verificar('fila importada', $r['status'] === 200 && in_array($idRecebida, array_column($r['json']['data'], 'id'), true), $r['corpo']);
$r = enviar('PATCH', "/v1/notas/recebidas/$idRecebida", ['status' => 'feito']);
verificar('PATCH com status inválido → 422', $r['status'] === 422, $r['corpo']);
$r = enviar('PATCH', '/v1/notas/recebidas/999999', ['status' => 'importada']);
verificar('PATCH de chave inexistente → 404', $r['status'] === 404);

$db->prepare('DELETE FROM notas_recebidas WHERE chave = ?')->execute([$compra['chave']]);
$r = enviar('POST', '/v1/notas', ['chave' => $compra['chave']]);
verificar('chave já existente em compras entra como importada', $r['status'] === 201 && ($r['json']['data']['status'] ?? null) === 'importada' && ($r['json']['data']['ja_recebida'] ?? null) === false && ($r['json']['data']['processada_em'] ?? null) !== null, $r['corpo']);
$r = get('/v1/precos/estatisticas?produto=arroz');
verificar('estatísticas de preço', $r['status'] === 200 && $r['json']['data']['minimo'] <= $r['json']['data']['media'] && $r['json']['data']['media'] <= $r['json']['data']['maximo'], $r['corpo']);
$r = get('/v1/precos/historico?produto=arroz');
verificar('histórico de preço', $r['status'] === 200 && $r['json']['meta']['total'] === count($r['json']['data']), $r['corpo']);
$r = get('/v1/precos/melhores?produto=arroz&limit=3');
$precos = array_column($r['json']['data'] ?? [], 'preco');
verificar('melhores preços (limit + ordem)', $r['status'] === 200 && count($precos) <= 3 && $precos === array_values(array_sort($precos)), $r['corpo']);
$r = get('/v1/precos/melhores?produto=a');
verificar('termo curto → 422', $r['status'] === 422);

echo "\nVendas / caixa\n";
enviar('POST', '/v1/produtos/4/movimentacoes', ['operacao' => 'ajuste', 'quantidade' => 10]);
$antes = $estoqueDe($nomeA);
$r = enviar('POST', '/v1/vendas', ['itens' => [['produto_id' => 4, 'quantidade' => 2]], 'valor_recebido' => 10]);
$venda = $r['json']['data'] ?? [];
verificar('venda → 201 com preço cadastrado, total e troco', $r['status'] === 201 && $venda['total'] === 6.98 && $venda['troco'] === 3.02 && count($venda['itens']) === 1, $r['corpo']);
verificar('venda baixou o estoque', $estoqueDe($nomeA) === $antes - 2);
$idVenda = $venda['itens'][0]['id'] ?? 0;
$r = enviar('POST', '/v1/vendas', ['itens' => [['nome_produto' => $nomeA, 'quantidade' => 1, 'preco_unitario' => 5]]]);
verificar('venda por nome com preço informado', $r['status'] === 201 && $r['json']['data']['total'] === 5.0, $r['corpo']);
$vendasAntes = (int) $db->query('SELECT COUNT(*) FROM vendas')->fetchColumn();
$r = enviar('POST', '/v1/vendas', ['itens' => [['produto_id' => 4, 'quantidade' => 2]], 'valor_recebido' => 1]);
verificar('valor recebido insuficiente → 422', $r['status'] === 422 && isset($r['json']['error']['details']['valor_recebido']), $r['corpo']);
$r = enviar('POST', '/v1/vendas', ['itens' => []]);
verificar('venda sem itens → 422', $r['status'] === 422);
$r = enviar('POST', '/v1/vendas', ['itens' => [['produto_id' => 999999, 'quantidade' => 1], ['produto_id' => 4, 'quantidade' => 0]]]);
verificar('itens inválidos → 422 com detalhe por item', $r['status'] === 422 && isset($r['json']['error']['details']['itens[0].produto_id'], $r['json']['error']['details']['itens[1].quantidade']), $r['corpo']);
$semPreco = (int) $db->query('SELECT id FROM estoque_produtos WHERE preco_venda = 0 OR preco_venda IS NULL LIMIT 1')->fetchColumn();
$r = enviar('POST', '/v1/vendas', ['itens' => [['produto_id' => $semPreco, 'quantidade' => 1]]]);
verificar('produto sem preço de venda → 422', $r['status'] === 422 && isset($r['json']['error']['details']['itens[0].preco_unitario']), $r['corpo']);
verificar('venda rejeitada não grava nada', $vendasAntes === (int) $db->query('SELECT COUNT(*) FROM vendas')->fetchColumn());

$dataVenda = $db->query("SELECT date(data_venda) FROM vendas WHERE id = " . (int) $idVenda)->fetchColumn();
$r = get("/v1/vendas?data=$dataVenda&fechado=0");
verificar('lista vendas do dia', $r['status'] === 200 && in_array($idVenda, array_column($r['json']['data'], 'id'), true), $r['corpo']);
$r = get("/v1/vendas/$idVenda");
verificar('detalhe da venda com data ISO 8601', $r['status'] === 200 && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[-+]\d{2}:\d{2}$/', $r['json']['data']['data_venda']) === 1, $r['corpo']);
$antes = $estoqueDe($nomeA);
$r = $srv->req('DELETE', "/v1/vendas/$idVenda", $auth);
verificar('estorno → 204 e devolve estoque', $r['status'] === 204 && $r['corpo'] === '' && $estoqueDe($nomeA) === $antes + 2, $r);
$r = $srv->req('DELETE', "/v1/vendas/$idVenda", $auth);
verificar('estornar de novo → 404', $r['status'] === 404);
$r = get("/v1/caixa/resumo?data=$dataVenda&fechado=0");
verificar('resumo do caixa', $r['status'] === 200 && $r['json']['data']['total_vendas'] >= 1 && is_array($r['json']['data']['por_produto']), $r['corpo']);
$r = enviar('POST', '/v1/caixa/fechamento', ['data' => $dataVenda]);
verificar('fechamento de caixa', $r['status'] === 200 && $r['json']['data']['vendas_fechadas_agora'] >= 1, $r['corpo']);
$idFechada = $r['json']['data']['vendas'][0]['id'] ?? 0;
$r = $srv->req('DELETE', "/v1/vendas/$idFechada", $auth);
verificar('estornar venda de caixa fechado → 409', $r['status'] === 409, $r['corpo']);
$r = enviar('POST', '/v1/caixa/fechamento', ['data' => '31/12/2026']);
verificar('data em formato errado → 422', $r['status'] === 422);

echo "\nRelatórios / segurança\n";
$r = get('/v1/relatorios/produtos?com_estoque=1&per_page=1000');
verificar('relatório de produtos com resumo', $r['status'] === 200 && isset($r['json']['meta']['resumo']['valor_estoque_venda']), $r['corpo']);
$r = get('/v1/produtos?busca=' . urlencode("' OR 1=1 --"));
verificar('injeção SQL na busca não retorna nada', $r['status'] === 200 && $r['json']['meta']['total'] === 0, $r['corpo']);
$r = get('/v1/configuracoes');
verificar('configurações (token Telegram) não expostas', $r['status'] === 404);

function array_sort(array $a): array { sort($a); return $a; }

unset($srv);
$db = $estoqueDe = null;
apagarArquivo($banco);
if ($bancoApp) {
    apagarArquivo($bancoApp);
}

$total = $ok + count($falhas);
echo "\n$ok/$total testes passaram.\n";
if ($falhas) {
    echo "Falhas:\n - " . implode("\n - ", $falhas) . "\n";
    exit(1);
}
