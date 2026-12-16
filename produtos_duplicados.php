<?php
// produtos_duplicados.php: confere e junta produtos cadastrados mais de uma vez.
require_once __DIR__ . '/nfe/layout.php';
require_once __DIR__ . '/nfe/CatalogoProdutos.php';
require_once __DIR__ . '/nfe/CodigoBarras.php';

date_default_timezone_set('America/Sao_Paulo');

$pdo = new PDO('sqlite:' . __DIR__ . '/meus_precos.db');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$catalogo = new CatalogoProdutos($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'juntar') {
    $manter = (int) ($_POST['manter'] ?? 0);
    $juntar = array_map('intval', (array) ($_POST['juntar'] ?? []));
    try {
        if (!array_diff($juntar, [$manter])) {
            throw new InvalidArgumentException('Marque pelo menos um produto para juntar ao que fica.');
        }
        $r = $catalogo->juntar($manter, $juntar, $_POST['novo_nome'] ?? null);
        $q = ['ok' => sprintf('%d produto(s) juntado(s) em "%s". Estoque agora: %s. Compras passadas para ele: %d. Vendas: %d.',
            $r['juntados'], $r['nome'], rtrim(rtrim(number_format($r['estoque'], 3, ',', '.'), '0'), ','), $r['compras'], $r['vendas'])];
    } catch (Throwable $e) {
        $q = ['erro' => $e->getMessage()];
    }
    header('Location: produtos_duplicados.php?' . http_build_query($q));
    exit;
}

$grupos = $catalogo->possiveisDuplicados();
$eanUnico = $catalogo->eanUnicoAtivo();

function qtd($n): string
{
    $n = (float) $n;
    return floor($n) == $n ? number_format($n, 0, ',', '.') : number_format($n, 3, ',', '.');
}

topoPagina('Produtos duplicados', 'estoque');
?>
<style>
    .grupo { border: 1px solid #dee2e6; border-radius: 8px; padding: 14px; margin-bottom: 16px; }
    .grupo h3 { margin: 0 0 10px; font-size: 1em; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
    .grupo td input[type=radio], .grupo td input[type=checkbox] { width: 18px; height: 18px; }
    .grupo .nome-final { display: flex; gap: 10px; align-items: end; margin-top: 12px; flex-wrap: wrap; }
    .grupo .nome-final div { flex: 1; min-width: 260px; }
    .tag-ean { background: #e7f1ff; color: #0b5ed7; }
    .tag-nome { background: #fff3cd; color: #997404; }
    .cb { display: inline-flex; flex-direction: column; align-items: flex-start; gap: 3px; white-space: nowrap; }
    .cb span {
        font-family: 'Courier New', monospace;
        font-size: 12px;
        letter-spacing: 0.05em;
        color: #333;
    }
    .qr svg, .qr img { width: 72px; height: 72px; display: block; background: #fff; border: 1px solid #d1d5db; border-radius: 4px; }
</style>

<div class="card">
    <h1><i class="fas fa-clone"></i> Produtos duplicados</h1>
    <p class="muted" style="margin-top:-8px;">
        Produtos que parecem ser o mesmo: <b>mesmo código de barras</b>, <b>nome igual</b> (ignorando acentos, pontuação e o código no fim)
        ou <b>nome semelhante</b>: mesma medida e palavras abreviadas, como "ACUC TRIT" = "ACUCAR TRIT.". Os que precisam de conferência vêm desmarcados. Escolha qual fica, marque os que são o mesmo produto e clique em Juntar.
        O estoque é somado, e as compras e vendas passam para o produto que fica. Os outros saem do cadastro.
    </p>

    <?php if (isset($_GET['ok'])): ?>
        <div class="alerta alerta-ok"><i class="fas fa-check"></i> <?= h($_GET['ok']) ?></div>
    <?php elseif (isset($_GET['erro'])): ?>
        <div class="alerta alerta-erro"><i class="fas fa-circle-xmark"></i> <?= h($_GET['erro']) ?></div>
    <?php endif; ?>

    <?php if ($eanUnico): ?>
        <div class="alerta alerta-ok"><i class="fas fa-barcode"></i> Código de barras único está <b>ativo</b>:
            o banco não aceita dois produtos com o mesmo código.</div>
    <?php else: ?>
        <div class="alerta alerta-aviso"><i class="fas fa-barcode"></i> Ainda há produtos com o <b>mesmo código de barras</b>.
            Junte esses grupos para o sistema ativar o código de barras único.</div>
    <?php endif; ?>

    <div class="linha-acoes" style="margin-top:0;">
        <a class="btn btn-cinza" href="gestao_estoque.php"><i class="fas fa-arrow-left"></i> Voltar ao estoque</a>
        <span class="muted"><?= count($grupos) ?> grupo(s) para conferir</span>
    </div>
</div>

<?php if (!$grupos): ?>
    <div class="card"><div class="alerta alerta-ok" style="margin:0;"><i class="fas fa-check"></i> Nenhum produto duplicado.</div></div>
<?php endif; ?>

<?php foreach ($grupos as $g):
    ?>
    <form class="card grupo" method="post" onsubmit="return confirmarJuntar(this)">
        <input type="hidden" name="acao" value="juntar">
        <h3>
            <span class="tag <?= str_starts_with($g['motivo'], 'Mesmo código') ? 'tag-ean' : 'tag-nome' ?>"><?= h($g['motivo']) ?></span>
            <?php if ($g['eans_diferentes']): ?>
                <span class="tag tag-resumo"><i class="fas fa-triangle-exclamation"></i> Códigos de barras diferentes: confira se são mesmo iguais</span>
            <?php endif; ?>
        </h3>
        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr>
                        <th style="width:60px; text-align:center;">Fica</th>
                        <th style="width:70px; text-align:center;">Juntar</th>
                        <th>QR Code</th>
                        <th>Produto</th>
                        <th class="num">Estoque</th>
                        <th class="num">Preço venda</th>
                        <th class="num">Compras</th>
                        <th class="num">Vendas</th>
                        <th>Última compra</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($g['produtos'] as $i => $p):
                        ?>
                        <tr>
                            <td style="text-align:center;"><input type="radio" name="manter" value="<?= (int) $p['id'] ?>" <?= $i === 0 ? 'checked' : '' ?>
                                    data-nome="<?= h(CatalogoProdutos::nomeLimpo($p['nome_produto'])) ?>" onchange="trocarManter(this)"></td>
                            <td style="text-align:center;"><input type="checkbox" name="juntar[]" value="<?= (int) $p['id'] ?>" <?= !empty($p['sugerir_juntar']) ? 'checked' : '' ?> <?= $i === 0 ? 'disabled' : '' ?>></td>
                            <td><?php if ($p['codigo_barras']): ?><span class="cb"><span class="qr" data-qr="<?= h($p['codigo_barras']) ?>"></span><span><?= h($p['codigo_barras']) ?></span></span><?php else: ?><span class="muted">—</span><?php endif; ?></td>
                            <td><b><?= h($p['nome_produto']) ?></b> <span class="muted">#<?= (int) $p['id'] ?></span>
                                <?php if ($i > 0 && $p['diferencas']): ?><br><span class="tag <?= $p['sugerir_juntar'] ? 'tag-cinza' : 'tag-resumo' ?>" title="Palavras que só um dos nomes tem">palavra a mais: <?= h(implode(', ', $p['diferencas'])) ?><?= $p['sugerir_juntar'] ? '' : ' (confira)' ?></span><?php endif; ?>
                                <?php if ($i > 0 && empty($p['sugerir_juntar']) && !$p['diferencas']): ?><br><span class="tag tag-resumo">confira antes de juntar</span><?php endif; ?></td>
                            <td class="num"><?= qtd($p['estoque']) ?></td>
                            <td class="num"><?= moeda($p['preco_venda']) ?></td>
                            <td class="num"><?= (int) $p['compras'] ?></td>
                            <td class="num"><?= (int) $p['vendas'] ?></td>
                            <td><?= dataHoraBr($p['ultima_compra']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="nome-final">
            <div>
                <label>Nome do produto que fica</label>
                <input type="text" name="novo_nome" value="<?= h($g['nome_sugerido']) ?>" maxlength="120">
            </div>
            <button class="btn btn-verde" type="submit"><i class="fas fa-object-group"></i> Juntar</button>
        </div>
    </form>
<?php endforeach; ?>

<script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js"></script>
<script>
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
                if (svg) { svg.setAttribute('role', 'img'); svg.setAttribute('aria-label', 'QR Code ' + valor); }
                el.dataset.rendered = '1';
            } catch (e) { el.textContent = valor; }
        });
    }
    renderizarQrCodes();

    // O produto que fica não pode ser marcado para juntar; os demais ficam livres.
    function trocarManter(radio) {
        const form = radio.form;
        form.querySelectorAll('input[name="juntar[]"]').forEach(cb => {
            const ehOQueFica = cb.value === radio.value;
            cb.disabled = ehOQueFica;
            if (ehOQueFica) cb.checked = false;
        });
        form.querySelector('input[name="novo_nome"]').value = radio.dataset.nome;
    }

    function confirmarJuntar(form) {
        const marcados = form.querySelectorAll('input[name="juntar[]"]:checked').length;
        if (!marcados) { alert('Marque pelo menos um produto para juntar.'); return false; }
        const nome = form.querySelector('input[name="novo_nome"]').value;
        return confirm(`Juntar ${marcados} produto(s) em "${nome}"?\n\nO estoque é somado e as compras e vendas passam para ele. Não dá para desfazer.`);
    }
</script>
<?php rodapePagina(); ?>
