<?php
// gestao_estoque.php
require_once __DIR__ . '/api/bootstrap.php';
require_once __DIR__ . '/nfe/CodigoBarras.php';

use Api\Services\EstoqueService;

error_reporting(E_ALL);
ini_set('display_errors', 1);

date_default_timezone_set('America/Sao_Paulo');

$erro_sync = null;

try {
    $pdo = new PDO("sqlite:meus_precos.db");
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // 1. Tabela Principal de Produtos
    $pdo->exec("CREATE TABLE IF NOT EXISTS estoque_produtos (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        nome_produto TEXT NOT NULL UNIQUE,
        preco_venda REAL DEFAULT 0.00,
        quantidade INTEGER DEFAULT 0
    )");

    try {
        $pdo->exec("ALTER TABLE estoque_produtos ADD COLUMN codigo_barras TEXT");
    } catch (Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE estoque_produtos ADD COLUMN validade TEXT");
    } catch (Exception $e) {
    }

    // 2. NOVA TABELA: Controle de Lotes
    $pdo->exec("CREATE TABLE IF NOT EXISTS estoque_lotes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        nome_produto TEXT NOT NULL,
        validade TEXT NOT NULL,
        quantidade INTEGER DEFAULT 0,
        UNIQUE(nome_produto, validade)
    )");

    // 3. Tabela de Configurações
    $pdo->exec("CREATE TABLE IF NOT EXISTS configuracoes (chave TEXT PRIMARY KEY, valor TEXT)");
    $pdo->exec("INSERT OR IGNORE INTO configuracoes (chave, valor) VALUES ('alerta_dias', '30')");
    $pdo->exec("INSERT OR IGNORE INTO configuracoes (chave, valor) VALUES ('telegram_token', '')");
    $pdo->exec("INSERT OR IGNORE INTO configuracoes (chave, valor) VALUES ('telegram_chat_id', '')");

    $pdo->exec("INSERT OR IGNORE INTO configuracoes (chave, valor) VALUES ('telegram_modo', 'agendado')");
    $pdo->exec("INSERT OR IGNORE INTO configuracoes (chave, valor) VALUES ('telegram_intervalo', '60')"); // Em minutos
    $pdo->exec("INSERT OR IGNORE INTO configuracoes (chave, valor) VALUES ('telegram_ultimo_envio', '0')"); // Timestamp

    // Controle por lote desligado: junta os lotes de cada produto num saldo único (uma vez só).
    (new EstoqueService($pdo))->consolidarLotes();

    // Compras que ainda não têm produto no cadastro: mesma regra da importação
    // (reaproveita pelo nome, código de barras ou nome parecido; só cria o que for novo).
    try {
        require_once __DIR__ . '/nfe/CatalogoProdutos.php';
        (new CatalogoProdutos($pdo))->sincronizarDeCompras();
    } catch (Exception $e) {
        $erro_sync = $e->getMessage();
    }

} catch (PDOException $e) {
    die("Erro de conexão: " . $e->getMessage());
}

$stmtCfg = $pdo->query("SELECT chave, valor FROM configuracoes");
$config = [];
while ($row = $stmtCfg->fetch(PDO::FETCH_ASSOC)) {
    $config[$row['chave']] = $row['valor'];
}

// ==========================================
// FUNÇÃO CENTRAL DE DISPARO DO TELEGRAM
// ==========================================
function processarEnvioTelegram($pdo, $config)
{
    $botToken = $config['telegram_token'] ?? '';
    $chatId = $config['telegram_chat_id'] ?? '';
    $diasAlerta = intval($config['alerta_dias'] ?? 30);
    $modo = $config['telegram_modo'] ?? 'agendado';

    if (!EstoqueService::USAR_LOTES) {
        return ['status' => 'ignorado', 'msg' => 'Controle de validade (lotes) desligado.'];
    }
    if (empty($botToken) || empty($chatId)) {
        return ['status' => 'ignorado', 'msg' => 'Faltam configurações do Telegram.'];
    }

    $horarioParaDisparar = null;
    $historico = json_decode($config['telegram_historico'] ?? '{"data":"","enviados":[]}', true);
    $hoje = date('Y-m-d');
    $agora = date('H:i');

    if (!isset($historico['data']) || $historico['data'] !== $hoje) {
        $historico = ['data' => $hoje, 'enviados' => []];
    }

    // Lógica 1: Se for por Horários Agendados
    if ($modo === 'agendado') {
        $horarios_str = $config['telegram_horarios'] ?? '';
        $horarios = array_filter(array_map('trim', explode(',', $horarios_str)));

        foreach ($horarios as $h) {
            if ($agora >= $h && !in_array($h, $historico['enviados'])) {
                $horarioParaDisparar = $h;
                break;
            }
        }
    }
    // Lógica 2: Se for por Intervalo de Tempo (Minutos)
    else if ($modo === 'intervalo') {
        $intervaloMinutos = intval($config['telegram_intervalo'] ?? 60);
        $ultimoEnvioTs = intval($config['telegram_ultimo_envio'] ?? 0);
        $agoraTs = time();

        // Verifica se a diferença entre agora e o último envio é maior que o intervalo escolhido
        if (($agoraTs - $ultimoEnvioTs) >= ($intervaloMinutos * 60)) {
            $horarioParaDisparar = $agora; // Usa a hora atual para avisar que disparou
        }
    }

    if ($horarioParaDisparar) {
        $stmt = $pdo->query("SELECT nome_produto, validade, quantidade FROM estoque_lotes WHERE validade <= date('now', '+" . $diasAlerta . " days') AND quantidade > 0 ORDER BY validade ASC");
        $expirando = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($expirando) > 0) {
            $mensagem = "⚠️ *RELATÓRIO DE VALIDADES (LOTES)* ⚠️\n_Itens vencendo nos próximos {$diasAlerta} dias_\n_(Notificação das {$horarioParaDisparar})_\n\n";
            foreach ($expirando as $item) {
                $diasRestantes = floor((strtotime($item['validade']) - strtotime($hoje)) / 86400);
                $dataBr = date('d/m/Y', strtotime($item['validade']));
                $statusTxt = ($diasRestantes < 0) ? "🔴 *VENCIDO*" : (($diasRestantes <= 30) ? "🟠 1 Mês" : (($diasRestantes <= 60) ? "🟡 2 Meses" : "🟢 3 Meses"));
                $mensagem .= "- {$item['nome_produto']}\n  Lote: {$dataBr} | Qtd: {$item['quantidade']} | {$statusTxt}\n\n";
            }

            $url = "https://api.telegram.org/bot{$botToken}/sendMessage";
            $data = ['chat_id' => $chatId, 'text' => $mensagem, 'parse_mode' => 'Markdown'];

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_exec($ch);
            curl_close($ch);
        }

        // Atualiza os registros do banco de dados dependendo do modo
        if ($modo === 'agendado') {
            $historico['enviados'][] = $horarioParaDisparar;
            $pdo->prepare("UPDATE configuracoes SET valor = ? WHERE chave = 'telegram_historico'")->execute([json_encode($historico)]);
        } else {
            $pdo->prepare("UPDATE configuracoes SET valor = ? WHERE chave = 'telegram_ultimo_envio'")->execute([time()]);
        }

        return ['status' => 'enviado', 'horario' => $horarioParaDisparar];
    }

    return ['status' => 'aguardando', 'msg' => 'Aguardando o próximo ciclo.'];
}

if (isset($_GET['cron']) || php_sapi_name() === 'cli') {
    header('Content-Type: application/json');
    $resultado = processarEnvioTelegram($pdo, $config);
    echo json_encode($resultado);
    exit;
}

// ==========================================
// API INTERNA AJAX 
// ==========================================
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json');
    $acao = $_GET['acao'] ?? '';
    $estoque = new EstoqueService($pdo);

    if ($acao === 'auto_telegram') {
        echo json_encode(processarEnvioTelegram($pdo, $config));
        exit;
    }

    if ($acao === 'testar_telegram') {
        $botToken = $_POST['telegram_token'] ?? '';
        $chatId = $_POST['telegram_chat_id'] ?? '';

        if (empty($botToken) || empty($chatId)) {
            echo json_encode(['status' => 'erro', 'msg' => 'Preencha o Token e o Chat ID!']);
            exit;
        }

        $mensagem = "✅ *TESTE DE INTEGRAÇÃO*\nSeu sistema está conseguindo enviar mensagens para o Telegram com sucesso!";
        $url = "https://api.telegram.org/bot{$botToken}/sendMessage";

        $data = ['chat_id' => $chatId, 'text' => $mensagem, 'parse_mode' => 'Markdown'];
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $result = curl_exec($ch);
        $erro_curl = curl_error($ch);
        curl_close($ch);

        if ($result === false) {
            echo json_encode(['status' => 'erro', 'msg' => 'Erro de conexão: ' . $erro_curl]);
        } else {
            $response = json_decode($result, true);
            if (isset($response['ok']) && $response['ok'] === true) {
                echo json_encode(['status' => 'sucesso', 'msg' => 'Mensagem de teste enviada para o seu Telegram!']);
            } else {
                echo json_encode(['status' => 'erro', 'msg' => 'Telegram recusou: ' . ($response['description'] ?? 'Erro desconhecido')]);
            }
        }
        exit;
    }

    if ($acao === 'buscar_codigo') {
        $codigo = $_GET['codigo'] ?? '';
        $stmt = $pdo->prepare("SELECT p.*, COALESCE((SELECT SUM(quantidade) FROM estoque_lotes WHERE nome_produto = p.nome_produto), 0) as estoque_total FROM estoque_produtos p WHERE p.codigo_barras = ?");
        $stmt->execute([$codigo]);
        $produto = $stmt->fetch(PDO::FETCH_ASSOC);
        echo json_encode($produto ? ['status' => 'encontrado', 'produto' => $produto] : ['status' => 'nao_encontrado']);
        exit;
    }

    if ($acao === 'vincular_codigo') {
        $nome = $_POST['nome_produto'] ?? '';
        $codigo = $_POST['codigo'] ?? '';

        try {
            $sucesso = $estoque->definirCodigoBarras($nome, $codigo);
            echo json_encode(['status' => $sucesso ? 'sucesso' : 'erro', 'msg' => $sucesso ? '' : 'Produto não encontrado.']);
        } catch (DomainException $e) {
            echo json_encode(['status' => 'erro', 'msg' => $e->getMessage()]);
        }
        exit;
    }

    if ($acao === 'gravar_scan_remoto') {
        $codigo = $_POST['codigo'] ?? '';
        if ($codigo) {
            file_put_contents('codigo_remoto.txt', $codigo);
            echo json_encode(['status' => 'sucesso']);
        } else {
            echo json_encode(['status' => 'erro']);
        }
        exit;
    }

    if ($acao === 'ler_scan_remoto') {
        if (file_exists('codigo_remoto.txt')) {
            $codigo = trim(file_get_contents('codigo_remoto.txt'));
            if (!empty($codigo)) {
                unlink('codigo_remoto.txt');
                echo json_encode(['status' => 'sucesso', 'codigo' => $codigo]);
                exit;
            }
        }
        echo json_encode(['status' => 'vazio']);
        exit;
    }

    if ($acao === 'salvar_codigo_barras') {
        $nome = $_POST['nome_produto'] ?? '';
        $codigo = $_POST['codigo'] ?? '';

        try {
            $sucesso = $estoque->definirCodigoBarras($nome, $codigo);
            echo json_encode(['status' => $sucesso ? 'sucesso' : 'erro', 'msg' => $sucesso ? 'Código de barras salvo com sucesso!' : 'Produto não encontrado.']);
        } catch (DomainException $e) {
            echo json_encode(['status' => 'erro', 'msg' => $e->getMessage()]);
        }
        exit;
    }

    if ($acao === 'salvar_config') {
        $pdo->prepare("UPDATE configuracoes SET valor = ? WHERE chave = 'alerta_dias'")->execute([intval($_POST['alerta_dias'] ?? 30)]);
        $pdo->prepare("UPDATE configuracoes SET valor = ? WHERE chave = 'telegram_token'")->execute([$_POST['telegram_token'] ?? '']);
        $pdo->prepare("UPDATE configuracoes SET valor = ? WHERE chave = 'telegram_chat_id'")->execute([$_POST['telegram_chat_id'] ?? '']);
        $pdo->prepare("UPDATE configuracoes SET valor = ? WHERE chave = 'telegram_horarios'")->execute([$_POST['telegram_horarios'] ?? '']);

        // NOVAS LINHAS AQUI:
        $pdo->prepare("UPDATE configuracoes SET valor = ? WHERE chave = 'telegram_modo'")->execute([$_POST['telegram_modo'] ?? 'agendado']);
        $pdo->prepare("UPDATE configuracoes SET valor = ? WHERE chave = 'telegram_intervalo'")->execute([intval($_POST['telegram_intervalo'] ?? 60)]);

        echo json_encode(['status' => 'sucesso']);
        exit;
    }

    if ($acao === 'movimentar') {
        $nome = $_POST['nome_produto'] ?? '';
        $preco = floatval($_POST['preco_venda'] ?? 0);
        $qtd_movimento = floatval(str_replace(',', '.', $_POST['quantidade'] ?? '0'));
        $operacao = $_POST['operacao'] ?? 'ajuste';
        $codigo_barras = trim($_POST['codigo_barras'] ?? '');

        try {
            $estoque->definirPrecoVenda($nome, $preco);
            if ($codigo_barras !== '') {
                $estoque->definirCodigoBarras($nome, $codigo_barras);
            }
        } catch (DomainException $e) {
            echo json_encode(['status' => 'erro', 'msg' => $e->getMessage()]);
            exit;
        }

        if ($operacao === 'entrada') {
            $estoque->entrada($nome, $qtd_movimento);
            $msg = 'Entrada registrada!';
        } elseif ($operacao === 'ajuste') {
            $estoque->ajustar($nome, $qtd_movimento);
            $msg = 'Estoque ajustado e preço atualizado!';
        } elseif ($operacao === 'saida') {
            $faltou = $estoque->baixarFifo($nome, $qtd_movimento);
            $msg = $faltou > 0 ? "Saída registrada, mas o estoque zerou antes de completar (faltaram {$faltou} un)." : 'Saída realizada!';
        } else {
            echo json_encode(['status' => 'erro', 'msg' => 'Operação inválida.']);
            exit;
        }
        echo json_encode(['status' => 'sucesso', 'msg' => $msg, 'estoque' => $estoque->estoqueTotal($nome)]);
        exit;
    }
}

// Uma linha por produto: saldo único e o último preço pago (compra mais recente).
$produtosEstoque = $pdo->query("
    SELECT p.nome_produto, p.codigo_barras, p.preco_venda,
           (SELECT c.preco FROM compras c WHERE c.produto = p.nome_produto
             ORDER BY c.data_emissao DESC, c.id DESC LIMIT 1) AS ultimo_custo,
           COALESCE((SELECT SUM(quantidade) FROM estoque_lotes WHERE nome_produto = p.nome_produto), 0) AS estoque_total
    FROM estoque_produtos p
    ORDER BY p.nome_produto ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Painel de validades (só aparece com EstoqueService::USAR_LOTES = true).
$contagem = ['vencidos' => 0, 'mes1' => 0, 'mes2' => 0, 'mes3' => 0];
if (EstoqueService::USAR_LOTES) {
    foreach ($pdo->query("SELECT validade FROM estoque_lotes WHERE quantidade > 0 AND validade <> ''")->fetchAll(PDO::FETCH_COLUMN) as $v) {
        $d = floor((strtotime($v) - strtotime(date('Y-m-d'))) / 86400);
        $faixa = $d < 0 ? 'vencidos' : ($d <= 30 ? 'mes1' : ($d <= 60 ? 'mes2' : ($d <= 90 ? 'mes3' : null)));
        if ($faixa) {
            $contagem[$faixa]++;
        }
    }
}

$qtdDuplicados = 0;
try {
    $qtdDuplicados = count((new CatalogoProdutos($pdo))->possiveisDuplicados());
} catch (Exception $e) {
}

function qtdBr($n): string
{
    $n = (float) $n;
    return floor($n) == $n ? number_format($n, 0, ',', '.') : number_format($n, 3, ',', '.');
}
?>

<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestão de Estoque</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
    <script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js"></script>
    <style>
        :root {
            --bg: #f5f7fb; --surface: #fff; --surface-2: #f3f4f6; --text: #1f2937; --muted: #6b7280;
            --border: #dbe2ea; --primary: #2563eb; --table-head: #1f2937; --table-head-text: #f9fafb;
        }
        body.dark {
            --bg: #111827; --surface: #1f2937; --surface-2: #273449; --text: #e5e7eb; --muted: #9ca3af;
            --border: #374151; --primary: #60a5fa; --table-head: #111827; --table-head-text: #e5e7eb;
        }
        body {
            font-family: system-ui, -apple-system, sans-serif;
            background: var(--bg);
            color: var(--text);
            padding: 16px;
            margin: 0;
        }

        .container {
            max-width: 1200px;
            margin: 0 auto;
            background: var(--surface);
            padding: 20px;
            border-radius: 8px;
            border: 1px solid var(--border);
        }

        .layout-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-top: 20px;
        }

        @media (max-width: 768px) {
            .layout-grid {
                grid-template-columns: 1fr;
            }
        }

        .box {
            border: 1px solid var(--border);
            padding: 16px;
            border-radius: 8px;
            background: var(--surface);
        }

        .box h3 {
            margin-top: 0;
            border-bottom: 1px solid var(--border);
            padding-bottom: 10px;
            color: var(--text);
            font-size: 1.05em;
        }

        .dashboard-validades {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 10px;
            margin-bottom: 16px;
        }

        .card-val {
            padding: 15px;
            border-radius: 8px;
            color: white;
            text-align: center;
            font-weight: bold;
        }

        .card-val h4 {
            margin: 0;
            font-size: 1em;
            opacity: 0.9;
        }

        .card-val span {
            font-size: 2em;
            display: block;
            margin-top: 5px;
        }

        .bg-vencido {
            background: #dc3545;
        }

        .bg-1mes {
            background: #e67e22;
        }

        .bg-2meses {
            background: #f1c40f;
            color: #333;
        }

        .bg-3meses {
            background: #27ae60;
        }

        #reader {
            width: 100%;
            border-radius: 8px;
            overflow: hidden;
            border: 2px solid #007bff;
            display: none;
        }

        .btn-scan {
            width: 100%;
            padding: 15px;
            background: #6f42c1;
            color: white;
            border: none;
            border-radius: 5px;
            font-size: 1.1em;
            cursor: pointer;
            font-weight: bold;
            margin-bottom: 15px;
        }

        .form-group {
            margin-bottom: 15px;
        }

        .form-group label {
            display: block;
            font-weight: 600;
            margin-bottom: 5px;
            color: var(--text);
        }

        .form-group input,
        .form-group select {
            width: 100%;
            padding: 10px;
            border: 1px solid var(--border);
            border-radius: 6px;
            box-sizing: border-box;
            font-size: 15px;
            background: var(--surface);
            color: var(--text);
        }

        .action-buttons {
            display: flex;
            gap: 10px;
            margin-top: 20px;
        }

        .btn-action {
            flex: 1;
            padding: 12px;
            color: white;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            font-weight: bold;
            font-size: 1.1em;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px;
        }

        th,
        td {
            padding: 10px;
            border-bottom: 1px solid var(--border);
            text-align: left;
            vertical-align: middle;
        }

        th {
            background: var(--table-head);
            color: var(--table-head-text);
        }
        tbody tr:hover { background: var(--surface-2); }

        .badge {
            padding: 4px 8px;
            border-radius: 12px;
            font-size: 0.8em;
            color: white;
            font-weight: bold;
        }

        .cb { display: inline-flex; flex-direction: column; align-items: flex-start; gap: 3px; white-space: nowrap; }
        .cb span {
            font-family: 'Courier New', monospace;
            font-size: 12px;
            letter-spacing: 0.05em;
            color: #333;
        }
        .qr svg, .qr img { width: 72px; height: 72px; display: block; background: #fff; border: 1px solid #d1d5db; border-radius: 4px; }
        .muted { color: var(--muted); }

        .btn-selecionar {
            background: #007bff;
            color: white;
            border: none;
            padding: 6px 12px;
            border-radius: 4px;
            cursor: pointer;
            font-weight: bold;
            transition: 0.2s;
        }

        .search-bar {
            width: 100%;
            padding: 12px;
            border: 1px solid var(--border);
            border-radius: 6px;
            font-size: 15px;
            margin-bottom: 15px;
            box-sizing: border-box;
            background: var(--surface);
            color: var(--text);
        }
        .btn-link, .btn-top { padding: 8px 12px; background: var(--surface-2); color: var(--text); border:1px solid var(--border); text-decoration:none; border-radius:6px; font-weight:600; }
        .btn-link:hover, .btn-top:hover { background: var(--border); }
        .page-head { display:flex; justify-content:space-between; align-items:center; gap:12px; margin-bottom: 16px; flex-wrap:wrap; }
        .page-actions { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
        details input, details select, details button { font: inherit; }
        details input, details select { background: var(--surface); color: var(--text); border: 1px solid var(--border); border-radius: 4px; }
        details label { color: var(--text); }

    </style>
</head>

<body>

    <div class="container">
        <div class="page-head">
            <h2 style="margin:0;">Estoque</h2>
            <div class="page-actions">
                <button type="button" class="btn-top" id="btnTemaEstoque" onclick="alternarTema()">Tema escuro</button>
                <a class="btn-link" href="produtos_duplicados.php">Duplicados<?= $qtdDuplicados ? " ($qtdDuplicados)" : '' ?></a>
                <a class="btn-link" href="vendas.php">Vendas</a>
                <a class="btn-link" href="relatorio_produtos.php" target="_blank">Relatório</a>
                <a class="btn-link" href="api_chaves.php">API / Chaves</a>
                <a class="btn-link" href="index.php">Voltar</a>
            </div>
        </div>

<?php if (EstoqueService::USAR_LOTES): /* validades e alertas do Telegram dependem dos lotes */ ?>
        <div class="dashboard-validades">
            <div class="card-val bg-vencido">
                <h4>Lotes Vencidos</h4><span><?= $contagem['vencidos'] ?></span>
            </div>
            <div class="card-val bg-1mes">
                <h4>Venc. 1 Mês</h4><span><?= $contagem['mes1'] ?></span>
            </div>
            <div class="card-val bg-2meses">
                <h4>Venc. 2 Meses</h4><span><?= $contagem['mes2'] ?></span>
            </div>
            <div class="card-val bg-3meses">
                <h4>Venc. 3 Meses</h4><span><?= $contagem['mes3'] ?></span>
            </div>
        </div>

        <details style="background: var(--surface-2); padding: 15px; border-radius: 8px; margin-bottom: 20px; cursor: pointer; border:1px solid var(--border);">
    <summary style="font-weight: 600; color: var(--text);">Configurar Telegram e prazos</summary>

    <div style="margin-top: 15px; display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 15px; cursor: default;">
        <div><label>Antecedência (Dias)</label><input type="number" id="cfgDias" value="<?= htmlspecialchars($config['alerta_dias'] ?? '30') ?>"></div>
        <div><label>Bot Token</label><input type="text" id="cfgToken" value="<?= htmlspecialchars($config['telegram_token'] ?? '') ?>"></div>
        <div><label>Seu Chat ID</label><input type="text" id="cfgChat" value="<?= htmlspecialchars($config['telegram_chat_id'] ?? '') ?>"></div>
        
        <div style="grid-column: span 3; display: grid; grid-template-columns: 1fr 2fr; gap: 15px; align-items: start;">
            <div style="background: var(--surface); padding: 15px; border-radius: 6px; border: 1px solid var(--border);">
                <label style="font-weight:600; color:var(--text); display:block; margin-bottom:10px;">Modo de envio</label>
                <select id="cfgModo" onchange="alternarModoEnvio()" style="width:100%; padding:10px; border:1px solid var(--border); border-radius:4px; margin-bottom: 15px; background:var(--surface); color:var(--text);">
                    <option value="agendado" <?= ($config['telegram_modo'] ?? 'agendado') == 'agendado' ? 'selected' : '' ?>>Horários específicos</option>
                    <option value="intervalo" <?= ($config['telegram_modo'] ?? '') == 'intervalo' ? 'selected' : '' ?>>A cada X tempo</option>
                </select>

                <div id="painelIntervalo" style="display: <?= ($config['telegram_modo'] ?? '') == 'intervalo' ? 'block' : 'none' ?>;">
                    <label>A cada quantos minutos?</label>
                    <input type="number" id="cfgIntervalo" value="<?= htmlspecialchars($config['telegram_intervalo'] ?? '60') ?>" min="1" style="width:100%; padding:10px; border:1px solid #ccc; border-radius:4px;">
                    <small style="color: #666;">Ex: 10 = Dez minutos, 120 = Duas Horas</small>
                </div>
            </div>

            <div id="painelHorarios" style="background: var(--surface); padding: 15px; border-radius: 6px; border: 1px solid var(--border); display: <?= ($config['telegram_modo'] ?? 'agendado') == 'agendado' ? 'block' : 'none' ?>;">
                <label style="font-weight:600; color:var(--text); display:block; margin-bottom:10px;">Horários agendados</label>
                <div style="display: flex; gap: 10px; margin-bottom: 10px; flex-wrap:wrap;">
                    <input type="time" id="novoHorario" style="padding: 8px; border: 1px solid var(--border); border-radius: 4px; width: auto; font-size: 15px; background:var(--surface); color:var(--text);">
                    <button onclick="adicionarHorario()" type="button" style="padding: 8px 15px; background: #2563eb; color: white; border: none; border-radius: 4px; font-weight: 600; cursor: pointer;">Adicionar hora</button>
                </div>
                <div id="listaHorarios" style="display:flex; flex-wrap: wrap; gap: 8px; min-height: 32px; align-items: center; padding: 10px; background: var(--surface-2); border-radius: 4px; border: 1px dashed var(--border);">
                </div>
                <input type="hidden" id="cfgHorarios" value="<?= htmlspecialchars($config['telegram_horarios'] ?? '08:00') ?>">
            </div>
        </div>

        <div style="grid-column: span 3; text-align: right; display: flex; justify-content: flex-end; gap: 10px; margin-top: 10px;">
            <button onclick="testarTelegram(this)" style="padding: 10px 20px; background: #17a2b8; color: white; border: none; border-radius: 5px; font-weight: bold; cursor: pointer;"><i class="fas fa-paper-plane"></i> Testar Envio Agora</button>
            <button onclick="salvarConfiguracoes()" style="padding: 10px 20px; background: #28a745; color: white; border: none; border-radius: 5px; font-weight: bold; cursor: pointer;"><i class="fas fa-save"></i> Salvar Tudo</button>
        </div>
    </div>
</details>
<?php endif; ?>

        <div class="layout-grid">
            <div class="box">
                <h3><i class="fas fa-barcode"></i> Buscar / Escanear</h3>
                <div style="display:flex; gap:10px; margin-bottom: 15px;">
                    <button class="btn-scan" id="btnStartScan" onclick="iniciarScanner()" style="margin-bottom:0;"><i class="fas fa-camera"></i> Câmera</button>
                    <a href="scan_celular.php" target="_blank" style="flex:1; padding: 15px; background: #28a745; color: white; text-decoration: none; border-radius: 5px; text-align: center; font-weight: bold; font-size: 1.1em;"><i class="fas fa-mobile-alt"></i> Celular</a>
                </div>
                <div id="reader"></div>
                <div style="margin-top: 15px; display:flex; gap:10px;">
                    <input type="text" id="codigoManual" placeholder="EAN ou Código"
                        style="flex:1; padding:10px; border:1px solid #ccc; border-radius:5px;">
                    <button onclick="processarCodigo(document.getElementById('codigoManual').value)"
                        style="padding:10px 15px; background:#007bff; color:white; border:none; border-radius:5px; cursor:pointer;"><i
                            class="fas fa-search"></i></button>
                </div>

                <div id="divVincular"
                    style="display:none; margin-top:20px; padding:15px; background:#fff3cd; border:1px solid #ffeeba; border-radius:5px;">
                    <h4 style="margin-top:0; color:#856404;">Código Desconhecido</h4>
                    <p>O código <b id="lblNovoCodigo"></b> pertence a qual produto?</p>
                    <select id="selectVincularProduto" style="width:100%; padding:8px; margin-bottom:10px;">
                        <option value="">-- Selecione --</option>
                        <?php
                        $nomesDistintos = $pdo->query("SELECT nome_produto FROM estoque_produtos ORDER BY nome_produto")->fetchAll();
                        foreach ($nomesDistintos as $p): ?>
                                <option value="<?= htmlspecialchars($p['nome_produto']) ?>">
                                    <?= htmlspecialchars($p['nome_produto']) ?>
                                </option>
                        <?php endforeach; ?>
                    </select>
                    <button onclick="vincularCodigo()"
                        style="width:100%; padding:10px; background:#28a745; color:white; border:none; border-radius:5px; font-weight:bold;">Vincular</button>
                </div>
            </div>

            <div class="box" id="boxAcoes" style="opacity: 0.5; pointer-events: none;">
                <h3><i class="fas fa-edit"></i> Movimentar Estoque</h3>
                <div class="form-group">
                    <input type="text" id="prodNome" readonly
                        style="background:#e9ecef; font-weight:bold; width:100%; padding:10px; border:none; outline:none;">
                </div>

                <div class="form-group">
                    <label>Código (QR)</label>
                    <div style="display:flex; gap:10px;">
                        <input type="text" id="prodCodigoBarras" placeholder="Escanear ou digitar EAN" style="border: 2px solid #007bff; flex:1;">
                        <button onclick="salvarApenasCodigo()" style="background:#007bff; color:white; border:none; padding:10px; border-radius:5px; cursor:pointer;" title="Salvar apenas o código"><i class="fas fa-save"></i></button>
                    </div>
                </div>
                </div>

                <div class="layout-grid" style="margin-top:0; gap:10px; grid-template-columns: 1fr 1fr;">
                    <div class="form-group"><label>Preço Venda</label><input type="number" id="prodPreco" step="0.01">
                    </div>
                    <div class="form-group"><label>Estoque atual</label><input type="number" id="prodEstoque"
                            readonly style="background:#e9ecef; text-align:center; font-weight:bold;"></div>
                </div>

                <div class="form-group"><label>Quantidade</label><input type="number" id="prodQtdMovimento"
                        value="1" min="0" step="any" style="text-align:center; font-weight:bold;"></div>

                <div class="action-buttons">
                    <button class="btn-action" style="background:#28a745;" onclick="movimentarEstoque('entrada')"><i
                            class="fas fa-plus"></i> ENTRADA</button>
                    <button class="btn-action" style="background:#dc3545;" onclick="movimentarEstoque('saida')"><i
                            class="fas fa-minus"></i> BAIXAR (Venda)</button>
                </div>

                <button onclick="movimentarEstoque('ajuste')"
                    style="width:100%; margin-top:15px; padding:10px; background:#ffc107; border:none; border-radius:5px; cursor:pointer; font-weight:bold;"><i
                        class="fas fa-save"></i> Ajustar: o estoque passa a ser a quantidade informada</button>
            </div>
        </div>

        <div style="margin-top: 40px; background: #fff; padding: 20px; border-radius: 8px; border: 1px solid #ddd;">
            <input type="text" id="filtroNome" class="search-bar" oninput="salvarEFiltrar()"
                placeholder="🔍 Pesquisar produto (filtra ao digitar)...">
            <div style="overflow-x: auto;">
                <table id="tabelaEstoque">
                    <thead>
                        <tr>
                            <th>QR Code</th>
                            <th>Produto</th>
                            <th style="text-align:right;">Estoque</th>
                            <th style="text-align:right;">Último custo</th>
                            <th style="text-align:right;">Preço Venda</th>
                            <th style="text-align:center;">Ação</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($produtosEstoque as $p):
                            $qtd = (float) $p['estoque_total'];
                            $corQtd = $qtd < 0 ? '#dc3545' : ($qtd == 0 ? '#999' : '#000');
                            $dadosJs = htmlspecialchars(json_encode([
                                $p['nome_produto'], $p['preco_venda'], $qtd, $p['codigo_barras'] ?? '',
                            ], JSON_UNESCAPED_UNICODE), ENT_QUOTES);
                            ?>
                            <tr data-busca="<?= htmlspecialchars(mb_strtolower($p['nome_produto'] . ' ' . ($p['codigo_barras'] ?? '')), ENT_QUOTES, 'UTF-8') ?>">
                                <td><?php if (!empty($p['codigo_barras'])): ?><span class="cb"><span class="qr" data-qr="<?= htmlspecialchars($p['codigo_barras']) ?>"></span><span><?= htmlspecialchars($p['codigo_barras']) ?></span></span><?php else: ?><span style="color:#ccc;">--</span><?php endif; ?></td>
                                <td class="td-nome" style="font-weight: 500;"><?= htmlspecialchars($p['nome_produto']) ?></td>
                                <td style="text-align:right; font-weight:bold; color:<?= $corQtd ?>;"><?= qtdBr($qtd) ?></td>
                                <td style="text-align:right;"><?= $p['ultimo_custo'] !== null ? 'R$ ' . number_format($p['ultimo_custo'], 2, ',', '.') : '-' ?></td>
                                <td style="text-align:right;">R$ <?= number_format((float) $p['preco_venda'], 2, ',', '.') ?></td>
                                <td style="text-align:center;">
                                    <button class="btn-selecionar" onclick="selecionarProduto(...JSON.parse(this.dataset.p))"
                                        data-p="<?= $dadosJs ?>"><i class="fas fa-edit"></i></button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <audio id="beepSound" src="https://www.soundjay.com/buttons/sounds/beep-07a.mp3" preload="auto"></audio>

    <script>
        function aplicarTema(tema) {
            const dark = tema === 'dark';
            document.body.classList.toggle('dark', dark);
            const btn = document.getElementById('btnTemaEstoque');
            if (btn) btn.textContent = dark ? 'Tema claro' : 'Tema escuro';
        }
        function alternarTema() {
            const novo = document.body.classList.contains('dark') ? 'light' : 'dark';
            localStorage.setItem('temaMercado', novo);
            aplicarTema(novo);
        }
        aplicarTema(localStorage.getItem('temaMercado') || 'dark');

        function renderizarQrCodes() {
            if (typeof qrcode !== 'function') return;
            document.querySelectorAll('.qr[data-qr]').forEach(el => {
                if (el.dataset.rendered === '1') return;
                const valor = el.dataset.qr || '';
                if (!valor) return;
                try {
                    const qr = qrcode(0, 'M');
                    qr.addData(valor);
                    qr.make();
                    el.innerHTML = qr.createSvgTag({ cellSize: 3, margin: 0, scalable: true });
                    const svg = el.querySelector('svg');
                    if (svg) {
                        svg.setAttribute('role', 'img');
                        svg.setAttribute('aria-label', 'QR Code ' + valor);
                    }
                    el.dataset.rendered = '1';
                } catch (e) {
                    el.textContent = valor;
                }
            });
        }
        renderizarQrCodes();

        function renderizarHorarios() {
            var container = document.getElementById('listaHorarios');
            var input = document.getElementById('cfgHorarios');
            container.innerHTML = '';
            var horarios = input.value.split(',').map(function (h) { return h.trim(); }).filter(function (h) { return h !== ''; });

            if (horarios.length === 0) {
                container.innerHTML = '<span style="color:#888; font-size:14px;">Nenhum horário agendado.</span>';
                return;
            }

            horarios.forEach(function (h, index) {
                var badge = document.createElement('span');
                badge.className = 'badge';
                badge.style.background = '#6f42c1';
                badge.style.fontSize = '14px';
                badge.style.display = 'inline-flex';
                badge.style.alignItems = 'center';
                badge.style.gap = '8px';
                badge.style.padding = '8px 12px';
                badge.style.margin = '2px';
                badge.innerHTML = '<i class="far fa-clock"></i> ' + h + ' <i class="fas fa-times" style="cursor:pointer; color:#ffb3b3;" onclick="removerHorario(' + index + ')" title="Remover Horário"></i>';
                container.appendChild(badge);
            });
        }

        function adicionarHorario() {
            let val = document.getElementById('novoHorario').value;
            if (!val) { alert('Selecione uma hora primeiro no campo!'); return; }
            let input = document.getElementById('cfgHorarios');
            let horarios = input.value.split(',').map(h => h.trim()).filter(h => h);

            if (!horarios.includes(val)) {
                horarios.push(val);
                horarios.sort();
                input.value = horarios.join(',');
                renderizarHorarios();
                document.getElementById('novoHorario').value = '';
            } else {
                alert('Este horário já está na lista!');
            }
        }

        function removerHorario(index) {
            let input = document.getElementById('cfgHorarios');
            let horarios = input.value.split(',').map(h => h.trim()).filter(h => h);
            horarios.splice(index, 1);
            input.value = horarios.join(',');
            renderizarHorarios();
        }

        window.addEventListener('load', function () {
            renderizarHorarios();
            fetch('gestao_estoque.php?ajax=1&acao=auto_telegram').catch(e => console.error(e));
        });

       // NOVA FUNÇÃO para trocar o que aparece na tela
function alternarModoEnvio() {
    var modo = document.getElementById('cfgModo').value;
    if (modo === 'agendado') {
        document.getElementById('painelHorarios').style.display = 'block';
        document.getElementById('painelIntervalo').style.display = 'none';
    } else {
        document.getElementById('painelHorarios').style.display = 'none';
        document.getElementById('painelIntervalo').style.display = 'block';
    }
}

// ATUALIZE sua função salvarConfiguracoes por esta:
function salvarConfiguracoes() {
    const fd = new FormData();
    fd.append('alerta_dias', document.getElementById('cfgDias').value);
    fd.append('telegram_token', document.getElementById('cfgToken').value);
    fd.append('telegram_chat_id', document.getElementById('cfgChat').value);
    fd.append('telegram_horarios', document.getElementById('cfgHorarios').value);
    
    // Novas variáveis
    fd.append('telegram_modo', document.getElementById('cfgModo').value);
    fd.append('telegram_intervalo', document.getElementById('cfgIntervalo').value);

    fetch('gestao_estoque.php?ajax=1&acao=salvar_config', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(d => { 
            if (d.status === 'sucesso') { 
                alert('Configurações salvas!'); 
                location.reload(); 
            } 
        });
}

        function normalizarTextoFiltro(texto) {
            return String(texto)
                .normalize('NFD')
                .replace(/[\u0300-\u036f]/g, '')
                .toLowerCase()
                .trim();
        }

        function filtrarTabela() {
            const filtro = normalizarTextoFiltro(document.getElementById("filtroNome").value);
            document.querySelectorAll("#tabelaEstoque tbody tr[data-busca]").forEach(tr => {
                const textoLinha = normalizarTextoFiltro(tr.dataset.busca);
                tr.style.display = filtro === '' || textoLinha.includes(filtro) ? "" : "none";
            });
        }

        function selecionarProduto(nome, preco, estoque_total, codigo_barras) {
            window.scrollTo({ top: 0, behavior: 'smooth' });
            document.getElementById('boxAcoes').style.opacity = '1';
            document.getElementById('boxAcoes').style.pointerEvents = 'auto';
            document.getElementById('prodNome').value = nome;
            document.getElementById('prodPreco').value = preco;
            document.getElementById('prodEstoque').value = estoque_total;
            document.getElementById('prodQtdMovimento').value = 1;
            document.getElementById('prodCodigoBarras').value = codigo_barras || '';
        }
        function movimentarEstoque(operacao) {
            const nome = document.getElementById('prodNome').value;
            if (!nome) return;

            const fd = new FormData();
            fd.append('nome_produto', nome);
            fd.append('preco_venda', document.getElementById('prodPreco').value);
            fd.append('quantidade', document.getElementById('prodQtdMovimento').value);
            fd.append('codigo_barras', document.getElementById('prodCodigoBarras').value);
            fd.append('operacao', operacao);

            fetch('gestao_estoque.php?ajax=1&acao=movimentar', { method: 'POST', body: fd })
                .then(res => res.json())
                .then(data => {
                    if (data.status === 'sucesso') {
                        alert(data.msg);
                        window.location.reload();
                    } else alert(data.msg);
                });
        }

        function salvarApenasCodigo() {
            const nome = document.getElementById('prodNome').value;
            const codigo = document.getElementById('prodCodigoBarras').value;
            if (!nome) return;

            const fd = new FormData();
            fd.append('nome_produto', nome);
            fd.append('codigo', codigo);

            fetch('gestao_estoque.php?ajax=1&acao=salvar_codigo_barras', { method: 'POST', body: fd })
                .then(res => res.json())
                .then(data => {
                    alert(data.msg);
                    if (data.status === 'sucesso') {
                        window.location.reload();
                    }
                });
        }

        let html5QrcodeScanner = null;
        function iniciarScanner() {
            document.getElementById('reader').style.display = 'block';
            document.getElementById('btnStartScan').style.display = 'none';
            html5QrcodeScanner = new Html5Qrcode("reader");
            html5QrcodeScanner.start(
                { facingMode: "environment" }, { fps: 10, qrbox: { width: 250, height: 100 } },
                (decodedText) => {
                    document.getElementById('beepSound').play();
                    html5QrcodeScanner.stop().then(() => {
                        document.getElementById('reader').style.display = 'none';
                        document.getElementById('btnStartScan').style.display = 'block';
                        processarCodigo(decodedText);
                    });
                }, (error) => { }
            );
        }

        function processarCodigo(codigo) {
            if (!codigo) return;
            document.getElementById('codigoManual').value = codigo;
            fetch(`gestao_estoque.php?ajax=1&acao=buscar_codigo&codigo=${codigo}`)
                .then(res => res.json())
                .then(data => {
                    if (data.status === 'encontrado') {
                        document.getElementById('divVincular').style.display = 'none';
                        selecionarProduto(data.produto.nome_produto, data.produto.preco_venda, data.produto.estoque_total, data.produto.codigo_barras);
                    } else {
                        document.getElementById('boxAcoes').style.opacity = '0.5';
                        document.getElementById('boxAcoes').style.pointerEvents = 'none';
                        document.getElementById('lblNovoCodigo').innerText = codigo;
                        document.getElementById('divVincular').style.display = 'block';
                    }
                });
        }

        function vincularCodigo() {
            const codigo = document.getElementById('lblNovoCodigo').innerText;
            const nomeProduto = document.getElementById('selectVincularProduto').value;
            if (!nomeProduto) { alert('Selecione um produto!'); return; }

            const fd = new FormData();
            fd.append('nome_produto', nomeProduto); fd.append('codigo', codigo);
            fetch('gestao_estoque.php?ajax=1&acao=vincular_codigo', { method: 'POST', body: fd })
                .then(res => res.json())
                .then(data => {
                    if (data.status !== 'sucesso') { alert(data.msg || 'Não foi possível vincular.'); return; }
                    alert('Código vinculado com sucesso!');
                    document.getElementById('divVincular').style.display = 'none';
                    processarCodigo(codigo);
                });
        }

        function testarTelegram(btn) {
            const token = document.getElementById('cfgToken').value.trim();
            const chat = document.getElementById('cfgChat').value.trim();

            if (!token || !chat) {
                alert("⚠️ Preencha o Token e o Chat ID primeiro antes de testar!");
                return;
            }

            let textoOriginal = "Testar Envio Agora";
            if (btn) {
                textoOriginal = btn.innerHTML;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Enviando...';
                btn.disabled = true;
            }

            const fd = new FormData();
            fd.append('telegram_token', token);
            fd.append('telegram_chat_id', chat);

            fetch('gestao_estoque.php?ajax=1&acao=testar_telegram', { method: 'POST', body: fd })
                .then(res => res.json())
                .then(data => {
                    if (btn) { btn.innerHTML = textoOriginal; btn.disabled = false; }
                    if (data.status === 'sucesso') alert('✅ ' + data.msg);
                    else alert('❌ ERRO: ' + data.msg);
                })
                .catch(e => {
                    if (btn) { btn.innerHTML = textoOriginal; btn.disabled = false; }
                    alert('❌ Erro inesperado na requisição.');
                });
        }

        setInterval(function() {
        // Gera um número único baseado no tempo atual para evitar que o navegador use o Cache
        let antiCache = new Date().getTime();
        
        fetch('gestao_estoque.php?ajax=1&acao=auto_telegram&_=' + antiCache)
            .then(res => res.json())
            .then(data => {
                if(data.status === 'enviado') {
                    console.log("Notificação automática enviada às: " + data.horario);
                }
            })
            .catch(e => console.error(e));
        }, 60000);

        setInterval(function() {
            let antiCache = new Date().getTime();
            fetch('gestao_estoque.php?ajax=1&acao=ler_scan_remoto&_=' + antiCache)
                .then(res => res.json())
                .then(data => {
                    if(data.status === 'sucesso' && data.codigo) {
                        document.getElementById('beepSound').play();
                        processarCodigo(data.codigo);
                    }
                })
                .catch(e => {});
        }, 1500);

       
    // 1. Função que salva o texto digitado e depois chama a sua função original
    function salvarEFiltrar() {
        // Pega o valor do input
        const valorDigitado = document.getElementById('filtroNome').value;
        
        // Salva o valor na memória do navegador
        localStorage.setItem('filtroProdutoMemoria', valorDigitado);
        
        // Chama a sua função original que filtra a tabela
        filtrarTabela(); 
    }

    // 2. Quando a página carregar, verifica se tem algo salvo
    window.addEventListener('DOMContentLoaded', (event) => {
        const inputFiltro = document.getElementById('filtroNome');
        const valorSalvo = localStorage.getItem('filtroProdutoMemoria');

        // Se existir um valor salvo, coloca ele de volta no input
        if (valorSalvo) {
            inputFiltro.value = valorSalvo;
            
            // Opcional: Já chama a função para a tabela iniciar filtrada
            filtrarTabela(); 
        }
    });

    // Sua função original permanece a mesma (exemplo):
    // function filtrarTabela() { ... }

    </script>
</body>

</html>