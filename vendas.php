<?php
// vendas.php
require_once __DIR__ . '/api/bootstrap.php';
require_once __DIR__ . '/nfe/LancamentosMei.php';

use Api\Services\VendaService;

error_reporting(E_ALL);
ini_set('display_errors', 1);
date_default_timezone_set('America/Sao_Paulo');

try {
    $pdo = new PDO("sqlite:meus_precos.db");
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Cria a tabela de vendas se não existir
    $pdo->exec("CREATE TABLE IF NOT EXISTS vendas (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        nome_produto TEXT NOT NULL,
        quantidade REAL NOT NULL,
        preco_unitario REAL NOT NULL,
        valor_total REAL NOT NULL,
        valor_recebido REAL DEFAULT 0,
        troco REAL DEFAULT 0,
        data_venda DATETIME DEFAULT CURRENT_TIMESTAMP,
        fechado INTEGER DEFAULT 0
    )");
} catch (PDOException $e) {
    die("Erro de conexão com o banco de dados: " . $e->getMessage());
}

// Lógica AJAX
// Ensure 'valor_recebido' and 'troco' columns exist (for older DB versions)
$cols = $pdo->query("PRAGMA table_info(vendas)")->fetchAll(PDO::FETCH_COLUMN, 1);
if (!in_array('valor_recebido', $cols)) {
    $pdo->exec('ALTER TABLE vendas ADD COLUMN valor_recebido REAL DEFAULT 0');
}
if (!in_array('troco', $cols)) {
    $pdo->exec('ALTER TABLE vendas ADD COLUMN troco REAL DEFAULT 0');
}
// Formas de pagamento (cadastradas em Lançamentos MEI); também cria a coluna vendas.forma_pagamento
$formasPagamento = (new LancamentosMei($pdo))->formasPagamento(true);
$ajax = $_GET['ajax'] ?? 0;
if ($ajax) {
    header('Content-Type: application/json');
    $acao = $_GET['acao'] ?? '';
    $vendaService = new VendaService($pdo);

    if ($acao === 'buscar_produto') {
        $termo = $_GET['q'] ?? '';
        $stmt = $pdo->prepare("
            SELECT p.nome_produto, p.preco_venda, p.codigo_barras,
                   COALESCE((SELECT SUM(quantidade) FROM estoque_lotes WHERE nome_produto = p.nome_produto), 0) as estoque_total
            FROM estoque_produtos p
            WHERE p.codigo_barras = :q OR p.nome_produto LIKE :like_q
            LIMIT 15
        ");
        $stmt->execute([
            ':q' => $termo,
            ':like_q' => "%$termo%"
        ]);
        $res = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode($res);
        exit;
    }

    if ($acao === 'buscar_codigo') {
        $codigo = $_GET['codigo'] ?? '';
        $colunasBusca = 'p.nome_produto, p.preco_venda, COALESCE((SELECT SUM(quantidade) FROM estoque_lotes WHERE nome_produto = p.nome_produto), 0) as estoque_total';
        // QR/código lido: código de barras; senão o nome do produto (QR de produto sem código leva o nome)
        $codigo = trim((string) $codigo);
        $prod = false;
        foreach ([
            'SELECT %s FROM estoque_produtos p WHERE p.codigo_barras = ? LIMIT 1',
            'SELECT %s FROM estoque_produtos p WHERE p.nome_produto = ? LIMIT 1',
            'SELECT %s FROM estoque_produtos p WHERE upper(trim(p.nome_produto)) = upper(?) LIMIT 1',
        ] as $sqlBusca) {
            if ($codigo === '') break;
            $stmt = $pdo->prepare(sprintf($sqlBusca, $colunasBusca));
            $stmt->execute([$codigo]);
            if ($prod = $stmt->fetch(PDO::FETCH_ASSOC)) break;
        }
        if (!$prod && $codigo !== '') {
            // nome antigo de produto renomeado/juntado
            try {
                require_once __DIR__ . '/nfe/CatalogoProdutos.php';
                $stmt = $pdo->prepare('SELECT ' . $colunasBusca . ' FROM produtos_nomes_alternativos a JOIN estoque_produtos p ON p.id = a.produto_id WHERE a.nome_normalizado = ? LIMIT 1');
                $stmt->execute([CatalogoProdutos::normalizar($codigo)]);
                $prod = $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {
                $prod = false;
            }
        }
        if ($prod) {
            echo json_encode(['status' => 'sucesso', 'produto' => $prod]);
        } else {
            echo json_encode(['status' => 'erro', 'msg' => 'Produto não encontrado para este código!']);
        }
        exit;
    }

    if ($acao === 'finalizar_venda') {
        $input = file_get_contents('php://input');
        $dados = json_decode($input, true);
        if (empty($dados) && isset($_POST['payload'])) {
            $dados = json_decode($_POST['payload'], true);
        }
        $itens = $dados['itens'] ?? [];

        if (empty($itens)) {
            echo json_encode(['status' => 'erro', 'msg' => 'Carrinho vazio!']);
            exit;
        }

        try {
            // Grava a venda e baixa o estoque em FIFO numa transação (api/src/Services/VendaService.php)
            $itensVenda = array_map(fn($item) => [
                'nome_produto' => $item['nome_produto'],
                'quantidade' => floatval($item['quantidade']),
                'preco_unitario' => floatval($item['preco_venda']),
            ], $itens);
            $forma = trim((string) ($dados['forma_pagamento'] ?? ''));
            if ($forma === '' && $formasPagamento) {
                echo json_encode(['status' => 'erro', 'msg' => 'Escolha a forma de pagamento!']);
                exit;
            }
            $vendaService->registrar($itensVenda, floatval($dados['valor_recebido'] ?? 0), $forma !== '' ? $forma : null);

            echo json_encode(['status' => 'sucesso', 'msg' => 'Venda finalizada e estoque atualizado!']);
        } catch (Exception $ex) {
            echo json_encode(['status' => 'erro', 'msg' => 'Erro ao processar venda: ' . $ex->getMessage()]);
        }
        exit;
    }

    if ($acao === 'estornar_venda') {
        $id = intval($_POST['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['status' => 'erro', 'msg' => 'ID inválido!']);
            exit;
        }

        try {
            // Devolve o estoque e apaga a venda numa transação
            if ($vendaService->estornar($id)) {
                echo json_encode(['status' => 'sucesso', 'msg' => 'Venda estornada e estoque devolvido com sucesso!']);
            } else {
                echo json_encode(['status' => 'erro', 'msg' => 'Venda não encontrada!']);
            }
        } catch (Exception $ex) {
            echo json_encode(['status' => 'erro', 'msg' => 'Erro ao estornar: ' . $ex->getMessage()]);
        }
        exit;
    }

    if ($acao === 'fechar_caixa') {
    $data = $_POST['data'] ?? date('Y-m-d');
    try {
        // Marca as vendas do dia como fechadas e recupera as vendas fechadas do dia
        $vendasDia = array_map(function ($v) {
            unset($v['fechado']);
            return $v;
        }, $vendaService->fecharCaixa($data)['vendas']);

        echo json_encode([
            'status' => 'sucesso',
            'msg' => 'Caixa fechado e conciliado com sucesso!',
            'vendas' => $vendasDia
        ]);
    } catch (Exception $ex) {
        echo json_encode(['status' => 'erro', 'msg' => 'Erro ao fechar caixa: ' . $ex->getMessage()]);
    }
    exit;
}
    
    
    echo json_encode(['status' => 'erro', 'msg' => 'Ação não reconhecida!']);
    exit;
}

// Carrega dados iniciais da página HTML
$dataFiltro = $_GET['data'] ?? date('Y-m-d');
$modoCaixa = $_GET['modo'] ?? 'aberto'; // 'aberto' ou 'fechado'

$filtroFechado = ($modoCaixa === 'fechado') ? 1 : 0;

$stmtStats = $pdo->prepare("
    SELECT SUM(valor_total) as total_valor, SUM(quantidade) as total_itens, COUNT(DISTINCT id) as total_vendas
    FROM vendas
    WHERE date(data_venda) = :data AND fechado = :fechado
");
$stmtStats->execute([':data' => $dataFiltro, ':fechado' => $filtroFechado]);
$stats = $stmtStats->fetch(PDO::FETCH_ASSOC);

$totalValor = $stats['total_valor'] ?? 0.00;
$totalItens = $stats['total_itens'] ?? 0;
$totalVendas = $stats['total_vendas'] ?? 0;

// Total do caixa por forma de pagamento
$stmtFormas = $pdo->prepare("
    SELECT COALESCE(NULLIF(forma_pagamento, ''), 'Não informada') AS forma, SUM(valor_total) AS total
    FROM vendas
    WHERE date(data_venda) = :data AND fechado = :fechado
    GROUP BY 1 ORDER BY 2 DESC
");
$stmtFormas->execute([':data' => $dataFiltro, ':fechado' => $filtroFechado]);
$totaisPorForma = $stmtFormas->fetchAll(PDO::FETCH_ASSOC);

// Produtos vendidos agrupados
$stmtAgrupado = $pdo->prepare("
    SELECT nome_produto, SUM(quantidade) as total_qtd, preco_unitario, SUM(valor_total) as total_valor
    FROM vendas
    WHERE date(data_venda) = :data AND fechado = :fechado
    GROUP BY nome_produto, preco_unitario
    ORDER BY total_valor DESC
");
$stmtAgrupado->execute([':data' => $dataFiltro, ':fechado' => $filtroFechado]);
$vendasAgrupadas = $stmtAgrupado->fetchAll(PDO::FETCH_ASSOC);

// Detalhes individuais
$stmtDetalhes = $pdo->prepare("
    SELECT id, nome_produto, quantidade, preco_unitario, valor_total, strftime('%H:%M:%S', data_venda, 'localtime') as hora
    FROM vendas
    WHERE date(data_venda) = :data AND fechado = :fechado
    ORDER BY id DESC
");
$stmtDetalhes->execute([':data' => $dataFiltro, ':fechado' => $filtroFechado]);
$vendasDetalhes = $stmtDetalhes->fetchAll(PDO::FETCH_ASSOC);

// Lista de todos os produtos do estoque para pesquisa manual rápida
$stmtProdutosTodos = $pdo->query("SELECT nome_produto, preco_venda, codigo_barras FROM estoque_produtos ORDER BY nome_produto ASC");
$todosProdutos = $stmtProdutosTodos->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PDV & Acerto de Caixa</title>
    
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Outfit:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>

    <style>
        :root {
            --primary: #4f46e5;
            --primary-hover: #4338ca;
            --success: #10b981;
            --success-hover: #059669;
            --warning: #f59e0b;
            --danger: #ef4444;
            --danger-hover: #dc2626;
            --dark: #1e293b;
            --light: #f8fafc;
            --border: #e2e8f0;
            --shadow: 0 4px 6px -1px rgb(0 0 0 / 0.1), 0 2px 4px -2px rgb(0 0 0 / 0.1);
        }

        body {
            font-family: 'Inter', sans-serif;
            background-color: #f1f5f9;
            color: #334155;
            margin: 0;
            padding: 0;
        }

        h1, h2, h3, h4, h5 {
            font-family: 'Outfit', sans-serif;
            color: #0f172a;
        }

        .header {
            background-color: var(--dark);
            color: white;
            padding: 15px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: var(--shadow);
        }

        .header h1 {
            color: white;
            margin: 0;
            font-size: 1.5rem;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .header-nav {
            display: flex;
            gap: 15px;
        }

        .btn-nav {
            background-color: rgba(255, 255, 255, 0.1);
            color: white;
            text-decoration: none;
            padding: 8px 16px;
            border-radius: 6px;
            font-weight: 500;
            font-size: 0.9rem;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .btn-nav:hover {
            background-color: rgba(255, 255, 255, 0.2);
            transform: translateY(-1px);
        }

        .container {
            max-width: 1400px;
            margin: 30px auto;
            padding: 0 20px;
            box-sizing: border-box;
        }

        .grid-pdv {
            display: grid;
            grid-template-columns: 1.2fr 0.8fr;
            gap: 30px;
        }

        @media (max-width: 1024px) {
            .grid-pdv {
                grid-template-columns: 1fr;
            }
        }

        .card {
            background: white;
            border-radius: 12px;
            padding: 24px;
            box-shadow: var(--shadow);
            border: 1px solid var(--border);
            margin-bottom: 25px;
            position: relative;
        }

        .card h3 {
            margin-top: 0;
            margin-bottom: 20px;
            border-bottom: 2px solid var(--light);
            padding-bottom: 12px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        /* Inputs & Search Autocomplete */
        .form-row {
            display: grid;
            grid-template-columns: 1.5fr 0.5fr 80px;
            gap: 15px;
            margin-bottom: 15px;
            align-items: flex-end;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 6px;
            position: relative;
        }

        .form-group label {
            font-weight: 600;
            font-size: 0.85rem;
            color: #64748b;
        }

        .input-control {
            padding: 12px 14px;
            border: 1px solid var(--border);
            border-radius: 8px;
            font-size: 1rem;
            box-sizing: border-box;
            width: 100%;
            transition: border-color 0.2s;
        }

        .input-control:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.15);
        }

        .btn-add {
            background-color: var(--primary);
            color: white;
            border: none;
            border-radius: 8px;
            height: 48px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .btn-add:hover {
            background-color: var(--primary-hover);
        }

        /* Autocomplete results */
        .suggestions {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            background: white;
            border: 1px solid var(--border);
            border-top: none;
            border-radius: 0 0 8px 8px;
            max-height: 250px;
            overflow-y: auto;
            z-index: 1000;
            box-shadow: 0 10px 15px -3px rgb(0 0 0 / 0.1);
        }

        .suggestion-item {
            padding: 10px 14px;
            cursor: pointer;
            transition: background 0.15s;
            border-bottom: 1px solid var(--light);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .suggestion-item:hover {
            background: #eff6ff;
        }

        .suggestion-item strong {
            color: #1e293b;
        }

        .suggestion-item span {
            color: var(--success);
            font-weight: 600;
        }

        /* Scanner */
        #reader {
            margin-bottom: 15px;
            border-radius: 8px;
            overflow: hidden;
            display: none;
        }

        .scanner-actions {
            display: flex;
            gap: 10px;
            margin-bottom: 20px;
        }

        .btn-scan {
            flex: 1;
            padding: 10px;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
            border: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: all 0.2s;
        }

        .btn-scan.active {
            background-color: var(--danger);
            color: white;
            border-color: var(--danger);
        }

        .remote-scanner-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background-color: #f1f5f9;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 500;
            border: 1px solid var(--border);
        }

        .remote-scanner-badge.active {
            background-color: #ecfdf5;
            color: #047857;
            border-color: #a7f3d0;
        }

        .pulse-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background-color: #94a3b8;
        }

        .remote-scanner-badge.active .pulse-dot {
            background-color: #10b981;
            animation: pulse 1.5s infinite;
        }

        @keyframes pulse {
            0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); }
            70% { transform: scale(1); box-shadow: 0 0 0 6px rgba(16, 185, 129, 0); }
            100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
        }

        /* Cart Table */
        .cart-table-wrapper {
            max-height: 350px;
            overflow-y: auto;
            border: 1px solid var(--border);
            border-radius: 8px;
            margin-bottom: 25px;
        }

        .table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.95rem;
        }

        .table th {
            background-color: var(--light);
            padding: 12px 16px;
            font-weight: 600;
            text-align: left;
            border-bottom: 1px solid var(--border);
            color: #475569;
        }

        .table td {
            padding: 12px 16px;
            border-bottom: 1px solid var(--border);
            vertical-align: middle;
        }

        .btn-qty {
            width: 28px;
            height: 28px;
            border-radius: 50%;
            border: 1px solid var(--border);
            background: white;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            transition: all 0.15s;
        }

        .btn-qty:hover {
            background: #f1f5f9;
            border-color: #94a3b8;
        }

        .cart-qty {
            display: inline-block;
            width: 35px;
            text-align: center;
            font-weight: 600;
        }

        .btn-remove {
            background: none;
            border: none;
            color: var(--danger);
            cursor: pointer;
            padding: 6px;
            border-radius: 4px;
            transition: background 0.2s;
        }

        .btn-remove:hover {
            background-color: #fee2e2;
        }

        /* Totals Block */
        .totals-block {
            background: linear-gradient(135deg, var(--dark) 0%, #0f172a 100%);
            color: white;
            border-radius: 10px;
            padding: 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .totals-block .label {
            font-size: 0.9rem;
            text-transform: uppercase;
            letter-spacing: 1px;
            opacity: 0.7;
            font-weight: 500;
        }

        .totals-block .value {
            font-size: 2.2rem;
            font-weight: 800;
            font-family: 'Outfit', sans-serif;
            color: #38bdf8;
        }

        .totals-block .itens-count {
            text-align: right;
            font-size: 1.1rem;
            font-weight: 600;
        }

        .btn-checkout {
            width: 100%;
            padding: 16px;
            background-color: var(--success);
            color: white;
            border: none;
            border-radius: 8px;
            font-size: 1.2rem;
            font-weight: 700;
            font-family: 'Outfit', sans-serif;
            cursor: pointer;
            transition: all 0.2s;
            box-shadow: 0 4px 12px rgba(16, 185, 129, 0.2);
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
        }

        .btn-checkout:hover {
            background-color: var(--success-hover);
            transform: translateY(-1px);
            box-shadow: 0 6px 16px rgba(16, 185, 129, 0.3);
        }

        .btn-checkout:active {
            transform: translateY(0);
        }

        /* Stats Cards Right */
        .stats-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
            margin-bottom: 20px;
        }

        .stat-card {
            background: white;
            border: 1px solid var(--border);
            padding: 15px;
            border-radius: 10px;
            text-align: center;
        }

        .stat-card h4 {
            margin: 0 0 5px 0;
            color: #64748b;
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .stat-card .val {
            font-size: 1.35rem;
            font-weight: 700;
            color: #0f172a;
        }

        .caixa-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .btn-close-box {
            background-color: var(--warning);
            color: #000;
            border: none;
            border-radius: 6px;
            padding: 10px 16px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s;
            font-size: 0.9rem;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .btn-close-box:hover {
            filter: brightness(0.9);
            transform: translateY(-1px);
        }

        .tabs {
            display: flex;
            background-color: #f1f5f9;
            padding: 4px;
            border-radius: 8px;
            margin-bottom: 20px;
        }

        .tab-btn {
            flex: 1;
            padding: 8px;
            border: none;
            background: none;
            font-weight: 600;
            font-size: 0.85rem;
            border-radius: 6px;
            cursor: pointer;
            transition: all 0.15s;
            color: #64748b;
        }

        .tab-btn.active {
            background: white;
            color: #0f172a;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
        }

        .date-filter-row {
            display: flex;
            gap: 10px;
            margin-bottom: 20px;
            align-items: center;
        }

        .date-filter-row span {
            font-weight: 600;
            font-size: 0.9rem;
            color: #64748b;
        }
        .formas-pg { display: flex; flex-wrap: wrap; gap: 6px; }
        .forma-pg { display: inline-flex; align-items: center; gap: 6px; padding: 8px 12px; border: 1px solid var(--border); border-radius: 8px; cursor: pointer; font-weight: 600; font-size: .9rem; }
        .forma-pg:has(input:checked) { border-color: var(--success); background: rgba(16, 185, 129, .12); }
        .forma-pg input { margin: 0; }
        .lista-formas { list-style: none; padding: 0; margin: 0 0 16px; font-size: .9rem; }
        .lista-formas li { display: flex; justify-content: space-between; padding: 5px 2px; border-bottom: 1px dashed var(--border); }
    </style>
</head>
<body>

    <div class="header">
        <h1><i class="fas fa-shopping-bag"></i> PDV - Ponto de Venda</h1>
        <div class="header-nav">
            <a href="index.php" class="btn-nav"><i class="fas fa-home"></i> Início</a>
            <a href="gestao_estoque.php" class="btn-nav"><i class="fas fa-boxes-stacked"></i> Estoque</a>
            <a href="api_chaves.php" class="btn-nav"><i class="fas fa-key"></i> API</a>
        </div>
    </div>

    <div class="container">
        <div class="grid-pdv">
            
            <!-- COLUNA ESQUERDA: REGISTRAR VENDA -->
            <div>
                <div class="card">
                    <h3>
                        <span><i class="fas fa-cart-plus"></i> Novo Item</span>
                        <div class="remote-scanner-badge" id="lblRemoteStatus">
                            <div class="pulse-dot"></div>
                            <span id="txtRemoteStatus">Scanner Remoto Off</span>
                        </div>
                    </h3>

                    <!-- Leitor Local Câmera -->
                    <div id="reader"></div>

                    <div class="scanner-actions">
                        <button class="btn-scan" id="btnLocalScan" onclick="toggleLocalScan()">
                            <i class="fas fa-camera"></i> Usar Câmera Local
                        </button>
                        <button class="btn-scan" id="btnToggleFocus" onclick="focusBarInput()">
                            <i class="fas fa-keyboard"></i> Focar Leitor Físico
                        </button>
                    </div>

                    <!-- Formulário de Entrada do Produto -->
                    <div class="form-row">
                        <!-- Busca/Código de Barras -->
                        <div class="form-group" style="grid-column: span 1;">
                            <label for="inputBusca">Código de Barras ou Nome do Produto</label>
                            <input type="text" id="inputBusca" class="input-control" placeholder="Bipe o código ou pesquise..." autocomplete="off" autofocus>
                            <!-- Lista de Sugestões -->
                            <div class="suggestions" id="divSuggestions" style="display: none;"></div>
                        </div>

                        <!-- Quantidade -->
                        <div class="form-group">
                            <label for="inputQtd">Qtd</label>
                            <input type="number" id="inputQtd" class="input-control" value="1" min="1" step="any">
                        </div>

                        <!-- Botão Adicionar -->
                        <div>
                            <button class="btn-add" onclick="adicionarManual()" title="Adicionar Item">
                                <i class="fas fa-plus fa-lg"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Carrinho de Compras -->
                <div class="card">
                    <h3><i class="fas fa-shopping-cart"></i> Carrinho de Compras</h3>
                    
                    <div class="cart-table-wrapper">
                        <table class="table" id="tableCarrinho">
                            <thead>
                                <tr>
                                    <th>Produto</th>
                                    <th style="width: 120px; text-align: right;">Preço Unit.</th>
                                    <th style="width: 130px; text-align: center;">Quantidade</th>
                                    <th style="width: 120px; text-align: right;">Total</th>
                                    <th style="width: 50px; text-align: center;"></th>
                                </tr>
                            </thead>
                            <tbody id="cartItems">
                                <tr>
                                    <td colspan="5" style="text-align: center; color: #94a3b8; padding: 30px;">
                                        <i class="fas fa-shopping-basket fa-2x" style="display:block; margin-bottom: 10px; opacity:0.5;"></i>
                                        O carrinho está vazio. Bipe ou adicione produtos para iniciar.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

<div class="totals-block">
    <div>
        <div class="label">Total Geral</div>
        <div class="value" id="valTotalGeral">R$ 0,00</div>
    </div>
    <div class="itens-count">
        <div class="label" style="text-align:right;">Produtos</div>
        <div id="valItensCount">0 itens</div>
    </div>
</div>
<div class="form-group" style="margin-top:15px;">
    <label>Forma de pagamento <a href="lancamentos_mei.php?aba=formas" title="Cadastrar / editar formas" style="font-size:.85em">(editar)</a></label>
    <div class="formas-pg" id="formasPg">
        <?php foreach ($formasPagamento as $i => $fp): ?>
            <label class="forma-pg"><input type="radio" name="formaPagamento" value="<?= htmlspecialchars($fp['nome']) ?>" data-tipo="<?= htmlspecialchars($fp['tipo']) ?>" <?= $i === 0 ? 'checked' : '' ?> onchange="updateTroco()"> <?= htmlspecialchars($fp['nome']) ?></label>
        <?php endforeach; ?>
    </div>
</div>
<div class="form-group" style="margin-top:15px;" id="grupoValorRecebido">
    <label for="inputValorRecebido">Valor Recebido</label>
    <input type="number" id="inputValorRecebido" class="input-control" min="0" step="0.01" placeholder="R$ 0,00">
</div>
<div class="form-group" style="margin-top:5px;">
    <div class="label">Troco</div>
    <div class="value" id="valTroco">R$ 0,00</div>
</div>
<button class="btn-checkout" onclick="finalizarVenda()">
    <i class="fas fa-check-circle"></i> FINALIZAR VENDA (F2)
                    </button>
                </div>
            </div>

            <!-- COLUNA DIREITA: ACERTO DE CAIXA / VENDA DIÁRIA -->
            <div>
                <div class="card">
                    <div class="caixa-header">
                        <h3><i class="fas fa-calculator"></i> Acerto de Caixa</h3>
                        <?php if ($modoCaixa === 'aberto' && $totalVendas > 0): ?>
                            <button class="btn-close-box" onclick="fecharCaixaAgora()">
                                <i class="fas fa-lock"></i> Fechar Caixa
                            </button>
                        <?php endif; ?>
                    </div>

                    <!-- Alternador de Abas -->
                    <div class="tabs">
                        <button class="tab-btn <?= $modoCaixa === 'aberto' ? 'active' : '' ?>" onclick="alterarModoCaixa('aberto')">
                            Caixa Atual (Aberto)
                        </button>
                        <button class="tab-btn <?= $modoCaixa === 'fechado' ? 'active' : '' ?>" onclick="alterarModoCaixa('fechado')">
                            Histórico / Fechados
                        </button>
                    </div>
                    <button class="btn-view-sales" onclick="toggleVendas()">Ver Vendas Registradas</button>

                    <!-- Filtro por Data -->
                    <div class="date-filter-row">
                        <span>Data do Caixa:</span>
                        <input type="date" id="filtroDataCaixa" class="input-control" style="width: 160px; padding: 6px 10px;" value="<?= $dataFiltro ?>" onchange="filtrarCaixa()">
                    </div>

                    <!-- Grid de Estatísticas Rápidas -->
                    <div class="stats-grid">
                        <div class="stat-card">
                            <h4>Total Vendido</h4>
                            <div class="val" style="color: var(--success);">R$ <?= number_format($totalValor, 2, ',', '.') ?></div>
                        </div>
                        <div class="stat-card">
                            <h4>Itens Vendidos</h4>
                            <div class="val"><?= number_format($totalItens, 2, ',', '.') ?></div>
                        </div>
                    </div>

                    <?php if ($totaisPorForma): ?>
                    <ul class="lista-formas">
                        <?php foreach ($totaisPorForma as $tf): ?>
                            <li><span><?= htmlspecialchars($tf['forma']) ?></span><b>R$ <?= number_format($tf['total'], 2, ',', '.') ?></b></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>

                    <div style="background-color: #f8fafc; border-radius: 8px; border: 1px solid var(--border); padding: 15px; margin-bottom: 20px; text-align: center;">
                        <span style="font-weight: 600; font-size: 0.9rem; color: #475569;">
                            Status do Caixa: 
                            <?php if ($modoCaixa === 'aberto'): ?>
                                <span class="badge" style="background-color: var(--success); padding: 4px 8px; color: white; border-radius: 4px;">ABERTO</span>
                            <?php else: ?>
                                <span class="badge" style="background-color: var(--danger); padding: 4px 8px; color: white; border-radius: 4px;">FECHADO / CONCILIADO</span>
                            <?php endif; ?>
                        </span>
                    </div>

                    <div id="vendasRegistradas" style="display:none;">
                    <!-- Resumo por Produto -->
                    <h4 style="margin-top:20px; margin-bottom: 10px; border-left: 3px solid var(--primary); padding-left:8px;">
                        Produtos Vendidos no Período
                    </h4>
                    <div style="max-height: 250px; overflow-y: auto; border: 1px solid var(--border); border-radius: 8px; margin-bottom: 20px; background: white;">
                        <table class="table" style="font-size: 0.85rem;">
                            <thead>
                                <tr>
                                    <th>Produto</th>
                                    <th style="width: 60px; text-align: center;">Qtd</th>
                                    <th style="width: 90px; text-align: right;">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($vendasAgrupadas)): ?>
                                    <tr>
                                        <td colspan="3" style="text-align: center; color: #94a3b8; padding: 15px;">
                                            Nenhum produto vendido.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($vendasAgrupadas as $va): ?>
                                        <tr>
                                            <td style="font-weight: 500;"><?= htmlspecialchars($va['nome_produto']) ?></td>
                                            <td style="text-align: center; font-weight: 600;"><?= $va['total_qtd'] ?></td>
                                            <td style="text-align: right; font-weight: 700; color: #334155;">
                                                R$ <?= number_format($va['total_valor'], 2, ',', '.') ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Log de Transações Recentes -->
                    <h4 style="margin-top:20px; margin-bottom: 10px; border-left: 3px solid var(--primary); padding-left:8px;">
                        Log de Vendas
                    </h4>
                    <div style="max-height: 250px; overflow-y: auto; border: 1px solid var(--border); border-radius: 8px; background: white;">
                        <table class="table" style="font-size: 0.85rem;">
                            <thead>
                                <tr>
                                    <th style="width: 60px;">Hora</th>
                                    <th>Produto</th>
                                    <th style="width: 45px; text-align: center;">Qtd</th>
                                    <th style="width: 75px; text-align: right;">Total</th>
                                    <th style="width: 40px; text-align: center;"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($vendasDetalhes)): ?>
                                    <tr>
                                        <td colspan="5" style="text-align: center; color: #94a3b8; padding: 15px;">
                                            Nenhuma transação registrada.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($vendasDetalhes as $vd): ?>
                                        <tr>
                                            <td style="color: #64748b; font-size: 0.8rem;"><?= $vd['hora'] ?></td>
                                            <td style="font-weight: 500;"><?= htmlspecialchars($vd['nome_produto']) ?></td>
                                            <td style="text-align: center;"><?= $vd['quantidade'] ?></td>
                                            <td style="text-align: right; font-weight: 600;">R$ <?= number_format($vd['valor_total'], 2, ',', '.') ?></td>
                                            <td style="text-align: center;">
                                                <?php if ($modoCaixa === 'aberto'): ?>
                                                    <button class="btn-remove" onclick="estornarVenda(<?= $vd['id'] ?>)" title="Cancelar/Estornar esta venda" style="padding:2px 4px;">
                                                        <i class="fas fa-trash-can"></i>
                                                    </button>
                                                <?php else: ?>
                                                    <span style="color:#ccc;">--</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    </div>
                </div>
            </div>

        </div>
    </div>

    <!-- BEEP SOUND (WEB AUDIO API SYNTHESIZER) -->
    <script>
        function playBeep() {
            try {
                const audioCtx = new (window.AudioContext || window.webkitAudioContext)();
                const oscillator = audioCtx.createOscillator();
                const gainNode = audioCtx.createGain();

                oscillator.connect(gainNode);
                gainNode.connect(audioCtx.destination);

                oscillator.type = 'sine';
                oscillator.frequency.setValueAtTime(950, audioCtx.currentTime); // 950 Hz
                gainNode.gain.setValueAtTime(0.12, audioCtx.currentTime); // volume

                oscillator.start();
                oscillator.stop(audioCtx.currentTime + 0.08); // 80ms
            } catch (e) {
                console.error("Erro ao reproduzir beep:", e);
            }
        }
    </script>

    <!-- LOGICA FRONTEND -->
    <script>
        // Carrinho local em memória
        let carrinho = [];

        // Elementos DOM
        const inputBusca = document.getElementById('inputBusca');
const inputQtd = document.getElementById('inputQtd');
const divSuggestions = document.getElementById('divSuggestions');
const cartItems = document.getElementById('cartItems');
const valTotalGeral = document.getElementById('valTotalGeral');
const valItensCount = document.getElementById('valItensCount');
const filtroDataCaixa = document.getElementById('filtroDataCaixa');
const inputValorRecebido = document.getElementById('inputValorRecebido');
const valTroco = document.getElementById('valTroco');
function updateTroco() {
    // Parse total value
    const totalStr = valTotalGeral.innerText.replace(/[^\d,.-]/g, '').replace(',', '.');
    const total = parseFloat(totalStr) || 0;
    // Parse received amount
    const recebidoStr = inputValorRecebido.value.replace(',', '.');
    const recebido = parseFloat(recebidoStr) || 0;
    const troco = recebido - total;
    const trocoFormatted = (troco > 0 ? troco : 0).toLocaleString('pt-BR', {minimumFractionDigits:2});
    valTroco.innerText = 'R$ ' + trocoFormatted;
    // Valor recebido e troco só fazem sentido em dinheiro
    const formaSel = document.querySelector('input[name="formaPagamento"]:checked');
    const emDinheiro = !formaSel || formaSel.dataset.tipo === 'dinheiro';
    document.getElementById('grupoValorRecebido').style.display = emDinheiro ? '' : 'none';
    valTroco.parentElement.style.display = emDinheiro ? '' : 'none';
}
// Atualiza troco sempre que o valor recebido mudar
inputValorRecebido.addEventListener('input', updateTroco);


        // Atalhos de Teclado
        document.addEventListener('keydown', function(event) {
            if (event.key === 'F2') {
                event.preventDefault();
                finalizarVenda();
            }
        });

        // Focar leitor
        function focusBarInput() {
            inputBusca.focus();
        }

        // AUTO-POLLING DO SCANNER REMOTO (CELULAR)
        setInterval(function() {
            let antiCache = new Date().getTime();
            fetch('gestao_estoque.php?ajax=1&acao=ler_scan_remoto&_=' + antiCache)
                .then(res => res.json())
                .then(data => {
                    if(data.status === 'sucesso' && data.codigo) {
                        playBeep();
                        atualizarStatusRemoto(true, "Scan Recebido!");
                        processarCodigoBarras(data.codigo);
                    }
                })
                .catch(e => {});
        }, 1500);

        function atualizarStatusRemoto(ativo, texto) {
            const badge = document.getElementById('lblRemoteStatus');
            const txt = document.getElementById('txtRemoteStatus');
            if(ativo) {
                badge.classList.add('active');
                txt.innerText = texto;
                setTimeout(() => {
                    txt.innerText = "Celular Conectado";
                }, 3000);
            } else {
                badge.classList.remove('active');
                txt.innerText = "Scanner Remoto Off";
            }
        }

        // Monitorar conexão com o celular (se o endpoint gravar responder)
        // Por padrão, consideramos ativável se houver requisições ativas
        window.addEventListener('load', () => {
            focusBarInput();
            atualizarStatusRemoto(true, "Pronto para ler");
        });

        // Busca e Auto-completar manual
        let timeoutBusca = null;
        inputBusca.addEventListener('input', function() {
            clearTimeout(timeoutBusca);
            const termo = inputBusca.value.trim();

            if (termo.length < 2) {
                divSuggestions.style.display = 'none';
                return;
            }

            timeoutBusca = setTimeout(() => {
                fetch(`vendas.php?ajax=1&acao=buscar_produto&q=${encodeURIComponent(termo)}`)
                    .then(res => res.json())
                    .then(produtos => {
                        mostrarSugestoes(produtos);
                    });
            }, 300);
        });

        // Ouve "Enter" no input de busca para leitores físicos de código de barras
        inputBusca.addEventListener('keydown', function(event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                const termo = inputBusca.value.trim();
                
                // Se houver sugestões, e tiver alguma focada, seleciona. Caso contrário, processa o termo diretamente como código de barras
                if (termo) {
                    processarCodigoBarras(termo);
                }
            }
        });

        // Oculta sugestões ao clicar fora
        document.addEventListener('click', function(e) {
            if (e.target !== inputBusca) {
                divSuggestions.style.display = 'none';
            }
        });

        function mostrarSugestoes(produtos) {
            if (produtos.length === 0) {
                divSuggestions.style.display = 'none';
                return;
            }

            divSuggestions.innerHTML = '';
            produtos.forEach(p => {
                const div = document.createElement('div');
                div.className = 'suggestion-item';
                div.innerHTML = `
                    <div>
                        <strong>${p.nome_produto}</strong><br>
                        <small style="color: #64748b;">Estoque: ${p.estoque_total} | Cód: ${p.codigo_barras || 'Sem'}</small>
                    </div>
                    <span>R$ ${parseFloat(p.preco_venda).toLocaleString('pt-BR', {minimumFractionDigits: 2})}</span>
                `;
                div.addEventListener('click', function() {
                    adicionarAoCarrinho(p);
                    inputBusca.value = '';
                    divSuggestions.style.display = 'none';
                    focusBarInput();
                });
                divSuggestions.appendChild(div);
            });
            divSuggestions.style.display = 'block';
        }

        // Processa o código de barras digitado ou bipado
        function processarCodigoBarras(codigo) {
            fetch(`vendas.php?ajax=1&acao=buscar_codigo&codigo=${encodeURIComponent(codigo)}`)
                .then(res => res.json())
                .then(data => {
                    if (data.status === 'sucesso') {
                        adicionarAoCarrinho(data.produto);
                        inputBusca.value = '';
                        focusBarInput();
                    } else {
                        // Se não encontrou por código de barras exato, talvez seja um nome digitado e submetido.
                        // Fazemos busca por nome aproximado
                        fetch(`vendas.php?ajax=1&acao=buscar_produto&q=${encodeURIComponent(codigo)}`)
                            .then(res => res.json())
                            .then(produtos => {
                                if (produtos.length === 1) {
                                    // Se encontrou exatamente 1 produto aproximado, adiciona direto
                                    adicionarAoCarrinho(produtos[0]);
                                    inputBusca.value = '';
                                    focusBarInput();
                                } else if (produtos.length > 1) {
                                    // Mostra as sugestões
                                    mostrarSugestoes(produtos);
                                } else {
                                    alert('❌ Produto não cadastrado ou não encontrado!');
                                    inputBusca.value = '';
                                    focusBarInput();
                                }
                            });
                    }
                })
                .catch(e => {
                    alert('Erro ao buscar código de barras.');
                });
        }

        // Adiciona um produto manual inserindo no carrinho
        function adicionarManual() {
            const termo = inputBusca.value.trim();
            if(!termo) {
                alert('Digite um código ou nome de produto!');
                return;
            }
            processarCodigoBarras(termo);
        }

        // Adiciona item ao carrinho (em memória)
        function adicionarAoCarrinho(produto) {
            const qtd = parseFloat(inputQtd.value) || 1;
            
            // Verifica se o produto já existe no carrinho
            const index = carrinho.findIndex(item => item.nome_produto === produto.nome_produto);
            if (index > -1) {
                carrinho[index].quantidade += qtd;
            } else {
                carrinho.push({
                    nome_produto: produto.nome_produto,
                    preco_venda: parseFloat(produto.preco_venda) || 0.00,
                    quantidade: qtd
                });
            }

            playBeep();
            inputQtd.value = '1';
            renderCarrinho();
        }

        // Modifica quantidade de um item no carrinho
        function alterarQtdItem(index, valor) {
            carrinho[index].quantidade += valor;
            if (carrinho[index].quantidade <= 0) {
                carrinho.splice(index, 1);
            }
            renderCarrinho();
        }

        // Remove item do carrinho
        function removerItem(index) {
            carrinho.splice(index, 1);
            renderCarrinho();
        }

        // Renderiza o carrinho em tela
        function renderCarrinho() {
            if (carrinho.length === 0) {
                cartItems.innerHTML = `
                    <tr>
                        <td colspan="5" style="text-align: center; color: #94a3b8; padding: 30px;">
                            <i class="fas fa-shopping-basket fa-2x" style="display:block; margin-bottom: 10px; opacity:0.5;"></i>
                            O carrinho está vazio. Bipe ou adicione produtos para iniciar.
                        </td>
                    </tr>
                `;
                valTotalGeral.innerText = 'R$ 0,00';
                valItensCount.innerText = '0 itens';
                return;
            }

            cartItems.innerHTML = '';
            let total = 0;
            let totalItens = 0;

            carrinho.forEach((item, index) => {
                const subtotal = item.preco_venda * item.quantidade;
                total += subtotal;
                totalItens += item.quantidade;

                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td style="font-weight: 500;">${item.nome_produto}</td>
                    <td style="text-align: right;">R$ ${item.preco_venda.toLocaleString('pt-BR', {minimumFractionDigits:2})}</td>
                    <td style="text-align: center;">
                        <button class="btn-qty" onclick="alterarQtdItem(${index}, -1)">-</button>
                        <span class="cart-qty">${item.quantidade}</span>
                        <button class="btn-qty" onclick="alterarQtdItem(${index}, 1)">+</button>
                    </td>
                    <td style="text-align: right; font-weight: 600;">R$ ${subtotal.toLocaleString('pt-BR', {minimumFractionDigits:2})}</td>
                    <td style="text-align: center;">
                        <button class="btn-remove" onclick="removerItem(${index})"><i class="fas fa-trash"></i></button>
                    </td>
                `;
                cartItems.appendChild(tr);
            });

            valTotalGeral.innerText = 'R$ ' + total.toLocaleString('pt-BR', {minimumFractionDigits:2});
            valItensCount.innerText = `${totalItens} ${totalItens === 1 ? 'item' : 'itens'}`;
// Atualiza troco ao recalcular total
updateTroco();
        }

        // Envia o carrinho para registrar no banco de dados e dar baixa
        function finalizarVenda() {
            if (carrinho.length === 0) {
                alert('O carrinho está vazio!');
                return;
            }

            if (!confirm('Deseja finalizar a venda no valor de ' + valTotalGeral.innerText + '?')) {
                return;
            }

            const valorRecebido = document.getElementById('inputValorRecebido').value || '0';
            const formaSel = document.querySelector('input[name="formaPagamento"]:checked');
            fetch('vendas.php?ajax=1&acao=finalizar_venda', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ itens: carrinho, valor_recebido: valorRecebido, forma_pagamento: formaSel ? formaSel.value : '' })
            })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'sucesso') {
                    alert('✅ Venda registrada e estoque baixado!');
                    carrinho = [];
                    renderCarrinho();
                    // Recarrega a página para atualizar o caixa diário
                    window.location.reload();
                } else {
                    alert('❌ ERRO: ' + data.msg);
                }
            })
            .catch(e => {
                alert('Erro ao processar venda no servidor.');
            });
        }

        // Cancela/Estorna venda
        function estornarVenda(id) {
            if (!confirm('Tem certeza que deseja ESTORNAR e CANCELAR esta venda? O estoque correspondente será devolvido.')) {
                return;
            }

            const fd = new FormData();
            fd.append('id', id);

            fetch('vendas.php?ajax=1&acao=estornar_venda', {
                method: 'POST',
                body: fd
            })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'sucesso') {
                    alert('✅ Venda estornada com sucesso!');
                    window.location.reload();
                } else {
                    alert('❌ ERRO: ' + data.msg);
                }
            });
        }

        // Fechamento de Caixa
        function fecharCaixaAgora() {
            if (!confirm('Atenção: deseja realmente FECHAR e CONCILIAR todas as vendas deste dia? Isso fechará a sessão ativa do caixa.')) {
                return;
            }

            const dataAtual = filtroDataCaixa.value;
            const fd = new FormData();
            fd.append('data', dataAtual);

            fetch('vendas.php?ajax=1&acao=fechar_caixa', {
                method: 'POST',
                body: fd
            })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'sucesso') {
                    alert('✅ Caixa fechado com sucesso!');
                    window.location.href = `vendas.php?modo=fechado&data=${dataAtual}`;
                } else {
                    alert('❌ ERRO: ' + data.msg);
                }
            });
        }

        // Modifica data ou filtros
        function filtrarCaixa() {
            const dataVal = filtroDataCaixa.value;
            const urlParams = new URLSearchParams(window.location.search);
            const modo = urlParams.get('modo') || 'aberto';
            window.location.href = `vendas.php?modo=${modo}&data=${dataVal}`;
        }

        function alterarModoCaixa(modo) {
            const dataVal = filtroDataCaixa.value;
            window.location.href = `vendas.php?modo=${modo}&data=${dataVal}`;
        }

        // LEITOR INTEGRADO DA CÂMERA (LOCAL)
        let html5QrcodeScanner = null;
        function toggleLocalScan() {
            const readerDiv = document.getElementById('reader');
            const btnLocal = document.getElementById('btnLocalScan');
            
            if (readerDiv.style.display === 'block') {
                // Parar
                if (html5QrcodeScanner) {
                    html5QrcodeScanner.stop().then(() => {
                        readerDiv.style.display = 'none';
                        btnLocal.innerText = 'Usar Câmera Local';
                        btnLocal.classList.remove('active');
                    });
                }
            } else {
                // Iniciar
                readerDiv.style.display = 'block';
                btnLocal.innerText = 'Desligar Câmera';
                btnLocal.classList.add('active');
                
                html5QrcodeScanner = new Html5Qrcode("reader");
                html5QrcodeScanner.start(
                    { facingMode: "environment" }, 
                    { fps: 10, qrbox: { width: 250, height: 150 } },
                    (decodedText) => {
                        playBeep();
                        html5QrcodeScanner.stop().then(() => {
                            readerDiv.style.display = 'none';
                            btnLocal.innerText = 'Usar Câmera Local';
                            btnLocal.classList.remove('active');
                            processarCodigoBarras(decodedText);
                        });
                    },
                    (error) => {}
                ).catch(err => {
                    alert("Erro ao acessar câmera: " + err);
                    readerDiv.style.display = 'none';
                    btnLocal.innerText = 'Usar Câmera Local';
                    btnLocal.classList.remove('active');
                });
            }
        }

    function toggleVendas() {
        const container = document.getElementById('vendasRegistradas');
        if (container.style.display === 'none' || container.style.display === '') {
            container.style.display = 'block';
        } else {
            container.style.display = 'none';
        }
    }

    </script>
</body>
</html>
