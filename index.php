<?php
require_once('banco.php');
$banco = new Banco();

$termoBusca = trim((string) ($_GET['busca'] ?? '')) ?: null;
$sort = $_GET['sort'] ?? 'data_emissao';
$dir = $_GET['dir'] ?? 'DESC';
$listaProdutos = $banco->listarTudo($sort, $dir, $termoBusca);
$top5 = []; // 10 menores preços do produto pesquisado
$estatisticas = null;

/** Escapa texto para HTML (evita injeção de código vinda da busca ou das notas). */
function e($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

/** Data dd/mm/aa, ou "—" quando o banco tem um valor que não é data. */
function dataBr($valor): string
{
    $ts = $valor ? strtotime((string) $valor) : false;
    return ($ts && $ts > 0) ? date('d/m/y', $ts) : '—';
}

function buildSortLink($column, $currentSort, $currentDir, $termoBusca)
{
    $newDir = ($currentSort === $column && $currentDir === 'ASC') ? 'DESC' : 'ASC';
    $url = "?sort=$column&dir=$newDir";
    if ($termoBusca) {
        $url .= "&busca=" . urlencode($termoBusca);
    }
    $icon = "";
    if ($currentSort === $column) {
        $icon = $currentDir === 'ASC' ? ' <i class="fas fa-sort-up"></i>' : ' <i class="fas fa-sort-down"></i>';
    } else {
        $icon = ' <i class="fas fa-sort" style="color:#ccc;"></i>';
    }
    return ['url' => $url, 'icon' => $icon];
}

// Variáveis do Gráfico
$labelsGrafico = [];
$dadosGrafico = [];

if ($termoBusca) {
    $top5 = $banco->buscarTop5($termoBusca);
    $estatisticas = $banco->buscarEstatisticas($termoBusca);
    $historico = $banco->buscarHistoricoGrafico($termoBusca);

    foreach ($historico as $h) {
        $labelsGrafico[] = date('d/m', strtotime($h['data_importacao']));
        $dadosGrafico[] = $h['preco'];
    }
}
?>

<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My_mercado</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js"></script>
    <style>
        :root {
            --bg: #f5f7fb;
            --surface: #ffffff;
            --surface-2: #f1f3f5;
            --text: #1f2937;
            --muted: #6b7280;
            --border: #dbe2ea;
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --success: #16a34a;
            --danger: #dc2626;
            --table-head: #1f2937;
            --table-head-text: #f9fafb;
            --shadow: 0 1px 3px rgba(0,0,0,.08);
        }
        body.dark {
            --bg: #111827;
            --surface: #1f2937;
            --surface-2: #273449;
            --text: #e5e7eb;
            --muted: #9ca3af;
            --border: #374151;
            --primary: #3b82f6;
            --primary-hover: #60a5fa;
            --success: #34d399;
            --danger: #f87171;
            --table-head: #111827;
            --table-head-text: #e5e7eb;
            --shadow: none;
        }
        body {
            font-family: system-ui, -apple-system, sans-serif;
            background: var(--bg);
            color: var(--text);
            padding: 16px;
            margin: 0;
        }

        .container {
            max-width: 1100px;
            margin: 0 auto;
            background: var(--surface);
            padding: 20px;
            border-radius: 8px;
            border: 1px solid var(--border);
            box-shadow: var(--shadow);
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 16px;
            flex-wrap: wrap;
        }
        .topbar h2 { margin: 0; font-size: 1.4rem; }
        .top-actions { display: flex; gap: 8px; flex-wrap: wrap; }

        .search-container {
            display: flex;
            gap: 8px;
            margin-bottom: 8px;
        }

        input {
            flex: 1;
            padding: 10px 12px;
            border: 1px solid var(--border);
            border-radius: 6px;
            font-size: 15px;
            background: var(--surface);
            color: var(--text);
        }
        input::placeholder { color: var(--muted); }

        button, .btn-link {
            padding: 10px 14px;
            background: var(--primary);
            color: #fff;
            border: 1px solid transparent;
            border-radius: 6px;
            cursor: pointer;
            font-size: 14px;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        button:hover, .btn-link:hover { background: var(--primary-hover); }
        .btn-secondary {
            background: var(--surface-2);
            color: var(--text);
            border-color: var(--border);
        }
        .btn-secondary:hover { background: var(--border); color: var(--text); }

        .btn-acao {
            border: 1px solid var(--border);
            padding: 6px 8px;
            border-radius: 4px;
            cursor: pointer;
            font-size: 0.85em;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            margin-left: 4px;
            background: var(--surface-2);
            color: var(--text);
        }
        .btn-sefa { color: var(--primary); }
        .btn-copiar { color: var(--muted); }

        .cb {
            display: inline-flex;
            flex-direction: column;
            align-items: flex-start;
            gap: 3px;
            white-space: nowrap;
        }

        .cb span {
            font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
            font-size: 12px;
            letter-spacing: 0.04em;
            color: var(--text);
        }

        .qr svg, .qr img {
            width: 72px;
            height: 72px;
            display: block;
            background: #fff;
            border: 1px solid #d1d5db;
            border-radius: 4px;
        }

        #contadorBusca {
            font-size: 0.85em;
            color: var(--muted);
            margin: 6px 0 10px;
            min-height: 1.2em;
        }

        .analise-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 12px;
            margin: 16px 0;
        }

        .box-compra, .box-venda, .card-ouro, .card-lista {
            background: var(--surface-2);
            border: 1px solid var(--border);
            color: var(--text);
            padding: 14px;
            border-radius: 8px;
        }

        .titulo-box {
            font-weight: 600;
            margin-bottom: 10px;
            display: block;
            color: var(--muted);
            font-size: 0.9rem;
        }

        .stats-row {
            display: flex;
            justify-content: space-between;
            text-align: center;
        }

        .valor-grande {
            font-size: 1.2em;
            font-weight: 700;
            margin: 4px 0;
        }

        .podio-container {
            display: flex;
            flex-direction: column;
            gap: 8px;
            margin: 16px 0;
        }
        .card-ouro h3 { margin: 0 0 8px; font-size: 1rem; color: var(--muted); }
        .preco-campeao { font-size: 1.8em; font-weight: 700; color: var(--success); margin: 4px 0; }
        .card-lista { display: flex; justify-content: space-between; align-items: center; gap: 12px; }

        .rank-badge {
            background: #6c757d;
            color: white;
            border-radius: 50%;
            width: 20px;
            height: 20px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 0.8em;
            margin-right: 8px;
        }

        /* Tabela */
        .table-responsive {
            overflow-x: auto;
            margin-top: 20px;
            border-top: 2px solid #eee;
            padding-top: 20px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px;
        }

        th {
            background-color: #343a40;
            color: white;
            padding: 10px;
            text-align: left;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px;
        }
        th, td {
            padding: 10px;
            border-bottom: 1px solid var(--border);
            text-align: left;
            vertical-align: middle;
        }
        th { background: var(--table-head); color: var(--table-head-text); font-weight: 600; }
        th a { color: inherit; text-decoration: none; }
        tbody tr:hover { background: var(--surface-2); }

        .link-produto {
            text-decoration: none;
            color: var(--text);
            font-weight: 500;
        }
        .link-produto:hover { color: var(--primary); }

        #modalLog {
            display: none;
            position: fixed;
            z-index: 1000;
            inset: 0;
            background-color: rgba(0, 0, 0, 0.75);
        }
        .log-content {
            background-color: #111827;
            color: #86efac;
            margin: 5% auto;
            padding: 20px;
            width: min(900px, 92%);
            height: 420px;
            border-radius: 8px;
            font-family: ui-monospace, Consolas, monospace;
            overflow-y: auto;
            border: 1px solid #374151;
        }

        #modalEstoque {
            display: none;
            position: fixed;
            z-index: 1001;
            inset: 0;
            background-color: rgba(0, 0, 0, 0.55);
        }
        .estoque-content {
            background: var(--surface);
            color: var(--text);
            max-width: 420px;
            margin: 10% auto;
            padding: 20px;
            border-radius: 8px;
            border: 1px solid var(--border);
        }

        .form-group { margin-bottom: 12px; text-align: left; }
        .form-group label { display: block; font-weight: 600; margin-bottom: 5px; color: var(--text); }
        .form-group input {
            width: 100%;
            box-sizing: border-box;
            padding: 10px;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: var(--surface);
            color: var(--text);
        }
        .btn-grid { display: flex; gap: 8px; margin-top: 16px; flex-wrap: wrap; }
        .btn-est { flex: 1; padding: 10px; color: white; border: none; border-radius: 6px; cursor: pointer; font-weight: 600; }
        .muted { color: var(--muted); }
    </style>
</head>

<body>
    <div id="modalLog">
        <div class="log-content">
            <div style="display:flex; justify-content: space-between; border-bottom: 1px solid #374151; margin-bottom: 10px; padding-bottom: 8px;">
                <span><i class="fas fa-terminal"></i> Console de Importação</span>
                <button onclick="fecharLog()" class="btn-secondary" style="padding:4px 10px;">Fechar</button>
            </div>
            <div id="consoleSaida"></div>
        </div>
    </div>
    <div id="modalEstoque">
        <div class="estoque-content">
            <h3 style="margin-top:0;">Gerenciar Produto</h3>
            <p id="est_nome_produto" class="muted" style="font-weight: 600; margin-bottom: 15px;"></p>

            <div class="form-group">
                <label>Preço de Venda (R$)</label>
                <input type="number" id="est_preco" step="0.01" placeholder="Ex: 15.50">
            </div>

            <div class="form-group">
                <label>Estoque Atual</label>
                <input type="number" id="est_qtd_atual" readonly style="font-weight: bold; font-size: 1.1em; text-align: center;">
            </div>

            <div class="form-group">
                <label>Movimentar (Entrada/Saída/Ajuste)</label>
                <input type="number" id="est_movimento" placeholder="Digite a quantidade...">
            </div>

            <div class="btn-grid">
                <button class="btn-est" style="background: #16a34a;" onclick="salvarEstoque('entrada')">Entrada</button>
                <button class="btn-est" style="background: #dc2626;" onclick="salvarEstoque('saida')">Saída</button>
                <button class="btn-est" style="background: #ca8a04; color: #fff;" onclick="salvarEstoque('ajuste')">Fixar</button>
            </div>

            <button onclick="fecharEstoque()" class="btn-secondary" style="width: 100%; margin-top: 12px;">Cancelar</button>
        </div>
    </div>

    <div class="container">
        <div class="topbar">
            <h2>Gestor de Preços</h2>
            <div class="top-actions">
                <button type="button" class="btn-secondary" id="btnTema" onclick="alternarTema()">Tema escuro</button>
                <button type="button" class="btn-secondary" onclick="iniciarImportacao()" id="btnImportar">Importar SEFA</button>
                <a class="btn-link btn-secondary" href="scanner.php">Leitor</a>
                <a class="btn-link btn-secondary" href="gestao_estoque.php">Estoque</a>
                <a class="btn-link btn-secondary" href="vendas.php">Vendas</a>
                <a class="btn-link btn-secondary" href="notas_fiscais.php">Notas</a>
                <a class="btn-link btn-secondary" href="lancamentos_mei.php">Lançamentos</a>
                <a class="btn-link btn-secondary" href="despesas_mei.php">Despesas</a>
                <a class="btn-link btn-secondary" href="api_chaves.php">API</a>
            </div>
        </div>

        <div class="search-container">
            <form style="display:flex; width:100%; gap:8px; flex-wrap:wrap;">
                <input type="text" id="buscaProduto" name="busca" placeholder="Pesquisar por produto ou código..."
                    value="<?= e($termoBusca) ?>" autocomplete="off">
                <button type="submit">Analisar</button>
                <?php if ($termoBusca): ?>
                    <a href="index.php" class="btn-link btn-secondary">Limpar</a>
                <?php endif; ?>
            </form>
        </div>
        <div id="contadorBusca"></div>

        <?php if ($termoBusca && $estatisticas && $estatisticas['minimo']): ?>

            <div class="analise-grid">
                <div class="box-compra">
                    <span class="titulo-box">Análise de custo</span>
                    <div class="stats-row">
                        <div><small>Mínimo</small>
                            <div class="valor-grande" style="color:#198754">R$
                                <?= number_format($estatisticas['minimo'], 2, ',', '.') ?>
                            </div>
                        </div>
                        <div><small>Média</small>
                            <div class="valor-grande">R$ <?= number_format($estatisticas['media'], 2, ',', '.') ?></div>
                        </div>
                        <div><small>Máximo</small>
                            <div class="valor-grande" style="color:#dc3545">R$
                                <?= number_format($estatisticas['maximo'], 2, ',', '.') ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="box-venda">
                    <span class="titulo-box">Sugestão de venda</span>
                    <div class="stats-row">
                        <div>
                            <small>Promo <strong>(30%)</strong></small>
                            <div class="valor-grande">R$ <?= number_format($estatisticas['media'] * 1.3, 2, ',', '.') ?>
                            </div>
                        </div>
                        <div>
                            <small>Padrão <strong>(60%)</strong></small>
                            <div class="valor-grande" style="color:#0d6efd">R$
                                <?= number_format($estatisticas['media'] * 1.6, 2, ',', '.') ?>
                            </div>
                        </div>
                        <div>
                            <small>Premium <strong>(100%)</strong></small>
                            <div class="valor-grande">R$ <?= number_format($estatisticas['media'] * 2.0, 2, ',', '.') ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <?php if (count($dadosGrafico) > 1): ?>
                <div style="margin-bottom: 30px; height: 200px;">
                    <canvas id="meuGrafico"></canvas>
                </div>
            <?php endif; ?>

            <?php if (!empty($top5)): ?>
                <h3 style="margin-top:20px;">Melhores preços encontrados</h3>
                <div class="podio-container">

                    <?php if (isset($top5[0])): ?>
                        <div class="card-ouro">
                            <h3>Melhor preço</h3>
                            <div class="preco-campeao">R$ <?= number_format($top5[0]['preco'], 2, ',', '.') ?></div>
                            <div style="font-weight:600; margin-bottom:5px;"><?= e($top5[0]['produto']) ?></div>

                            <div class="muted">
                                <?= e($top5[0]['local']) ?>
                                <span>(<?= dataBr($top5[0]['data_importacao']) ?>)</span>
                            </div>

                            <?php if (!empty($top5[0]['chave'])): ?>
                                <div style="margin-top:10px;">
                                    <button onclick="copiarChave('<?= e($top5[0]['chave']) ?>')" class="btn-acao btn-copiar">
                                        <i class="far fa-copy"></i> Copiar Chave
                                    </button>
                                    <a href="https://app.sefa.pa.gov.br/consulta-nfce/#/consulta?chave=<?= urlencode($top5[0]['chave']) ?>"
                                        target="_blank" class="btn-acao btn-sefa">
                                        <i class="fas fa-external-link-alt"></i> Ver Nota
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <?php for ($i = 1; $i < count($top5); $i++): ?>
                        <div class="card-lista">
                            <div style="flex:1">
                                <span class="rank-badge"><?= $i + 1 ?></span>
                                <b><?= e($top5[$i]['local']) ?></b>
                                <br><small class="muted" style="margin-left:30px;"
                                    title="<?= e($top5[$i]['produto']) ?>"><?= e(mb_strimwidth($top5[$i]['produto'], 0, 40, "...")) ?></small>
                            </div>
                            <div style="text-align:center; padding: 0 15px;">
                                <small class="muted">Emissão</small><br>
                                <b><?= dataBr($top5[$i]['data_emissao']) ?></b>
                            </div>
                            <div style="text-align:right">
                                <div style="font-weight:bold; font-size:1.1em;">R$
                                    <?= number_format($top5[$i]['preco'], 2, ',', '.') ?>
                                </div>
                                <?php if (!empty($top5[$i]['chave'])): ?>
                                    <button onclick="copiarChave('<?= e($top5[$i]['chave']) ?>')" class="btn-acao btn-copiar"
                                        style="margin-top:5px;">
                                        <i class="far fa-copy"></i>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endfor; ?>

                </div>
            <?php endif; ?>
        <?php elseif ($termoBusca): ?>
            <p style="text-align:center; padding:20px; color:#666">Nenhum produto encontrado.</p>
        <?php endif; ?>

        <h3>Histórico</h3>
        <div class="table-responsive">
            <table id="tabelaHistorico">
                <thead>
                    <tr>
                        <?php
                        $linkCodigo = buildSortLink('codigo_barras', $sort, $dir, $termoBusca);
                        $linkEmissao = buildSortLink('data_emissao', $sort, $dir, $termoBusca);
                        $linkLocal = buildSortLink('local', $sort, $dir, $termoBusca);
                        $linkProduto = buildSortLink('produto', $sort, $dir, $termoBusca);
                        $linkPreco = buildSortLink('preco', $sort, $dir, $termoBusca);
                        $linkVenda = buildSortLink('preco_venda', $sort, $dir, $termoBusca);
                        ?>
                        <th style="width: 130px;"><a href="<?= $linkCodigo['url'] ?>"
                                style="color:white; text-decoration:none;">QR Code <?= $linkCodigo['icon'] ?></a></th>
                        <th style="width: 120px; text-align: center;"><a href="<?= $linkEmissao['url'] ?>"
                                style="color:white; text-decoration:none;">Data Emissão <?= $linkEmissao['icon'] ?></a>
                        </th>
                        <th><a href="<?= $linkLocal['url'] ?>" style="color:white; text-decoration:none;">Local
                                <?= $linkLocal['icon'] ?></a></th>
                        <th><a href="<?= $linkProduto['url'] ?>" style="color:white; text-decoration:none;">Produto
                                <?= $linkProduto['icon'] ?></a></th>
                        <th><a href="<?= $linkPreco['url'] ?>" style="color:white; text-decoration:none;">Valor
                                Compra<?= $linkPreco['icon'] ?></a></th>
                        <th><a href="<?= $linkVenda['url'] ?>" style="color:white; text-decoration:none;">Valor
                                Venda<?= $linkVenda['icon'] ?></a></th>
                        <th>Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($listaProdutos as $item): ?>
                        <?php $codigoBarras = (string) ($item['codigo_barras'] ?: ($item['codigo_barras_cadastro'] ?? '')); ?>
                        <tr data-busca="<?= e(mb_strtolower((string) $item['produto'] . ' ' . (string) $item['local'] . ' ' . $codigoBarras . ' ' . (string) $item['chave'])) ?>">
                            <td>
                                <?php if ($codigoBarras !== ''): ?>
                                    <span class="cb"><span class="qr" data-qr="<?= e($codigoBarras) ?>"></span><span><?= e($codigoBarras) ?></span></span>
                                <?php else: ?>
                                    <span style="color:#ccc;">--</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align: center;"><?= dataBr($item['data_emissao']) ?></td>
                            <td style="font-size: 0.9em;" title="<?= e($item['local']) ?>"><?= e(mb_strimwidth((string) $item['local'], 0, 20, "...")) ?></td>
                            <td>
                                <a href="?busca=<?= urlencode((string) $item['produto']) ?>" class="link-produto" title="<?= e($item['produto']) ?>">
                                    <?= e(mb_strimwidth((string) $item['produto'], 0, 30, "...")) ?> <i class="fas fa-search"
                                        style="font-size:0.8em"></i>
                                </a>
                            </td>
                            <td style="color:#28a747; font-weight:bold;">R$ <?= number_format((float) $item['preco'], 2, ',', '.') ?></td>
                            <td style="color:#28a747; font-weight:bold;">
                                <?php if ((float) $item['preco_venda'] > 0): ?>
                                    R$ <?= number_format((float) $item['preco_venda'], 2, ',', '.') ?>
                                <?php else: ?>
                                    <span style="color:#ccc; font-weight:normal;" title="Sem preço de venda cadastrado">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($item['chave'])): ?>
                                    <button onclick="copiarChave('<?= e($item['chave']) ?>')" class="btn-acao btn-copiar" title="Copiar chave"><i
                                            class="far fa-copy"></i></button>
                                    <a href="https://app.sefa.pa.gov.br/consulta-nfce/#/consulta?chave=<?= urlencode($item['chave']) ?>"
                                        target="_blank" rel="noopener" class="btn-acao btn-sefa" title="Ver nota na SEFA"><i class="fas fa-external-link-alt"></i></a>
                                <?php else: ?>
                                    <span style="color:#ccc;">--</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($listaProdutos)): ?>
                        <tr data-busca=""><td colspan="7" style="text-align:center; color:#666; padding:20px;">Nenhuma compra encontrada.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <script>
        <?php if ($termoBusca && count($dadosGrafico) > 0): ?>
            const ctx = document.getElementById('meuGrafico').getContext('2d');
            new Chart(ctx, {
                type: 'line',
                data: {
                    labels: <?= json_encode($labelsGrafico) ?>,
                    datasets: [{ label: 'Preço', data: <?= json_encode($dadosGrafico) ?>, borderColor: '#007bff', backgroundColor: 'rgba(0,123,255,0.1)', fill: true }]
                },
                options: { responsive: true, maintainAspectRatio: false }
            });
        <?php endif; ?>

        function copiarChave(chave) {
            navigator.clipboard.writeText(chave).then(() => { alert('Chave copiada.'); }).catch(err => { prompt("Copie:", chave); });
        }

        function aplicarTema(tema) {
            const dark = tema === 'dark';
            document.body.classList.toggle('dark', dark);
            const btn = document.getElementById('btnTema');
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

        function normalizarBusca(texto) {
            return String(texto)
                .normalize('NFD')
                .replace(/[\u0300-\u036f]/g, '')
                .toLowerCase()
                .trim();
        }

        function filtrarHistorico() {
            const termo = normalizarBusca(document.getElementById('buscaProduto').value);
            const linhas = document.querySelectorAll('#tabelaHistorico tbody tr[data-busca]');
            let visiveis = 0;

            linhas.forEach(linha => {
                const texto = normalizarBusca(linha.dataset.busca);
                const mostrar = termo === '' || texto.includes(termo);
                linha.style.display = mostrar ? '' : 'none';
                if (mostrar) visiveis++;
            });

            const contador = document.getElementById('contadorBusca');
            contador.textContent = termo === '' ? '' : `${visiveis} de ${linhas.length} compras visíveis`;
        }

        document.getElementById('buscaProduto').addEventListener('input', filtrarHistorico);
        filtrarHistorico();


        let importando = false;

        function iniciarImportacao() {
            const modal = document.getElementById('modalLog');
            const saida = document.getElementById('consoleSaida');
            const botao = document.getElementById('btnImportar');

            if (importando) { modal.style.display = 'block'; return; } // já em andamento: só reabre o console
            importando = true;
            botao.disabled = true;
            botao.style.opacity = '0.6';
            const liberarBotao = () => { importando = false; botao.disabled = false; botao.style.opacity = ''; };

            modal.style.display = 'block';
            saida.innerHTML = '🔵 Iniciando script Selenium... Aguarde o navegador abrir.<br>';

            // Abre conexão com o PHP que executa o comando
            const evtSource = new EventSource("executar_importacao.php");

            evtSource.onmessage = function (event) {
                if (event.data === "END") {
                    evtSource.close();
                    liberarBotao();
                    saida.innerHTML += "<br><b><span style='color:white'>🎉 PROCESSO CONCLUÍDO!</span></b> Reatualizando em 3s...";
                    setTimeout(() => { window.location.reload(); }, 3000);
                    return;
                }

                // Adiciona a linha no console e faz scroll para o final
                // Texto puro: a saída traz nomes de produtos vindos da nota
                saida.appendChild(document.createTextNode(event.data));
                saida.appendChild(document.createElement('br'));
                const logWindow = document.querySelector('.log-content');
                logWindow.scrollTop = logWindow.scrollHeight;
            };

            evtSource.onerror = function () {
                saida.innerHTML += "<br><span style='color:red'>🔴 Erro de conexão com o servidor.</span>";
                evtSource.close();
                liberarBotao();
            };
        }

        function fecharLog() {
            document.getElementById('modalLog').style.display = 'none';
        }

        let produtoAtualEstoque = "";

        // Abre o modal e busca os dados atuais do banco
        function abrirEstoque(nomeProduto) {
            produtoAtualEstoque = nomeProduto;
            document.getElementById('est_nome_produto').innerText = nomeProduto;
            document.getElementById('modalEstoque').style.display = 'block';

            // Limpa os campos enquanto carrega
            document.getElementById('est_preco').value = '';
            document.getElementById('est_qtd_atual').value = 'Carregando...';
            document.getElementById('est_movimento').value = '';

            fetch('api_estoque.php?acao=buscar&produto=' + encodeURIComponent(nomeProduto))
                .then(res => res.json())
                .then(data => {
                    document.getElementById('est_preco').value = data.preco_venda || '';
                    document.getElementById('est_qtd_atual').value = data.quantidade || '0';
                });
        }

        function fecharEstoque() {
            document.getElementById('modalEstoque').style.display = 'none';
        }

        // Salva as alterações
        function salvarEstoque(tipoOperacao) {
            const precoVenda = document.getElementById('est_preco').value;
            const qtdMovimento = document.getElementById('est_movimento').value;

            const dados = new FormData();
            dados.append('acao', 'salvar');
            dados.append('produto', produtoAtualEstoque);
            dados.append('preco_venda', precoVenda);
            dados.append('quantidade', qtdMovimento);
            dados.append('operacao', tipoOperacao);

            fetch('api_estoque.php', { method: 'POST', body: dados })
                .then(res => res.text())
                .then(resposta => {
                    alert('✅ Estoque atualizado com sucesso!');
                    abrirEstoque(produtoAtualEstoque); // Recarrega os dados na tela
                    document.getElementById('est_movimento').value = ''; // Limpa o input
                })
                .catch(err => alert('Erro ao salvar: ' + err));
        }
    </script>
</body>

</html>