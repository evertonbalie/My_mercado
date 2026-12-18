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
        $catalogo = new CatalogoProdutos($pdo);
        $catalogo->sincronizarDeCompras();
        // Regra: um código de barras = um produto. Se houver repetição, junta os cadastros
        // (estoque, compras e vendas vão para o que fica) e o índice único passa a bloquear novas.
        if (!$catalogo->eanUnicoAtivo()) {
            $catalogo->juntarPorCodigoBarras();
        }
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

    // ---------- Ficha do produto (histórico de preços, vendas, sugestão de preço)
    if ($acao === 'produto_detalhe') {
        $st = $pdo->prepare("SELECT p.id, p.nome_produto, p.codigo_barras, p.preco_venda,
                COALESCE((SELECT SUM(quantidade) FROM estoque_lotes WHERE nome_produto = p.nome_produto), 0) AS estoque
            FROM estoque_produtos p WHERE p.id = ?");
        $st->execute([(int) ($_GET['id'] ?? 0)]);
        $prod = $st->fetch(PDO::FETCH_ASSOC);
        if (!$prod) {
            echo json_encode(['status' => 'erro', 'msg' => 'Produto não encontrado.']);
            exit;
        }
        $hist = $pdo->prepare("SELECT COALESCE(data_emissao, data_importacao) AS data, local, preco, quantidade, unidade
            FROM compras WHERE produto = ? ORDER BY COALESCE(data_emissao, data_importacao) DESC, id DESC LIMIT 30");
        $hist->execute([$prod['nome_produto']]);
        $historico = $hist->fetchAll(PDO::FETCH_ASSOC);
        $precos = array_map('floatval', array_column($historico, 'preco'));
        $ultimos = array_slice($precos, 0, 5);
        $vend = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN date(data_venda) >= date('now', '-30 days') THEN quantidade END), 0) AS qtd30,
                COALESCE(SUM(CASE WHEN date(data_venda) >= date('now', '-30 days') THEN valor_total END), 0) AS valor30,
                MAX(data_venda) AS ultima, COUNT(*) AS total FROM vendas WHERE nome_produto = ?");
        $vend->execute([$prod['nome_produto']]);
        echo json_encode([
            'status' => 'ok',
            'produto' => $prod,
            'historico' => $historico,
            'resumo' => [
                'ultimo' => $precos[0] ?? null,
                'medio' => $ultimos ? round(array_sum($ultimos) / count($ultimos), 4) : null,
                'minimo' => $precos ? min($precos) : null,
                'maximo' => $precos ? max($precos) : null,
                'compras' => count($precos),
            ],
            'vendas' => $vend->fetch(PDO::FETCH_ASSOC),
            'margem_padrao' => (float) ($config['margem_padrao'] ?? 30),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($acao === 'salvar_produto') {
        $id = (int) ($_POST['id'] ?? 0);
        $st = $pdo->prepare('SELECT * FROM estoque_produtos WHERE id = ?');
        $st->execute([$id]);
        $prod = $st->fetch(PDO::FETCH_ASSOC);
        if (!$prod) {
            echo json_encode(['status' => 'erro', 'msg' => 'Produto não encontrado.']);
            exit;
        }
        $nome = mb_strtoupper(preg_replace('/\s+/', ' ', trim((string) ($_POST['nome_produto'] ?? ''))) ?? '', 'UTF-8');
        $codigo = preg_replace('/\s+/', '', (string) ($_POST['codigo_barras'] ?? '')) ?? '';
        $preco = (float) str_replace(',', '.', (string) ($_POST['preco_venda'] ?? '0'));
        if ($nome === '') {
            echo json_encode(['status' => 'erro', 'msg' => 'Informe o nome do produto.']);
            exit;
        }
        // Código de barras de outro produto: não pode duplicar, oferece juntar os cadastros
        if ($codigo !== '') {
            $dono = $pdo->prepare('SELECT id, nome_produto FROM estoque_produtos WHERE codigo_barras = ? AND id <> ?');
            $dono->execute([$codigo, $id]);
            if ($d = $dono->fetch(PDO::FETCH_ASSOC)) {
                echo json_encode(['status' => 'conflito', 'dono' => $d,
                    'msg' => "O código {$codigo} já pertence a \"{$d['nome_produto']}\". Um código de barras só pode ter um cadastro."], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }
        try {
            if ($nome !== $prod['nome_produto']) {
                // Renomeia levando estoque, compras e vendas junto (o nome antigo fica lembrado p/ próximas notas)
                $catalogo->juntar($id, [], $nome);
            }
            $estoque->definirCodigoBarras($nome, $codigo);
            $estoque->definirPrecoVenda($nome, $preco);
            echo json_encode(['status' => 'sucesso', 'msg' => 'Produto salvo.']);
        } catch (InvalidArgumentException | DomainException $e) {
            echo json_encode(['status' => 'erro', 'msg' => $e->getMessage()]);
        }
        exit;
    }

    if ($acao === 'juntar_produto') {
        try {
            $r = $catalogo->juntar((int) ($_POST['manter_id'] ?? 0), [(int) ($_POST['juntar_id'] ?? 0)]);
            echo json_encode(['status' => 'sucesso', 'msg' => "Cadastros juntados em \"{$r['nome']}\" ({$r['compras']} compra(s) e {$r['vendas']} venda(s) movidas)."], JSON_UNESCAPED_UNICODE);
        } catch (InvalidArgumentException $e) {
            echo json_encode(['status' => 'erro', 'msg' => $e->getMessage()]);
        }
        exit;
    }

    if ($acao === 'excluir_produto') {
        $id = (int) ($_POST['id'] ?? 0);
        $st = $pdo->prepare("SELECT p.nome_produto,
                (SELECT COUNT(*) FROM compras WHERE produto = p.nome_produto) AS compras,
                (SELECT COUNT(*) FROM vendas WHERE nome_produto = p.nome_produto) AS vendas,
                COALESCE((SELECT SUM(quantidade) FROM estoque_lotes WHERE nome_produto = p.nome_produto), 0) AS estoque
            FROM estoque_produtos p WHERE p.id = ?");
        $st->execute([$id]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) {
            echo json_encode(['status' => 'erro', 'msg' => 'Produto não encontrado.']);
        } elseif ($p['compras'] > 0 || $p['vendas'] > 0 || (float) $p['estoque'] != 0) {
            echo json_encode(['status' => 'erro', 'msg' => "Este produto tem {$p['compras']} compra(s), {$p['vendas']} venda(s) e estoque {$p['estoque']}. Para não perder o histórico, use \"Juntar com outro produto\" em vez de excluir."], JSON_UNESCAPED_UNICODE);
        } else {
            $pdo->prepare('DELETE FROM estoque_lotes WHERE nome_produto = ?')->execute([$p['nome_produto']]);
            $pdo->prepare('DELETE FROM estoque_produtos WHERE id = ?')->execute([$id]);
            echo json_encode(['status' => 'sucesso', 'msg' => 'Produto excluído.']);
        }
        exit;
    }

    // Preço em grupo: [{id, preco}, ...] numa transação
    if ($acao === 'preco_grupo') {
        $itens = json_decode((string) ($_POST['itens'] ?? '[]'), true);
        if (!is_array($itens) || !$itens) {
            echo json_encode(['status' => 'erro', 'msg' => 'Nenhum produto selecionado.']);
            exit;
        }
        $up = $pdo->prepare('UPDATE estoque_produtos SET preco_venda = ? WHERE id = ?');
        $n = 0;
        $pdo->beginTransaction();
        foreach ($itens as $i) {
            $preco = round((float) ($i['preco'] ?? -1), 2);
            if ($preco < 0) {
                continue;
            }
            $up->execute([$preco, (int) ($i['id'] ?? 0)]);
            $n += $up->rowCount();
        }
        $pdo->commit();
        echo json_encode(['status' => 'sucesso', 'msg' => "Preço atualizado em {$n} produto(s).", 'alterados' => $n]);
        exit;
    }

    if ($acao === 'salvar_margem') {
        $m = max(0, min(1000, (float) str_replace(',', '.', (string) ($_POST['margem'] ?? '30'))));
        $pdo->prepare("INSERT INTO configuracoes (chave, valor) VALUES ('margem_padrao', ?) ON CONFLICT(chave) DO UPDATE SET valor = excluded.valor")->execute([$m]);
        echo json_encode(['status' => 'sucesso']);
        exit;
    }

    if ($acao === 'buscar_codigo') {
        $codigo = $_GET['codigo'] ?? '';
        $colunasBusca = 'p.*, COALESCE((SELECT SUM(quantidade) FROM estoque_lotes WHERE nome_produto = p.nome_produto), 0) as estoque_total';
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
        $produto = $prod;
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
    SELECT p.id, p.nome_produto, p.codigo_barras, p.preco_venda,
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
            color: var(--muted);
        }
        .qr svg, .qr img { width: 44px; height: 44px; display: block; background: #fff; border: 1px solid #d1d5db; border-radius: 4px; }
        /* QR em destaque: contorno no original e cópia 60% maior AO LADO (o ponteiro não cobre a leitura) */
        .qr { display: inline-block; position: relative; cursor: zoom-in; }
        .qr:hover svg, .qr:hover img { box-shadow: 0 0 0 3px #2563eb; }
        #qrZoom { position: fixed; z-index: 2100; display: none; pointer-events: none; background: #fff; padding: 8px; border-radius: 8px;
                  box-shadow: 0 0 0 3px #2563eb, 0 10px 28px rgba(0,0,0,.5); text-align: center; }
        #qrZoom svg { display: block; width: 70px; height: 70px; } /* 44px x 1,6 */
        #qrZoom span { display: block; margin-top: 4px; font: 11px 'Courier New', monospace; color: #111; letter-spacing: .04em; }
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

        /* Ficha do produto e tooltip de histórico */
        #tabelaEstoque tbody tr { cursor: pointer; }
        #tipHist { position: fixed; z-index: 2000; display: none; pointer-events: none; width: 320px; background: var(--surface); color: var(--text);
                   border: 1px solid var(--border); border-radius: 10px; box-shadow: 0 8px 24px rgba(0,0,0,.35); padding: 10px 12px; font-size: 13px; }
        #tipHist h5 { margin: 0 0 6px; font-size: 13px; }
        #tipHist table { font-size: 12px; } #tipHist td { padding: 3px 4px; border-bottom: 1px dashed var(--border); }
        .mini { display: flex; gap: 10px; flex-wrap: wrap; margin: 4px 0 6px; color: var(--muted); font-size: 12px; }
        .mini b { color: var(--text); }
        .modal-prod { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.55); z-index: 1500; overflow-y: auto; padding: 24px 10px; }
        .modal-prod.aberto { display: block; }
        .modal-prod .ficha { max-width: 760px; margin: 0 auto; background: var(--surface); color: var(--text); border: 1px solid var(--border); border-radius: 12px; padding: 18px; }
        .ficha h3 { margin: 0 0 12px; display: flex; justify-content: space-between; gap: 10px; align-items: center; }
        .ficha .grade2 { display: grid; grid-template-columns: 2fr 1fr; gap: 10px; }
        .ficha .grade3 { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
        .ficha label { display: block; font-size: 12px; font-weight: 600; color: var(--muted); margin-bottom: 4px; }
        .ficha input, .ficha select { width: 100%; padding: 9px 10px; border: 1px solid var(--border); border-radius: 6px; background: var(--surface-2); color: var(--text); font-size: 15px; }
        .ficha .secao { margin-top: 16px; padding-top: 12px; border-top: 1px solid var(--border); }
        .ficha .secao h4 { margin: 0 0 8px; font-size: 14px; }
        .ficha .cards { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; }
        .ficha .cards div { background: var(--surface-2); border-radius: 8px; padding: 8px; text-align: center; font-size: 12px; color: var(--muted); }
        .ficha .cards b { display: block; font-size: 16px; color: var(--text); }
        .ficha .btns { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 10px; }
        .ficha .btn { padding: 9px 14px; border: none; border-radius: 6px; cursor: pointer; font-weight: 700; color: #fff; }
        .b-verde { background: #16a34a; } .b-vermelho { background: #dc2626; } .b-amarelo { background: #eab308; color: #222 !important; }
        .b-azul { background: #2563eb; } .b-cinza { background: #4b5563; } .b-roxo { background: #7c3aed; }
        .sugestao { font-size: 13px; color: var(--muted); margin-top: 6px; }
        .sugestao a { color: var(--primary); cursor: pointer; font-weight: 700; }
        .hist-wrap { max-height: 220px; overflow-y: auto; }
        @media (max-width: 640px) { .ficha .grade2, .ficha .grade3 { grid-template-columns: 1fr; } .ficha .cards { grid-template-columns: repeat(2, 1fr); } }

        /* Etiquetas */
        #barraEtq { position: fixed; left: 50%; bottom: 18px; transform: translateX(-50%); z-index: 1400; display: none; gap: 8px; align-items: center;
                    background: #1e3a8a; color: #fff; padding: 10px 14px; border-radius: 12px; box-shadow: 0 8px 24px rgba(0,0,0,.4); flex-wrap: wrap; justify-content: center; max-width: 95vw; }
        #barraEtq button { border: none; border-radius: 8px; padding: 8px 12px; font-weight: 700; cursor: pointer; }
        .etq-modo { display: flex; gap: 10px; margin-bottom: 12px; flex-wrap: wrap; }
        .etq-modo label { flex: 1; min-width: 200px; border: 2px solid var(--border); border-radius: 10px; padding: 10px 12px; cursor: pointer; color: var(--text); font-size: 14px; }
        .etq-modo label:has(input:checked) { border-color: #2563eb; background: rgba(37, 99, 235, .12); }
        .etq-modo small { display: block; color: var(--muted); font-weight: 400; margin-top: 2px; }
        #etqLinhas td { padding: 4px; } #etqLinhas input { padding: 6px 8px; font-size: 14px; }
        #etqLinhas td:last-child { width: 36px; }

        /* Correções de layout */
        *, *::before, *::after { box-sizing: border-box; }
        .layout-grid > * { min-width: 0; }
        .linha-scan { display: flex; gap: 10px; margin-bottom: 15px; }
        .linha-scan .btn-scan { flex: 2; width: auto; }
        .linha-scan .btn-celular { flex: 1; min-width: 0; }
        .campo, .campo-leitura { padding: 10px; border: 1px solid var(--border); border-radius: 6px; font-size: 15px; background: var(--surface); color: var(--text); }
        .campo-leitura, .form-group input.campo-leitura { background: var(--surface-2); color: var(--text); }
        #boxAcoes .layout-grid { grid-template-columns: 1fr 1fr; }
        #tabelaEstoque td { padding: 6px 10px; }
        #tabelaEstoque .td-nome { color: var(--text); overflow-wrap: anywhere; }
        #tabelaEstoque td:nth-child(n+4):nth-child(-n+6) { white-space: nowrap; }
        #tabelaEstoque th:first-child, #tabelaEstoque td:first-child { width: 34px; text-align: center; }
        .chk-etq { width: 18px; height: 18px; cursor: pointer; accent-color: #2563eb; }
        #tabelaEstoque tr.marcado td { background: rgba(37, 99, 235, .14); }
        @media (max-width: 768px) {
            body { padding: 8px; }
            .container { padding: 12px; }
            .action-buttons { flex-wrap: wrap; }
            .btn-action { font-size: 1em; min-width: 140px; }
            #tabelaEstoque th:nth-child(2), #tabelaEstoque td:nth-child(2),
            #tabelaEstoque th:nth-child(5), #tabelaEstoque td:nth-child(5) { display: none; } /* QR e último custo */
            #tabelaEstoque { font-size: 13px; }
            #tabelaEstoque th, #tabelaEstoque td { padding: 6px 4px; }
            #tabelaEstoque .btn-selecionar { padding: 6px 8px; }
            #tabelaEstoque th { white-space: nowrap; }
            details > div { grid-template-columns: 1fr !important; }
            details > div > div { grid-column: auto !important; grid-template-columns: 1fr !important; }
        }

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
                <div class="linha-scan">
                    <button class="btn-scan" id="btnStartScan" onclick="iniciarScanner()" style="margin-bottom:0;"><i class="fas fa-camera"></i> Câmera</button>
                    <a href="scan_celular.php" target="_blank" class="btn-celular" style="padding: 15px; background: #28a745; color: white; text-decoration: none; border-radius: 5px; text-align: center; font-weight: bold; font-size: 1.1em;"><i class="fas fa-mobile-alt"></i> Celular</a>
                </div>
                <div id="reader"></div>
                <div style="margin-top: 15px; display:flex; gap:10px;">
                    <input type="text" id="codigoManual" placeholder="EAN ou Código"
                        class="campo" style="flex:1; min-width:0;">
                    <button onclick="processarCodigo(document.getElementById('codigoManual').value)"
                        style="padding:10px 15px; background:#007bff; color:white; border:none; border-radius:5px; cursor:pointer;"><i
                            class="fas fa-search"></i></button>
                </div>

                <div id="divVincular"
                    style="display:none; margin-top:20px; padding:15px; background:#fff3cd; border:1px solid #ffeeba; border-radius:5px;">
                    <h4 style="margin-top:0; color:#856404;">Código Desconhecido</h4>
                    <p style="color:#533f03;">O código <b id="lblNovoCodigo"></b> pertence a qual produto?</p>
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
                        class="campo-leitura" style="font-weight:bold;">
                </div>

                <div class="form-group">
                    <label>Código (QR)</label>
                    <div style="display:flex; gap:10px;">
                        <input type="text" id="prodCodigoBarras" placeholder="Escanear ou digitar EAN" style="border: 2px solid #007bff; flex:1;">
                        <button onclick="salvarApenasCodigo()" style="background:#007bff; color:white; border:none; padding:10px; border-radius:5px; cursor:pointer;" title="Salvar apenas o código"><i class="fas fa-save"></i></button>
                    </div>
                </div>

                <div class="layout-grid" style="margin-top:0; gap:10px; grid-template-columns: 1fr 1fr;">
                    <div class="form-group"><label>Preço Venda</label><input type="number" id="prodPreco" step="0.01">
                    </div>
                    <div class="form-group"><label>Estoque atual</label><input type="number" id="prodEstoque"
                            readonly class="campo-leitura" style="text-align:center; font-weight:bold;"></div>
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

        <div class="box" style="margin-top: 20px;">
            <input type="text" id="filtroNome" class="search-bar" oninput="salvarEFiltrar()"
                placeholder="🔍 Pesquisar produto (filtra ao digitar)...">
            <div style="overflow-x: auto;">
                <table id="tabelaEstoque">
                    <thead>
                        <tr>
                            <th title="Marcar todos os produtos visíveis"><input type="checkbox" class="chk-etq" id="chkTodos" onclick="marcarTodos(this.checked)"></th>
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
                            $corQtd = $qtd < 0 ? '#dc3545' : ($qtd == 0 ? 'var(--muted)' : 'var(--text)');
                            ?>
                            <tr data-id="<?= (int) $p['id'] ?>" data-nome="<?= htmlspecialchars($p['nome_produto'], ENT_QUOTES) ?>" data-preco="<?= (float) $p['preco_venda'] ?>" data-custo="<?= $p['ultimo_custo'] !== null ? (float) $p['ultimo_custo'] : '' ?>" data-ean="<?= htmlspecialchars((string) $p['codigo_barras'], ENT_QUOTES) ?>" data-busca="<?= htmlspecialchars(mb_strtolower($p['nome_produto'] . ' ' . ($p['codigo_barras'] ?? '')), ENT_QUOTES, 'UTF-8') ?>">
                                <td><input type="checkbox" class="chk-etq chk-linha" value="<?= (int) $p['id'] ?>" title="Selecionar para imprimir etiqueta"></td>
                                <td><?php $temCodigo = !empty($p['codigo_barras']); /* QR: código de barras; sem código, o nome do produto */ ?><span class="cb"><span class="qr" data-qr="<?= htmlspecialchars($temCodigo ? $p['codigo_barras'] : $p['nome_produto'], ENT_QUOTES) ?>"></span><span<?= $temCodigo ? '' : ' class="muted" title="Sem código de barras: o QR contém o nome do produto"' ?>><?= $temCodigo ? htmlspecialchars($p['codigo_barras']) : 'QR = nome' ?></span></span></td>
                                <td class="td-nome" style="font-weight: 500;"><?= htmlspecialchars($p['nome_produto']) ?></td>
                                <td style="text-align:right; font-weight:bold; color:<?= $corQtd ?>;"><?= qtdBr($qtd) ?></td>
                                <td style="text-align:right;"><?= $p['ultimo_custo'] !== null ? 'R$ ' . number_format($p['ultimo_custo'], 2, ',', '.') : '-' ?></td>
                                <td style="text-align:right;">R$ <?= number_format((float) $p['preco_venda'], 2, ',', '.') ?></td>
                                <td style="text-align:center;">
                                    <button class="btn-selecionar" title="Editar produto" onclick="abrirProduto(<?= (int) $p['id'] ?>)"><i class="fas fa-edit"></i></button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div id="tipHist"></div>
    <div id="qrZoom"></div>

    <div class="modal-prod" id="modalProduto" onclick="if (event.target === this) fecharProduto()">
        <div class="ficha">
            <h3><span><i class="fas fa-box"></i> Editar produto</span><button class="btn b-cinza" onclick="fecharProduto()">✕</button></h3>
            <input type="hidden" id="fpId">
            <div class="grade2">
                <div><label>Nome do produto</label><input id="fpNome"></div>
                <div><label>Código de barras (único)</label><input id="fpCodigo" inputmode="numeric" placeholder="EAN"></div>
            </div>

            <div class="secao">
                <h4><i class="fas fa-tag"></i> Preço de venda</h4>
                <div class="grade3">
                    <div><label>Preço de venda (R$)</label><input id="fpPreco" inputmode="decimal" oninput="atualizarMargem()"></div>
                    <div><label>Margem desejada (%)</label><input id="fpMargem" inputmode="decimal" oninput="atualizarSugestao()"></div>
                    <div><label>Margem atual</label><input id="fpMargemAtual" readonly></div>
                </div>
                <div class="sugestao" id="fpSugestao"></div>
            </div>

            <div class="secao">
                <h4><i class="fas fa-chart-line"></i> Histórico de preços de compra</h4>
                <div class="cards" id="fpCards"></div>
                <div id="fpGrafico" style="margin-top:8px"></div>
                <div class="hist-wrap"><table id="fpHist"></table></div>
            </div>

            <div class="secao">
                <h4><i class="fas fa-boxes-stacked"></i> Estoque <span id="fpEstoque" style="font-weight:400"></span></h4>
                <div class="grade3">
                    <div><label>Quantidade</label><input id="fpQtd" inputmode="decimal" value="1"></div>
                    <div style="grid-column: span 2; display:flex; gap:8px; align-items:end; flex-wrap:wrap">
                        <button class="btn b-verde" onclick="movimentarFicha('entrada')">+ Entrada</button>
                        <button class="btn b-vermelho" onclick="movimentarFicha('saida')">− Baixa</button>
                        <button class="btn b-amarelo" onclick="movimentarFicha('ajuste')">= Ajustar</button>
                    </div>
                </div>
                <div class="sugestao" id="fpVendas"></div>
            </div>

            <div class="secao">
                <h4><i class="fas fa-screwdriver-wrench"></i> Outras opções</h4>
                <div class="grade2">
                    <div><label>Juntar com outro cadastro (o outro é apagado e o histórico vem para este)</label>
                        <input id="fpJuntar" list="listaProdutos" placeholder="Digite o nome do produto duplicado"></div>
                    <div style="display:flex; align-items:end"><button class="btn b-roxo" style="width:100%" onclick="juntarFicha()"><i class="fas fa-object-group"></i> Juntar</button></div>
                </div>
                <div class="btns">
                    <button class="btn b-verde" onclick="aplicarEmSabores()"><i class="fas fa-layer-group"></i> Aplicar este preço a outros sabores</button>
                    <button class="btn b-azul" onclick="imprimirEtiqueta()"><i class="fas fa-print"></i> Etiqueta de preço</button>
                    <button class="btn b-cinza" onclick="usarNoMovimentar()"><i class="fas fa-arrow-up"></i> Usar no painel de movimentação</button>
                    <button class="btn b-vermelho" onclick="excluirFicha()"><i class="fas fa-trash"></i> Excluir cadastro</button>
                </div>
            </div>

            <div class="btns" style="justify-content:flex-end; margin-top:18px">
                <button class="btn b-cinza" onclick="fecharProduto()">Cancelar</button>
                <button class="btn b-verde" onclick="salvarFicha()"><i class="fas fa-save"></i> Salvar alterações</button>
            </div>
        </div>
    </div>
    <div id="barraEtq">
        <b><i class="fas fa-tags"></i> <span id="etqQtd">0</span> selecionado(s)</b>
        <button style="background:#fff;color:#1e3a8a" onclick="abrirEtiquetas('individual')"><i class="fas fa-tag"></i> Individual</button>
        <button style="background:#facc15;color:#222" onclick="abrirEtiquetas('grupo')"><i class="fas fa-layer-group"></i> Grupo</button>
        <button style="background:#22c55e;color:#fff" onclick="abrirPrecoGrupo()"><i class="fas fa-dollar-sign"></i> Aplicar preço</button>
        <button style="background:transparent;color:#fff;border:1px solid rgba(255,255,255,.5)" onclick="limparSelecao()">Limpar</button>
    </div>

    <div class="modal-prod" id="modalEtq" onclick="if (event.target === this) this.classList.remove('aberto')">
        <div class="ficha">
            <h3><span><i class="fas fa-print"></i> Imprimir etiquetas de preço</span><button class="btn b-cinza" onclick="document.getElementById('modalEtq').classList.remove('aberto')">✕</button></h3>
            <div class="etq-modo">
                <label><input type="radio" name="etqModo" value="individual" onchange="modoEtq()"> <b>Individual</b><small>Uma etiqueta para cada produto</small></label>
                <label><input type="radio" name="etqModo" value="grupo" onchange="modoEtq()"> <b>Grupo</b><small>Vários produtos em uma única etiqueta (descrição, tipo/peso e valor)</small></label>
            </div>
            <div class="grade3" id="etqOpGrupo">
                <div style="grid-column: span 2"><label>Título da etiqueta</label><input id="etqTitulo" placeholder="Ex.: REFRIGERANTES"></div>
                <div><label>Tamanho</label><select id="etqTamGrupo"><option value="9">Pequena (9 cm)</option><option value="12" selected>Média (12 cm)</option><option value="18">Grande (18 cm)</option></select></div>
            </div>
            <div class="grade3" id="etqOpIndividual">
                <div><label>Cópias de cada</label><input id="etqCopias" type="number" min="1" value="1"></div>
                <div><label>Tamanho</label><select id="etqTamInd"><option value="5">Pequena (5 cm)</option><option value="6.5" selected>Média (6,5 cm)</option><option value="9">Grande (9 cm)</option></select></div>
                <div><label>Código</label><select id="etqQr"><option value="qr">QR code + número</option><option value="num">Só o número</option><option value="">Sem código</option></select></div>
            </div>
            <div class="secao">
                <h4>Produtos <span class="muted" style="font-weight:400">(edite o texto da etiqueta se quiser; não altera o cadastro)</span></h4>
                <div class="hist-wrap" style="max-height:340px">
                    <table id="etqLinhas"></table>
                </div>
            </div>
            <div class="btns" style="justify-content:flex-end; margin-top:16px">
                <button class="btn b-cinza" onclick="document.getElementById('modalEtq').classList.remove('aberto')">Cancelar</button>
                <button class="btn b-azul" onclick="imprimirEtiquetas()"><i class="fas fa-print"></i> Imprimir</button>
            </div>
        </div>
    </div>

    <div class="modal-prod" id="modalPreco" onclick="if (event.target === this) this.classList.remove('aberto')">
        <div class="ficha">
            <h3><span><i class="fas fa-dollar-sign"></i> Aplicar preço em grupo</span><button class="btn b-cinza" onclick="document.getElementById('modalPreco').classList.remove('aberto')">✕</button></h3>
            <div class="grade3">
                <div><label>Regra</label>
                    <select id="pgRegra" onchange="calcPrecoGrupo()">
                        <option value="fixo">Mesmo preço para todos (R$)</option>
                        <option value="somar">Somar/subtrair valor (R$)</option>
                        <option value="pct">Aumentar/reduzir (%)</option>
                        <option value="margem">Margem sobre o último custo (%)</option>
                    </select></div>
                <div><label id="pgRotulo">Preço (R$)</label><input id="pgValor" inputmode="decimal" oninput="calcPrecoGrupo()" placeholder="ex.: 10,99"></div>
                <div><label>Arredondar</label>
                    <select id="pgArred" onchange="calcPrecoGrupo()">
                        <option value="">Não arredondar</option>
                        <option value="0.10">Para cima, 10 centavos</option>
                        <option value="0.99">Terminar em ,99</option>
                        <option value="0.49">Terminar em ,49 / ,99</option>
                    </select></div>
            </div>
            <div class="secao">
                <h4>Prévia <span class="muted" style="font-weight:400">(desmarque o que não deve mudar; dá para editar o preço novo à mão)</span></h4>
                <div class="hist-wrap" style="max-height:360px"><table id="pgLinhas"></table></div>
                <div class="sugestao" id="pgResumo"></div>
            </div>
            <div class="btns" style="justify-content:flex-end; margin-top:16px">
                <button class="btn b-cinza" onclick="document.getElementById('modalPreco').classList.remove('aberto')">Cancelar</button>
                <button class="btn b-verde" onclick="salvarPrecoGrupo(this)"><i class="fas fa-save"></i> Salvar preços</button>
            </div>
        </div>
    </div>

    <datalist id="listaProdutos">
        <?php foreach ($produtosEstoque as $p): ?><option data-id="<?= (int) $p['id'] ?>" value="<?= htmlspecialchars($p['nome_produto']) ?>"></option><?php endforeach; ?>
    </datalist>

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

        if (typeof qrcode === 'function' && qrcode.stringToBytesFuncs) qrcode.stringToBytes = qrcode.stringToBytesFuncs['UTF-8'];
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
            if (!container || !input) return; // painel do Telegram só existe com o controle por lotes ligado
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
            fetch(`gestao_estoque.php?ajax=1&acao=buscar_codigo&codigo=${encodeURIComponent(codigo)}`)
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

    <script>
    // =================== Ficha do produto / histórico ===================
    const cacheProduto = {};
    let fichaAtual = null;
    const brl = v => (v === null || v === undefined) ? '—' : 'R$ ' + Number(v).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const numBr = v => Number(v || 0).toFixed(2).replace('.', ',');
    const lerNum = v => parseFloat(String(v || '').replace(/\./g, (m, i, s) => s.includes(',') ? '' : m).replace(',', '.')) || 0;
    const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    const dataBr = d => d ? String(d).slice(0, 10).split('-').reverse().join('/') : '';

    async function carregarProduto(id, forcar) {
        if (!forcar && cacheProduto[id]) return cacheProduto[id];
        const r = await (await fetch('gestao_estoque.php?ajax=1&acao=produto_detalhe&id=' + id)).json();
        if (r.status === 'ok') cacheProduto[id] = r;
        return r;
    }

    // ---- Tooltip ao passar o mouse
    const tip = document.getElementById('tipHist');
    let tipTimer = null, tipId = null;
    function posicionarTip(e) {
        const x = Math.min(e.clientX + 16, window.innerWidth - 340);
        const y = e.clientY + 16 + tip.offsetHeight > window.innerHeight ? e.clientY - tip.offsetHeight - 12 : e.clientY + 16;
        tip.style.left = x + 'px'; tip.style.top = y + 'px';
    }
    document.querySelectorAll('#tabelaEstoque tbody tr').forEach(tr => {
        tr.addEventListener('mouseenter', e => {
            if (window.matchMedia('(hover: none)').matches) return;
            tipId = tr.dataset.id;
            clearTimeout(tipTimer);
            tipTimer = setTimeout(async () => {
                const id = tr.dataset.id;
                const r = await carregarProduto(id);
                if (tipId !== id || r.status !== 'ok' || tr.querySelector('.qr:hover')) return;
                const h = r.historico.slice(0, 6), s = r.resumo;
                tip.innerHTML = `<h5>${esc(r.produto.nome_produto)}</h5>
                    <div class="mini"><span>Venda <b>${brl(r.produto.preco_venda)}</b></span><span>Último custo <b>${brl(s.ultimo)}</b></span>
                    <span>Mín <b>${brl(s.minimo)}</b></span><span>Máx <b>${brl(s.maximo)}</b></span></div>
                    ${h.length ? '<table>' + h.map(x => `<tr><td>${dataBr(x.data)}</td><td>${esc((x.local || '').slice(0, 22))}</td><td style="text-align:right"><b>${brl(x.preco)}</b></td></tr>`).join('') + '</table>'
                        : '<div class="mini">Sem compras registradas.</div>'}
                    <div class="mini">Clique para editar</div>`;
                tip.style.display = 'block';
                posicionarTip(e);
            }, 250);
        });
        tr.addEventListener('mousemove', e => {
            if (e.target.closest('.qr')) { tip.style.display = 'none'; mostrarQrZoom(e.target.closest('.qr')); return; } // QR em destaque: o histórico não cobre
            esconderQrZoom();
            if (tip.style.display === 'none' && tip.innerHTML && tipId === tr.dataset.id && cacheProduto[tipId]) tip.style.display = 'block';
            if (tip.style.display === 'block') posicionarTip(e);
        });
        tr.addEventListener('mouseleave', () => {
            esconderQrZoom(); clearTimeout(tipTimer); tipId = null; tip.style.display = 'none'; });
        tr.addEventListener('click', e => { if (!e.target.closest('button, input, label')) abrirProduto(tr.dataset.id); });
    });

    // ---- QR ampliado ao lado do original
    const qrZoom = document.getElementById('qrZoom');
    let qrZoomAtual = null;
    function mostrarQrZoom(el) {
        if (qrZoomAtual === el) return;
        qrZoomAtual = el;
        const svg = el.querySelector('svg, img');
        if (!svg) return;
        qrZoom.innerHTML = svg.outerHTML + `<span>${esc(el.dataset.qr || '')}</span>`;
        qrZoom.style.display = 'block';
        const r = el.getBoundingClientRect(), h = qrZoom.offsetHeight;
        qrZoom.style.left = (r.right + 14) + 'px';
        qrZoom.style.top = Math.max(8, Math.min(window.innerHeight - h - 8, r.top + r.height / 2 - h / 2)) + 'px';
    }
    function esconderQrZoom() { qrZoomAtual = null; qrZoom.style.display = 'none'; }
    window.addEventListener('scroll', esconderQrZoom, { passive: true });

    // ---- Ficha (modal)
    async function abrirProduto(id) {
        tip.style.display = 'none';
        const r = await carregarProduto(id, true);
        if (r.status !== 'ok') return alert(r.msg || 'Erro ao carregar o produto.');
        fichaAtual = r;
        const p = r.produto, s = r.resumo;
        document.getElementById('fpId').value = p.id;
        document.getElementById('fpNome').value = p.nome_produto;
        document.getElementById('fpCodigo').value = p.codigo_barras || '';
        document.getElementById('fpPreco').value = numBr(p.preco_venda);
        document.getElementById('fpMargem').value = String(r.margem_padrao).replace('.', ',');
        document.getElementById('fpEstoque').textContent = '· atual: ' + Number(p.estoque).toLocaleString('pt-BR');
        document.getElementById('fpQtd').value = 1;
        document.getElementById('fpJuntar').value = '';
        document.getElementById('fpCards').innerHTML = `<div>Último custo<b>${brl(s.ultimo)}</b></div><div>Média (5 últ.)<b>${brl(s.medio)}</b></div>
            <div>Menor<b>${brl(s.minimo)}</b></div><div>Maior<b>${brl(s.maximo)}</b></div>`;
        document.getElementById('fpHist').innerHTML = r.historico.length
            ? '<tr><th>Data</th><th>Onde comprou</th><th style="text-align:right">Qtd</th><th style="text-align:right">Preço</th></tr>'
              + r.historico.map(x => `<tr><td>${dataBr(x.data)}</td><td>${esc(x.local)}</td><td style="text-align:right">${x.quantidade ? Number(x.quantidade).toLocaleString('pt-BR') + ' ' + esc(x.unidade || '') : '—'}</td><td style="text-align:right"><b>${brl(x.preco)}</b></td></tr>`).join('')
            : '<tr><td class="muted">Nenhuma compra registrada para este produto.</td></tr>';
        document.getElementById('fpGrafico').innerHTML = grafico(r.historico.map(x => Number(x.preco)).reverse());
        const v = r.vendas;
        document.getElementById('fpVendas').textContent = Number(v.total) ? `Vendido nos últimos 30 dias: ${Number(v.qtd30).toLocaleString('pt-BR')} un (${brl(v.valor30)}) · última venda ${dataBr(v.ultima)}` : 'Ainda sem vendas no PDV.';
        atualizarSugestao(); atualizarMargem();
        document.getElementById('modalProduto').classList.add('aberto');
    }
    function fecharProduto() { document.getElementById('modalProduto').classList.remove('aberto'); }
    document.addEventListener('keydown', e => { if (e.key === 'Escape') fecharProduto(); });

    function custoBase() { const s = fichaAtual?.resumo || {}; return Number(s.ultimo || s.medio || 0); }
    function atualizarSugestao() {
        const custo = custoBase(), margem = lerNum(document.getElementById('fpMargem').value);
        const box = document.getElementById('fpSugestao');
        if (!custo) { box.textContent = 'Sem custo de compra: defina o preço manualmente.'; return; }
        const sugerido = Math.ceil(custo * (1 + margem / 100) * 10) / 10; // arredonda p/ cima em 10 centavos
        box.innerHTML = `Custo ${brl(custo)} + ${String(margem).replace('.', ',')}% = <b>${brl(sugerido)}</b> · <a onclick="usarSugestao(${sugerido})">usar este preço</a> · <a onclick="salvarMargemPadrao()">salvar ${String(margem).replace('.', ',')}% como padrão</a>`;
    }
    function usarSugestao(v) { document.getElementById('fpPreco').value = numBr(v); atualizarMargem(); }
    function atualizarMargem() {
        const custo = custoBase(), preco = lerNum(document.getElementById('fpPreco').value);
        document.getElementById('fpMargemAtual').value = custo && preco ? (((preco / custo) - 1) * 100).toFixed(1).replace('.', ',') + '%' + (preco < custo ? ' (abaixo do custo!)' : '') : '—';
    }
    async function salvarMargemPadrao() {
        const fd = new FormData(); fd.append('margem', document.getElementById('fpMargem').value);
        const r = await (await fetch('gestao_estoque.php?ajax=1&acao=salvar_margem', { method: 'POST', body: fd })).json();
        if (r.status === 'sucesso') { Object.values(cacheProduto).forEach(c => c.margem_padrao = lerNum(document.getElementById('fpMargem').value)); alert('Margem padrão salva.'); }
    }

    function grafico(v) {
        if (v.length < 2) return '';
        const w = 700, h = 70, min = Math.min(...v), max = Math.max(...v), rng = (max - min) || 1;
        const pts = v.map((y, i) => `${(i / (v.length - 1) * (w - 10) + 5).toFixed(1)},${(h - 8 - (y - min) / rng * (h - 16)).toFixed(1)}`).join(' ');
        return `<svg viewBox="0 0 ${w} ${h}" style="width:100%;height:70px" role="img" aria-label="Evolução do preço de compra">
            <polyline points="${pts}" fill="none" stroke="var(--primary)" stroke-width="2.5" stroke-linejoin="round"/>
            ${pts.split(' ').map(p => `<circle cx="${p.split(',')[0]}" cy="${p.split(',')[1]}" r="3" fill="var(--primary)"/>`).join('')}</svg>`;
    }

    async function postEstoque(acao, dados) {
        const fd = new FormData(); Object.entries(dados).forEach(([k, v]) => fd.append(k, v));
        return (await fetch('gestao_estoque.php?ajax=1&acao=' + acao, { method: 'POST', body: fd })).json();
    }
    async function salvarFicha() {
        const id = document.getElementById('fpId').value;
        const r = await postEstoque('salvar_produto', { id, nome_produto: document.getElementById('fpNome').value,
            codigo_barras: document.getElementById('fpCodigo').value, preco_venda: lerNum(document.getElementById('fpPreco').value) });
        if (r.status === 'conflito') {
            if (confirm(r.msg + '\n\nJuntar os dois cadastros em um só? O cadastro "' + r.dono.nome_produto + '" será apagado e o histórico, estoque e vendas dele virão para este.')) {
                const j = await postEstoque('juntar_produto', { manter_id: id, juntar_id: r.dono.id });
                if (j.status !== 'sucesso') return alert(j.msg);
                return salvarFicha();
            }
            return;
        }
        if (r.status !== 'sucesso') return alert(r.msg);
        location.reload();
    }
    async function movimentarFicha(operacao) {
        const p = fichaAtual.produto;
        const r = await postEstoque('movimentar', { nome_produto: p.nome_produto, preco_venda: lerNum(document.getElementById('fpPreco').value),
            quantidade: lerNum(document.getElementById('fpQtd').value), codigo_barras: p.codigo_barras || '', operacao });
        if (r.status !== 'sucesso') return alert(r.msg);
        document.getElementById('fpEstoque').textContent = '· atual: ' + Number(r.estoque).toLocaleString('pt-BR') + ' ✔';
        fichaAtual.produto.estoque = r.estoque;
        const linha = document.querySelector(`#tabelaEstoque tr[data-id="${p.id}"] td:nth-child(4)`);
        if (linha) linha.textContent = Number(r.estoque).toLocaleString('pt-BR');
    }
    async function juntarFicha() {
        const nome = document.getElementById('fpJuntar').value.trim();
        const opt = [...document.querySelectorAll('#listaProdutos option')].find(o => o.value === nome);
        if (!opt) return alert('Escolha um produto da lista.');
        if (opt.dataset.id === document.getElementById('fpId').value) return alert('Escolha outro produto.');
        if (!confirm(`Juntar "${nome}" neste produto?\n\nO cadastro "${nome}" será apagado; estoque, compras e vendas dele virão para "${fichaAtual.produto.nome_produto}".`)) return;
        const r = await postEstoque('juntar_produto', { manter_id: document.getElementById('fpId').value, juntar_id: opt.dataset.id });
        alert(r.msg);
        if (r.status === 'sucesso') location.reload();
    }
    async function excluirFicha() {
        if (!confirm('Excluir o cadastro "' + fichaAtual.produto.nome_produto + '"?')) return;
        const r = await postEstoque('excluir_produto', { id: document.getElementById('fpId').value });
        alert(r.msg);
        if (r.status === 'sucesso') location.reload();
    }
    function usarNoMovimentar() {
        const p = fichaAtual.produto;
        fecharProduto();
        selecionarProduto(p.nome_produto, p.preco_venda, p.estoque, p.codigo_barras);
    }
    function imprimirEtiqueta() {
        const nome = document.getElementById('fpNome').value, preco = lerNum(document.getElementById('fpPreco').value), cod = document.getElementById('fpCodigo').value;
        let qr = '';
        const conteudoQr = cod || fichaAtual.produto.nome_produto; // sem código de barras, o QR leva o nome
        if (typeof qrcode === 'function') { const q = qrcode(0, 'M'); q.addData(conteudoQr); q.make(); qr = q.createSvgTag({ cellSize: 3, margin: 0 }); }
        const w = window.open('', '_blank', 'width=420,height=320');
        w.document.write(`<html><head><title>Etiqueta</title><style>body{font-family:sans-serif;margin:0;padding:10px}
            .et{border:1px dashed #999;width:6cm;padding:8px;display:flex;gap:8px;align-items:center}
            .n{font-size:12px;font-weight:700;text-transform:uppercase}.p{font-size:26px;font-weight:800;margin-top:4px}.c{font-size:10px;color:#555}</style></head>
            <body><div class="et"><div style="flex:1"><div class="n">${esc(nome)}</div><div class="p">${brl(preco)}</div><div class="c">${esc(cod)}</div></div>${qr}</div>
            <script>window.onload=()=>{window.print()}<\/script></body></html>`);
        w.document.close();
    }
    </script>

    <script>
    // =================== Seleção e impressão de etiquetas ===================
    const CHAVE_SEL = 'etiquetasSelecionadas';
    const selEtq = new Set(JSON.parse(localStorage.getItem(CHAVE_SEL) || '[]'));
    const linhasEtq = () => [...document.querySelectorAll('#tabelaEstoque tbody tr[data-id]')];

    function salvarSelecao() {
        localStorage.setItem(CHAVE_SEL, JSON.stringify([...selEtq]));
        linhasEtq().forEach(tr => {
            const on = selEtq.has(tr.dataset.id);
            tr.classList.toggle('marcado', on);
            tr.querySelector('.chk-linha').checked = on;
        });
        document.getElementById('etqQtd').textContent = selEtq.size;
        document.getElementById('barraEtq').style.display = selEtq.size ? 'flex' : 'none';
        const visiveis = linhasEtq().filter(tr => tr.style.display !== 'none');
        document.getElementById('chkTodos').checked = visiveis.length > 0 && visiveis.every(tr => selEtq.has(tr.dataset.id));
    }
    document.querySelectorAll('.chk-linha').forEach(c => c.addEventListener('change', () => {
        c.checked ? selEtq.add(c.value) : selEtq.delete(c.value);
        salvarSelecao();
    }));
    function marcarTodos(on) {
        linhasEtq().filter(tr => tr.style.display !== 'none').forEach(tr => on ? selEtq.add(tr.dataset.id) : selEtq.delete(tr.dataset.id));
        salvarSelecao();
    }
    function limparSelecao() { selEtq.clear(); salvarSelecao(); }
    // ids que não existem mais (produto juntado/excluído) saem da seleção
    const idsExistentes = new Set(linhasEtq().map(tr => tr.dataset.id));
    [...selEtq].forEach(id => { if (!idsExistentes.has(id)) selEtq.delete(id); });
    salvarSelecao();
    document.getElementById('filtroNome').addEventListener('input', () => setTimeout(salvarSelecao, 0));

    /** "REFRIG.MICOS COLA 2,5LT. 7896245705700" -> {desc: "REFRIG.MICOS COLA", medida: "2,5LT"} */
    function separarMedida(nome) {
        let s = String(nome).replace(/[\s.]*\d{8,14}\s*$/, '').trim();
        const partes = [];
        // "2,5LT", "2.5LT" e também "2 5LT" (vírgula que virou espaço no nome)
        s = s.replace(/(\d+(?:(?:[.,]|\s)\d{1,3})?)\s*(KGS?|GRS?|GR|G|MLS?|LTS?|LITROS?|L)(?![A-Z])/gi, (m, n, u) => { partes.push(n.replace(/\s/, ',') + u.toUpperCase()); return ' '; });
        s = s.replace(/\b(\d+\s*X\s*\d+(?:[.,]\d+)?|C\/\s*\d+)\b/gi, m => { partes.push(m.replace(/\s+/g, '').toUpperCase()); return ' '; });
        const desc = s.replace(/\s+/g, ' ').replace(/[\s.\-\/]+$/, '').replace(/^[\s.\-\/]+/, '').trim();
        return { desc: desc || String(nome).trim(), medida: partes.join(' ') };
    }

    function abrirEtiquetas(modo) {
        const linhas = linhasEtq().filter(tr => selEtq.has(tr.dataset.id));
        if (!linhas.length) return alert('Marque pelo menos um produto.');
        document.querySelector(`input[name="etqModo"][value="${modo}"]`).checked = true;
        document.getElementById('etqLinhas').innerHTML = '<tr><th>Descrição</th><th style="width:110px">Tipo/peso</th><th style="width:110px">Preço (R$)</th><th></th></tr>'
            + linhas.map(tr => {
                const m = separarMedida(tr.dataset.nome);
                return `<tr data-id="${tr.dataset.id}" data-ean="${esc(tr.dataset.ean)}" data-nome="${esc(tr.dataset.nome)}">
                    <td><input class="e-desc" value="${esc(m.desc)}"></td><td><input class="e-med" value="${esc(m.medida)}"></td>
                    <td><input class="e-preco" inputmode="decimal" value="${numBr(tr.dataset.preco)}" oninput="marcarZero(this)" ${Number(tr.dataset.preco) ? '' : 'style="border-color:#dc2626" title="Produto sem preço de venda"'}></td>
                    <td><button class="btn b-cinza" style="padding:6px 9px" title="Tirar desta impressão" onclick="this.closest('tr').remove()">✕</button></td></tr>`;
            }).join('');
        // título sugerido: o começo em comum das descrições (ex.: "REFRIG.MICOS"), cortado numa palavra inteira
        const descs = linhas.map(tr => separarMedida(tr.dataset.nome).desc.toUpperCase());
        let comum = descs.reduce((a, b) => { let i = 0; while (i < a.length && a[i] === b[i]) i++; return a.slice(0, i); });
        if (descs.length > 1 && !descs.every(d => d === comum || /[\s.]/.test(d[comum.length] || ' '))) comum = comum.replace(/[^\s.]*$/, '');
        document.getElementById('etqTitulo').value = descs.length > 1 ? comum.replace(/[\s.]+$/, '') : '';
        modoEtq();
        document.getElementById('modalEtq').classList.add('aberto');
    }
    function marcarZero(el) { el.style.borderColor = lerNum(el.value) ? '' : '#dc2626'; }
    function modoEtq() {
        const grupo = document.querySelector('input[name="etqModo"]:checked').value === 'grupo';
        document.getElementById('etqOpGrupo').style.display = grupo ? 'grid' : 'none';
        document.getElementById('etqOpIndividual').style.display = grupo ? 'none' : 'grid';
    }

    function qrSvg(cod) {
        if (!cod || typeof qrcode !== 'function') return '';
        const q = qrcode(0, 'M'); q.addData(cod); q.make();
        return q.createSvgTag({ cellSize: 2, margin: 0, scalable: true });
    }

    function imprimirEtiquetas() {
        const itens = [...document.querySelectorAll('#etqLinhas tr[data-id]')].map(tr => ({
            desc: tr.querySelector('.e-desc').value.trim(), medida: tr.querySelector('.e-med').value.trim(),
            preco: lerNum(tr.querySelector('.e-preco').value), ean: tr.dataset.ean, nome: tr.dataset.nome,
        }));
        if (!itens.length) return alert('Nenhum produto na lista.');
        const semPreco = itens.filter(i => !i.preco).length;
        if (semPreco && !confirm(`${semPreco} produto(s) estão com preço R$ 0,00. Imprimir mesmo assim?`)) return;
        const grupo = document.querySelector('input[name="etqModo"]:checked').value === 'grupo';
        const preco = v => v.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        let css = `*{box-sizing:border-box} body{font-family:Arial,Helvetica,sans-serif;margin:0;padding:6mm;color:#000}
            @page{margin:6mm} .folha{display:flex;flex-wrap:wrap;gap:3mm;align-items:flex-start}
            .et{border:1px dashed #888;page-break-inside:avoid;break-inside:avoid}`;
        let corpo = '';
        if (grupo) {
            const w = document.getElementById('etqTamGrupo').value, titulo = document.getElementById('etqTitulo').value.trim();
            css += `.et{width:${w}cm;padding:3mm 4mm} .tit{font-size:${w > 10 ? 18 : 14}px;font-weight:800;text-transform:uppercase;text-align:center;border-bottom:2px solid #000;padding-bottom:2mm;margin-bottom:1mm}
                table{width:100%;border-collapse:collapse} td{padding:1.4mm 0;border-bottom:1px dotted #999;font-size:${w > 10 ? 13 : 11}px;vertical-align:baseline}
                td.d{font-weight:700;text-transform:uppercase} td.m{text-align:center;white-space:nowrap;padding:0 2mm;color:#333} td.p{text-align:right;white-space:nowrap;font-weight:800;font-size:${w > 10 ? 17 : 14}px}
                td.p small{font-size:.6em;font-weight:700} tr:last-child td{border-bottom:none}`;
            // com título, a parte repetida sai de cada linha ("REFRIG.MICOS COLA" -> "COLA")
            const semTitulo = d => titulo && d.toUpperCase().startsWith(titulo.toUpperCase()) && d.length > titulo.length
                ? d.slice(titulo.length).replace(/^[\s.\-]+/, '') : d;
            corpo = `<div class="folha"><div class="et">${titulo ? `<div class="tit">${esc(titulo)}</div>` : ''}<table>`
                + itens.map(i => `<tr><td class="d">${esc(semTitulo(i.desc))}</td><td class="m">${esc(i.medida)}</td><td class="p"><small>R$</small> ${preco(i.preco)}</td></tr>`).join('')
                + '</table></div></div>';
        } else {
            const w = parseFloat(document.getElementById('etqTamInd').value), copias = Math.max(1, parseInt(document.getElementById('etqCopias').value) || 1);
            const cod = document.getElementById('etqQr').value;
            css += `.et{width:${w}cm;min-height:${(w * 0.55).toFixed(1)}cm;padding:2mm 3mm;display:flex;gap:2mm;align-items:center}
                .tx{flex:1;min-width:0} .d{font-size:${w < 6 ? 10 : 12}px;font-weight:700;text-transform:uppercase;line-height:1.15}
                .m{font-size:${w < 6 ? 9 : 11}px;color:#333;margin-top:.5mm} .p{font-size:${(w * 4.2).toFixed(0)}px;font-weight:800;margin-top:1mm;white-space:nowrap}
                .p small{font-size:.45em} .c{font-size:8px;color:#444;letter-spacing:.04em} .q svg{width:${(w * 0.28).toFixed(2)}cm;height:${(w * 0.28).toFixed(2)}cm;display:block}`;
            corpo = '<div class="folha">' + itens.flatMap(i => Array(copias).fill(
                `<div class="et"><div class="tx"><div class="d">${esc(i.desc)}</div>${i.medida ? `<div class="m">${esc(i.medida)}</div>` : ''}
                 <div class="p"><small>R$</small> ${preco(i.preco)}</div>${cod && i.ean ? `<div class="c">${esc(i.ean)}</div>` : ''}</div>
                 ${cod === 'qr' ? `<div class="q">${qrSvg(i.ean || i.nome)}</div>` : ''}</div>`)).join('') + '</div>';
        }
        const w = window.open('', '_blank', 'width=900,height=700');
        w.document.write(`<!DOCTYPE html><html><head><meta charset="utf-8"><title>Etiquetas</title><style>${css}</style></head>
            <body>${corpo}<script>window.onload=()=>{window.print()}<\/script></body></html>`);
        w.document.close();
    }
    </script>

    <script>
    // =================== Preço em grupo ===================
    function abrirPrecoGrupo(ids, precoInicial) {
        const lista = ids || [...selEtq];
        const linhas = linhasEtq().filter(tr => lista.includes(tr.dataset.id));
        if (!linhas.length) return alert('Marque pelo menos um produto.');
        document.getElementById('pgLinhas').innerHTML = '<tr><th style="width:30px"></th><th>Produto</th><th style="text-align:right">Últ. custo</th><th style="text-align:right">Atual</th><th style="width:110px">Novo (R$)</th><th style="text-align:right">Margem</th></tr>'
            + linhas.map(tr => `<tr data-id="${tr.dataset.id}" data-preco="${tr.dataset.preco}" data-custo="${tr.dataset.custo}">
                <td><input type="checkbox" class="chk-etq pg-on" checked onchange="calcPrecoGrupo()"></td>
                <td>${esc(tr.dataset.nome)}</td>
                <td style="text-align:right">${tr.dataset.custo !== '' ? brl(tr.dataset.custo) : '—'}</td>
                <td style="text-align:right">${brl(tr.dataset.preco)}</td>
                <td><input class="pg-novo" inputmode="decimal" oninput="this.dataset.manual = 1; calcPrecoGrupo()"></td>
                <td class="pg-margem" style="text-align:right"></td></tr>`).join('');
        document.getElementById('pgRegra').value = 'fixo';
        document.getElementById('pgValor').value = precoInicial !== undefined ? numBr(precoInicial) : '';
        calcPrecoGrupo();
        document.getElementById('modalPreco').classList.add('aberto');
    }

    function arredondar(v, modo) {
        if (!modo || v <= 0) return Math.round(v * 100) / 100;
        if (modo === '0.10') return Math.ceil(v * 10 - 1e-9) / 10;
        if (modo === '0.99') return Math.ceil(v + 0.01 - 1e-9) - 0.01;
        const base = Math.floor(v); // ,49 ou ,99: o próximo acima
        return v <= base + 0.49 ? base + 0.49 : base + 0.99;
    }

    function calcPrecoGrupo() {
        const regra = document.getElementById('pgRegra').value, val = lerNum(document.getElementById('pgValor').value);
        const temValor = document.getElementById('pgValor').value.trim() !== '';
        const arred = document.getElementById('pgArred').value;
        document.getElementById('pgRotulo').textContent = { fixo: 'Preço (R$)', somar: 'Valor (R$, use - para reduzir)', pct: 'Percentual (%, use - para reduzir)', margem: 'Margem (%)' }[regra];
        let n = 0, abaixo = 0, semCusto = 0;
        document.querySelectorAll('#pgLinhas tr[data-id]').forEach(tr => {
            const on = tr.querySelector('.pg-on').checked, inp = tr.querySelector('.pg-novo');
            const atual = Number(tr.dataset.preco), custo = tr.dataset.custo === '' ? null : Number(tr.dataset.custo);
            tr.style.opacity = on ? 1 : .45;
            if (!inp.dataset.manual) {
                let novo = null;
                if (temValor) {
                    if (regra === 'fixo') novo = val;
                    else if (regra === 'somar') novo = atual + val;
                    else if (regra === 'pct') novo = atual * (1 + val / 100);
                    else if (regra === 'margem') novo = custo ? custo * (1 + val / 100) : null;
                }
                if (regra === 'margem' && temValor && !custo) semCusto += on ? 1 : 0;
                inp.value = novo === null ? '' : numBr(arredondar(Math.max(0, novo), regra === 'fixo' ? '' : arred));
            }
            const novo = inp.value.trim() === '' ? null : lerNum(inp.value);
            const m = tr.querySelector('.pg-margem');
            if (novo !== null && custo) {
                const pct = (novo / custo - 1) * 100;
                m.textContent = pct.toFixed(1).replace('.', ',') + '%';
                m.style.color = novo < custo ? '#ef4444' : '';
                if (on && novo < custo) abaixo++;
            } else m.textContent = '—';
            if (on && novo !== null && Math.abs(novo - atual) > 0.001) n++;
        });
        document.getElementById('pgResumo').innerHTML = `<b>${n}</b> produto(s) vão mudar de preço.`
            + (abaixo ? ` <span style="color:#ef4444"><b>${abaixo}</b> ficariam abaixo do custo!</span>` : '')
            + (semCusto ? ` ${semCusto} sem custo de compra (não muda pela margem).` : '');
    }

    async function salvarPrecoGrupo(btn) {
        const itens = [...document.querySelectorAll('#pgLinhas tr[data-id]')]
            .filter(tr => tr.querySelector('.pg-on').checked && tr.querySelector('.pg-novo').value.trim() !== '')
            .map(tr => ({ id: tr.dataset.id, preco: lerNum(tr.querySelector('.pg-novo').value) }))
            .filter(i => Math.abs(i.preco - Number(document.querySelector(`#pgLinhas tr[data-id="${i.id}"]`).dataset.preco)) > 0.001);
        if (!itens.length) return alert('Nenhum preço para alterar.');
        if (/abaixo do custo/.test(document.getElementById('pgResumo').textContent) && !confirm('Há produtos com preço abaixo do custo. Salvar mesmo assim?')) return;
        btn.disabled = true;
        const r = await postEstoque('preco_grupo', { itens: JSON.stringify(itens) });
        btn.disabled = false;
        if (r.status !== 'sucesso') return alert(r.msg);
        // atualiza a tabela sem recarregar
        itens.forEach(i => {
            const tr = document.querySelector(`#tabelaEstoque tbody tr[data-id="${i.id}"]`);
            if (!tr) return;
            tr.dataset.preco = i.preco;
            tr.querySelector('td:nth-child(6)').textContent = brl(i.preco);
            delete cacheProduto[i.id];
        });
        document.getElementById('modalPreco').classList.remove('aberto');
        alert(r.msg);
    }

    /** Outros sabores: mesmo tamanho/peso e mesmo começo de nome (as 2 primeiras palavras). */
    function aplicarEmSabores() {
        const atual = fichaAtual.produto, m = separarMedida(atual.nome_produto);
        const chave = d => d.toUpperCase().split(/[\s.]+/).filter(Boolean).slice(0, 2).join(' ');
        const base = chave(m.desc);
        const ids = linhasEtq().filter(tr => {
            const o = separarMedida(tr.dataset.nome);
            return o.medida.toUpperCase() === m.medida.toUpperCase() && chave(o.desc) === base;
        }).map(tr => tr.dataset.id);
        if (!m.medida) return alert('Não encontrei o tamanho/peso no nome deste produto para achar os outros sabores. Marque os produtos na tabela e use "Aplicar preço".');
        if (ids.length < 2) return alert(`Nenhum outro produto "${base} … ${m.medida}" encontrado.`);
        fecharProduto();
        abrirPrecoGrupo(ids, lerNum(document.getElementById('fpPreco').value));
    }
    </script>
</body>

</html>