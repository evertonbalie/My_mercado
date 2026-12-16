<?php
// Regressão das telas antigas: executa as ações AJAX de api_estoque.php, gestao_estoque.php
// e vendas.php numa cópia do projeto + banco e grava as respostas e o estado final em JSON.
// Rode antes e depois de uma refatoração e compare os arquivos.
//
//   php api/tests/legado_regressao.php saida.json

require __DIR__ . '/lib.php';

$saida = $argv[1] ?? 'php://stdout';
$tmp = sys_get_temp_dir() . '/mercado_legado_' . getmypid();
removerDiretorio($tmp);
@mkdir($tmp, 0777, true);
foreach (glob(RAIZ_PROJETO . '/*.php') as $f) {
    copy($f, $tmp . '/' . basename($f));
}
copy(RAIZ_PROJETO . '/meus_precos.db', $tmp . '/meus_precos.db');
copiarDiretorio(RAIZ_PROJETO . '/api', $tmp . '/api');

$pdo = new PDO("sqlite:$tmp/meus_precos.db");
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$produtoA = $pdo->query('SELECT nome_produto FROM estoque_produtos WHERE id = 4')->fetchColumn();
$produtoB = $pdo->query("SELECT nome_produto FROM estoque_produtos p
    WHERE NOT EXISTS (SELECT 1 FROM estoque_lotes l WHERE l.nome_produto = p.nome_produto) ORDER BY id LIMIT 1")->fetchColumn();
$maxVendaInicial = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM vendas')->fetchColumn();
$pdo = null;

$srv = new ServidorTeste($tmp, null);
$form = ['Content-Type' => 'form'];
$log = [];

// Remove campos que mudam a cada execução (datas)
$limpar = function ($v) use (&$limpar) {
    if (!is_array($v)) {
        return $v;
    }
    unset($v['data_venda']);
    return array_map($limpar, $v);
};
$chamar = function (string $nome, string $metodo, string $url, $corpo = null, array $h = []) use ($srv, &$log, $limpar) {
    $r = $srv->req($metodo, $url, $h, $corpo);
    $log[] = [
        'passo' => $nome,
        'status' => $r['status'],
        'resposta' => $r['json'] !== null ? $limpar($r['json']) : mb_substr($r['corpo'], 0, 300),
    ];
    return $r;
};

// api_estoque.php (usado pelo modal de estoque do index.php)
$chamar('api_estoque buscar', 'GET', '/api_estoque.php?acao=buscar&produto=' . urlencode($produtoA));
foreach ([['entrada', 3], ['saida', 2], ['saida', 100], ['ajuste', 4], ['entrada', 2]] as [$op, $q]) {
    $chamar("api_estoque salvar $op $q", 'POST', '/api_estoque.php',
        ['acao' => 'salvar', 'produto' => $produtoA, 'preco_venda' => '2.75', 'quantidade' => $q, 'operacao' => $op], $form);
}
$chamar('api_estoque salvar sem produto', 'POST', '/api_estoque.php', ['acao' => 'salvar', 'produto' => ''], $form);
$chamar('api_estoque buscar depois', 'GET', '/api_estoque.php?acao=buscar&produto=' . urlencode($produtoA));

// gestao_estoque.php
$g = '/gestao_estoque.php?ajax=1&acao=';
$chamar('gestao movimentar entrada', 'POST', $g . 'movimentar', ['nome_produto' => $produtoA, 'preco_venda' => '3', 'quantidade' => '5',
    'operacao' => 'entrada', 'validade' => '2099-12-31', 'codigo_barras' => '7890000000017'], $form);
$chamar('gestao movimentar entrada mesmo lote', 'POST', $g . 'movimentar', ['nome_produto' => $produtoA, 'preco_venda' => '3', 'quantidade' => '1',
    'operacao' => 'entrada', 'validade' => '2099-12-31'], $form);
$chamar('gestao movimentar saida 3', 'POST', $g . 'movimentar', ['nome_produto' => $produtoA, 'preco_venda' => '3', 'quantidade' => '3', 'operacao' => 'saida'], $form);
$chamar('gestao movimentar saida 1000', 'POST', $g . 'movimentar', ['nome_produto' => $produtoA, 'preco_venda' => '3', 'quantidade' => '1000', 'operacao' => 'saida'], $form);
$chamar('gestao movimentar ajuste', 'POST', $g . 'movimentar', ['nome_produto' => $produtoA, 'preco_venda' => '3.5', 'quantidade' => '6',
    'operacao' => 'ajuste', 'validade' => '2099-12-31'], $form);
$chamar('gestao buscar_codigo', 'GET', $g . 'buscar_codigo&codigo=7890000000017');
$chamar('gestao buscar_codigo inexistente', 'GET', $g . 'buscar_codigo&codigo=1111111111111');
$chamar('gestao salvar_codigo_barras', 'POST', $g . 'salvar_codigo_barras', ['nome_produto' => $produtoA, 'codigo' => '7890000000024'], $form);
$chamar('gestao vincular_codigo', 'POST', $g . 'vincular_codigo', ['nome_produto' => $produtoA, 'codigo' => '7890000000031'], $form);

// vendas.php
$v = '/vendas.php?ajax=1&acao=';
$chamar('vendas buscar_produto', 'GET', $v . 'buscar_produto&q=' . urlencode(substr($produtoA, 0, 10)));
$chamar('vendas buscar_codigo', 'GET', $v . 'buscar_codigo&codigo=7890000000031');
$chamar('vendas finalizar', 'POST', $v . 'finalizar_venda', [
    'itens' => [
        ['nome_produto' => $produtoA, 'quantidade' => 2, 'preco_venda' => 3.5],
        ['nome_produto' => $produtoB, 'quantidade' => 1, 'preco_venda' => 5],
        ['nome_produto' => $produtoA, 'quantidade' => 50, 'preco_venda' => 3.5],
    ],
    'valor_recebido' => 200,
]);
$chamar('vendas finalizar vazio', 'POST', $v . 'finalizar_venda', ['itens' => []]);

$pdo = new PDO("sqlite:$tmp/meus_precos.db");
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$ultimaVenda = (int) $pdo->query('SELECT MAX(id) FROM vendas')->fetchColumn();
$pdo = null;

$chamar('vendas estornar', 'POST', $v . 'estornar_venda', ['id' => $ultimaVenda], $form);
$chamar('vendas estornar inexistente', 'POST', $v . 'estornar_venda', ['id' => 999999], $form);
$chamar('vendas fechar_caixa', 'POST', $v . 'fechar_caixa', ['data' => gmdate('Y-m-d')], $form);

$chamar = null; // a closure guarda referência ao servidor
unset($srv);

$pdo = new PDO("sqlite:$tmp/meus_precos.db");
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$q = fn($sql, $p = []) => (function ($s) use ($p) { $s->execute($p); return $s->fetchAll(); })($pdo->prepare($sql));
$estado = [
    'lotes' => $q('SELECT nome_produto, validade, quantidade FROM estoque_lotes WHERE nome_produto IN (?, ?) ORDER BY nome_produto, validade', [$produtoA, $produtoB]),
    'produto' => $q('SELECT nome_produto, preco_venda, codigo_barras FROM estoque_produtos WHERE nome_produto IN (?, ?) ORDER BY nome_produto', [$produtoA, $produtoB]),
    'compras_codigo' => $q('SELECT DISTINCT codigo_barras FROM compras WHERE produto = ?', [$produtoA]),
    'vendas' => $q('SELECT nome_produto, quantidade, preco_unitario, valor_total, valor_recebido, troco, fechado FROM vendas WHERE id > ? ORDER BY id', [$maxVendaInicial]),
];
$pdo = $q = null;
removerDiretorio($tmp);

file_put_contents($saida, json_encode(['passos' => $log, 'estado_final' => $estado], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . "\n");
echo "Regressão gravada em $saida (" . count($log) . " passos)\n";
