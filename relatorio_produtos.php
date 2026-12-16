<?php
require 'vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

// Configurações do banco de dados
try {
    $pdo = new PDO('sqlite:meus_precos.db');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Erro ao conectar com o banco de dados: " . $e->getMessage());
}

// Busca os produtos e o último preço de compra
$query = "
    SELECT p.nome_produto, p.preco_venda, p.codigo_barras,
           COALESCE((SELECT SUM(quantidade) FROM estoque_lotes WHERE nome_produto = p.nome_produto), 0) as estoque_total,
           (SELECT preco FROM compras WHERE produto = p.nome_produto ORDER BY data_emissao DESC, id DESC LIMIT 1) as valor_compra
    FROM estoque_produtos p
    ORDER BY p.nome_produto ASC
";
$stmt = $pdo->query($query);
$produtos = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Gera o HTML para o PDF
$html = '
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <title>Relatório de Produtos e Preços</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            font-size: 14px;
        }
        h2 {
            text-align: center;
            color: #333;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 20px;
        }
        th, td {
            border: 1px solid #ccc;
            padding: 8px;
            text-align: left;
        }
        th {
            background-color: #f2f2f2;
        }
        .valor-manual {
            width: 150px;
            text-align: right;
        }
        .preco {
            width: 120px;
            text-align: right;
        }
    </style>
</head>
<body>
    <h2>Relatório de Produtos para Precificação</h2>
    <table>
        <thead>
            <tr>
                
                <th>Produto</th>
                <th style="text-align:center; width:50px;">Qtd</th>
                <th class="preco">Valor de Compra</th>
                <th class="valor-manual">Valor a ser Vendido</th>
                <th>Cód. Barras</th>
            </tr>
        </thead>
        <tbody>';

if (count($produtos) > 0) {
    foreach ($produtos as $produto) {
        $valor_compra = $produto['valor_compra'] !== null ? 'R$ ' . number_format($produto['valor_compra'], 2, ',', '.') : '-';
        $preco_venda = (!empty($produto['preco_venda']) && $produto['preco_venda'] > 0) ? 'R$ ' . number_format($produto['preco_venda'], 2, ',', '.') : '';
        $codigo = !empty($produto['codigo_barras']) ? htmlspecialchars($produto['codigo_barras']) : '-';
        $qtd = $produto['estoque_total'];

        $html .= '<tr>
                    
                    <td>' . htmlspecialchars($produto['nome_produto']) . '</td>
                    <td style="text-align:center; font-weight:bold;">' . $qtd . '</td>
                    <td class="preco">' . $valor_compra . '</td>
                    <td class="valor-manual">' . $preco_venda . '</td>
                    <td style="font-size:12px; white-space:nowrap;">' . $codigo . '</td>
                  </tr>';
    }
} else {
    $html .= '<tr><td colspan="5" style="text-align:center;">Nenhum produto encontrado.</td></tr>';
}

$html .= '
        </tbody>
    </table>
</body>
</html>
';

// Instancia e configura o Dompdf
$options = new Options();
$options->set('defaultFont', 'Arial');
$options->set('isHtml5ParserEnabled', true);

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html);

// Configura o tamanho do papel e a orientação
$dompdf->setPaper('A4', 'portrait');

// Renderiza o HTML como PDF
$dompdf->render();

// Envia o PDF para o navegador
$dompdf->stream("relatorio_precos.pdf", ["Attachment" => false]);
