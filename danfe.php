<?php
/**
 * danfe.php?id=10&modelo=completo|cupom&formato=html|pdf[&baixar=1]
 * Gera a representação impressa da nota: HTML (pré-visualização/impressão) ou PDF (dompdf).
 */
require_once __DIR__ . '/nfe/Danfe.php';

date_default_timezone_set('America/Sao_Paulo');

$repo = new NotasRepositorio();
$d = Danfe::dados($repo, (int) ($_GET['id'] ?? 0));
if (!$d) {
    http_response_code(404);
    echo 'Nota não encontrada.';
    exit;
}

$modelo = $_GET['modelo'] ?? Danfe::modeloPadrao($d['row']);
if (!in_array($modelo, ['completo', 'cupom'], true)) {
    $modelo = 'completo';
}
$nomeBase = ($modelo === 'cupom' ? 'NFCe-' : 'DANFE-') . ($d['row']['chave'] ?: 'nota-' . $d['row']['id']);

if (($_GET['formato'] ?? 'html') === 'pdf') {
    try {
        $pdf = Danfe::pdf($d, $modelo);
    } catch (Throwable $e) {
        http_response_code(500);
        echo 'Falha ao gerar o PDF: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
        exit;
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (isset($_GET['baixar']) ? 'attachment' : 'inline') . '; filename="' . $nomeBase . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

header('Content-Type: text/html; charset=utf-8');
echo $modelo === 'cupom' ? Danfe::htmlCupom($d) : Danfe::htmlCompleto($d);
