<?php
/** Ações (AJAX) da tela de lançamentos do MEI. Sempre responde JSON: {ok: true, ...} ou {ok: false, erro}. */
require_once __DIR__ . '/nfe/LancamentosMei.php';

date_default_timezone_set('America/Sao_Paulo');
header('Content-Type: application/json; charset=utf-8');

function responder(array $dados): void
{
    echo json_encode($dados, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $lanc = new LancamentosMei();
    $acao = $_POST['acao'] ?? $_GET['acao'] ?? '';

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        switch ($acao) {
            case 'lancamento':
                $l = $lanc->lancamento((int) ($_GET['id'] ?? 0));
                responder($l ? ['ok' => true, 'lancamento' => $l] : ['ok' => false, 'erro' => 'Lançamento não encontrado.']);
                // no break
            case 'caixa_dia':
                $data = (string) ($_GET['data'] ?? date('Y-m-d'));
                responder(['ok' => true, 'pdv' => $lanc->vendasPdvDoDia($data), 'caixa' => $lanc->caixaDoDia($data)]);
                // no break
            default:
                responder(['ok' => false, 'erro' => 'Ação não reconhecida.']);
        }
    }

    switch ($acao) {
        case 'salvar_lancamento':
            $id = $lanc->salvarLancamento($_POST);
            responder(['ok' => true, 'id' => $id]);
            // no break
        case 'excluir_lancamento':
            $lanc->excluirLancamento((int) ($_POST['id'] ?? 0));
            responder(['ok' => true]);
            // no break
        case 'recategorizar':
            // Troca a categoria de vários lançamentos de uma vez (marca como escolha manual)
            $ids = array_filter(array_map('intval', explode(',', (string) ($_POST['ids'] ?? ''))));
            $cat = (int) ($_POST['categoria_id'] ?? 0);
            if (!$ids || $cat <= 0) {
                responder(['ok' => false, 'erro' => 'Selecione lançamentos e categoria.']);
            }
            $pdo = $lanc->pdo();
            $tipoCat = $pdo->prepare('SELECT tipo FROM mei_categorias WHERE id = ?');
            $tipoCat->execute([$cat]);
            $tipo = $tipoCat->fetchColumn();
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("UPDATE mei_lancamentos SET categoria_id = ?, manual = 1 WHERE tipo = ? AND id IN ($in)");
            $st->execute(array_merge([$cat, $tipo], $ids));
            responder(['ok' => true, 'alterados' => $st->rowCount(), 'ignorados' => count($ids) - $st->rowCount()]);
            // no break
        case 'importar_csv':
            if (empty($_FILES['arquivo']) || $_FILES['arquivo']['error'] !== UPLOAD_ERR_OK) {
                responder(['ok' => false, 'erro' => 'Envie o arquivo CSV.']);
            }
            $taxa = LancamentosMei::numero($_POST['taxa_cartao'] ?? 0);
            $lanc->salvarConfig('mei_taxa_cartao_media', $taxa);
            $res = $lanc->importarCsvInfinitePay($_FILES['arquivo']['tmp_name'], $taxa);
            responder(['ok' => true] + $res);
            // no break
        case 'reaplicar_regras':
            responder(['ok' => true, 'alterados' => $lanc->reaplicarRegras()]);
            // no break
        case 'salvar_categoria':
            responder(['ok' => true, 'id' => $lanc->salvarCategoria($_POST)]);
            // no break
        case 'salvar_regra':
            responder(['ok' => true, 'id' => $lanc->salvarRegra($_POST)]);
            // no break
        case 'excluir_regra':
            $lanc->excluirRegra((int) ($_POST['id'] ?? 0));
            responder(['ok' => true]);
            // no break
        case 'salvar_forma':
            responder(['ok' => true, 'id' => $lanc->salvarFormaPagamento($_POST)]);
            // no break
        default:
            responder(['ok' => false, 'erro' => 'Ação não reconhecida.']);
    }
} catch (InvalidArgumentException | RuntimeException $e) {
    responder(['ok' => false, 'erro' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    responder(['ok' => false, 'erro' => 'Erro interno: ' . $e->getMessage()]);
}
