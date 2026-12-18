<?php
/** Cabeçalho, menu e estilos comuns às telas de notas fiscais e despesas. */

function h($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

function moeda($valor): string
{
    return 'R$ ' . number_format((float) $valor, 2, ',', '.');
}

function dataHoraBr(?string $valor, bool $hora = false): string
{
    $ts = $valor ? strtotime($valor) : false;
    return ($ts && $ts > 0) ? date($hora ? 'd/m/Y H:i' : 'd/m/Y', $ts) : '—';
}

function topoPagina(string $titulo, string $ativo): void
{
    $menu = [
        'index' => ['index.php', 'fa-chart-line', 'Preços'],
        'notas' => ['notas_fiscais.php', 'fa-file-invoice', 'Notas Fiscais'],
        'lancamentos' => ['lancamentos_mei.php', 'fa-book', 'Lançamentos MEI'],
        'despesas' => ['despesas_mei.php', 'fa-scale-balanced', 'Despesas & Limite MEI'],
        'estoque' => ['gestao_estoque.php', 'fa-boxes-stacked', 'Estoque'],
        'vendas' => ['vendas.php', 'fa-shopping-cart', 'Vendas (PDV)'],
        'api' => ['api_chaves.php', 'fa-key', 'API'],
    ];
    ?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h($titulo) ?> · My_mercado</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        body { font-family: 'Segoe UI', sans-serif; background: #f0f2f5; margin: 0; padding: 20px; color: #222; }
        .container { max-width: 1150px; margin: 0 auto; }
        .card { background: #fff; padding: 20px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,.08); margin-bottom: 20px; }
        h1 { font-size: 1.5em; margin: 0 0 16px; }
        h2 { font-size: 1.15em; margin: 0 0 14px; }
        .menu { display: flex; gap: 8px; flex-wrap: wrap; justify-content: center; margin-bottom: 20px; }
        .menu a { text-decoration: none; padding: 10px 16px; border-radius: 6px; background: #fff; color: #333; font-weight: 600; box-shadow: 0 1px 4px rgba(0,0,0,.08); }
        .menu a.ativo { background: #28a745; color: #fff; }
        .menu a:hover { background: #e9f7ee; }
        .menu a.ativo:hover { background: #218838; }
        label { display: block; font-size: .85em; font-weight: 600; color: #555; margin-bottom: 4px; }
        input, select, textarea { width: 100%; padding: 9px 10px; border: 1px solid #ccd; border-radius: 6px; font-size: 15px; font-family: inherit; background: #fff; }
        input:focus, select:focus, textarea:focus { outline: 2px solid #b6d4fe; border-color: #007bff; }
        .grade { display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); }
        .btn { display: inline-flex; align-items: center; gap: 6px; padding: 10px 18px; border: none; border-radius: 6px; cursor: pointer;
               font-weight: 600; font-size: 15px; text-decoration: none; color: #fff; background: #007bff; }
        .btn:hover { filter: brightness(.92); }
        .btn:disabled { opacity: .55; cursor: wait; }
        .btn-verde { background: #28a745; } .btn-cinza { background: #6c757d; } .btn-vermelho { background: #dc3545; }
        .btn-roxo { background: #6f42c1; } .btn-sm { padding: 5px 10px; font-size: 13px; }
        .btn-claro { background: #f1f3f5; color: #333; border: 1px solid #dee2e6; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th { background: #343a40; color: #fff; padding: 9px; text-align: left; font-weight: 600; }
        td { padding: 8px 9px; border-bottom: 1px solid #eee; vertical-align: middle; }
        tr:hover td { background: #fafbfc; }
        .num { text-align: right; white-space: nowrap; }
        .tag { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 12px; font-weight: 700; }
        .tag-cnpj { background: #e7f1ff; color: #0b5ed7; } .tag-cpf { background: #fff3cd; color: #997404; }
        .tag-resumo { background: #f8d7da; color: #842029; } .tag-cinza { background: #eee; color: #555; }
        .alerta { padding: 12px 14px; border-radius: 8px; margin: 12px 0; border: 1px solid; }
        .alerta-ok { background: #d1e7dd; border-color: #badbcc; color: #0f5132; }
        .alerta-erro { background: #f8d7da; border-color: #f5c2c7; color: #842029; }
        .alerta-aviso { background: #fff3cd; border-color: #ffecb5; color: #664d03; }
        .alerta-info { background: #cff4fc; border-color: #b6effb; color: #055160; }
        .abas { display: flex; gap: 4px; border-bottom: 2px solid #dee2e6; margin-bottom: 18px; flex-wrap: wrap; }
        .abas button { background: none; border: none; padding: 10px 16px; font-size: 15px; font-weight: 600; color: #666; cursor: pointer;
                       border-bottom: 3px solid transparent; margin-bottom: -2px; }
        .abas button.ativa { color: #28a745; border-bottom-color: #28a745; }
        .aba { display: none; } .aba.ativa { display: block; }
        .muted { color: #777; font-size: .88em; }
        .linha-acoes { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-top: 14px; }
        #modalLog { display: none; position: fixed; z-index: 1000; inset: 0; background: rgba(0,0,0,.8); }
        .log-content { background: #1e1e1e; color: #00ff00; margin: 5% auto; padding: 20px; width: 80%; max-width: 800px; height: 420px;
                       border-radius: 8px; font-family: 'Courier New', monospace; overflow-y: auto; border: 1px solid #444; font-size: 14px; }
        @media print { .menu, .nao-imprimir { display: none !important; } body { background: #fff; padding: 0; } .card { box-shadow: none; } }
    </style>
</head>
<body>
<div class="container">
    <nav class="menu nao-imprimir">
        <?php foreach ($menu as $chave => [$url, $icone, $rotulo]): ?>
            <a href="<?= $url ?>" class="<?= $chave === $ativo ? 'ativo' : '' ?>"><i class="fas <?= $icone ?>"></i> <?= $rotulo ?></a>
        <?php endforeach; ?>
    </nav>
<?php
}

function rodapePagina(): void
{
    echo "</div>\n</body>\n</html>\n";
}
