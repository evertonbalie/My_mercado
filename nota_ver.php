<?php
require_once __DIR__ . '/nfe/NotasRepositorio.php';
require_once __DIR__ . '/nfe/Danfe.php';
require_once __DIR__ . '/nfe/layout.php';

date_default_timezone_set('America/Sao_Paulo');
$repo = new NotasRepositorio();
$nota = $repo->porId((int) ($_GET['id'] ?? 0));
if (!$nota) {
    http_response_code(404);
    topoPagina('Nota não encontrada', 'notas');
    echo '<div class="card"><h1>Nota não encontrada</h1><a class="btn" href="notas_fiscais.php">Voltar</a></div>';
    rodapePagina();
    exit;
}
$itens = $repo->itens((int) $nota['id']);

// Dados extras (endereço, IE, pagamentos, protocolo) só existem no XML.
$doXml = null;
$caminhoXml = $repo->caminhoXml($nota);
if ($caminhoXml) {
    try {
        $doXml = NfeXml::ler((string) file_get_contents($caminhoXml));
    } catch (Throwable $e) {
        $doXml = null;
    }
}
$emit = $doXml['emitente'] ?? [];
$chaveFmt = $nota['chave'] ? trim(chunk_split($nota['chave'], 4, ' ')) : 'Lançamento manual (sem chave)';
$ehNfce = $nota['modelo'] === '65';
$oficial = !empty($doXml['protocolo']['numero']) && in_array($nota['origem'], ['sefaz_dfe', 'upload_xml', 'meudanfe'], true);
$modelo = $_GET['modelo'] ?? Danfe::modeloPadrao($nota);
if (!isset(Danfe::MODELOS[$modelo])) {
    $modelo = 'completo';
}
$idNota = (int) $nota['id'];

topoPagina(($ehNfce ? 'NFC-e ' : 'NF-e ') . $nota['numero'], 'notas');
?>
<style>
    .danfe { background: #fff; max-width: 900px; margin: 0 auto 20px; padding: 18px; border: 1px solid #333; font-size: 12.5px; font-family: Arial, sans-serif; }
    .danfe .bloco { border: 1px solid #333; padding: 6px 8px; margin-bottom: -1px; }
    .danfe .rot { font-size: 9.5px; text-transform: uppercase; color: #444; display: block; }
    .danfe .val { font-size: 13px; font-weight: 600; }
    .danfe .linha { display: flex; } .danfe .linha > .bloco { flex: 1; margin-right: -1px; }
    .danfe h3 { font-size: 11px; margin: 12px 0 3px; text-transform: uppercase; }
    .danfe table th { background: #eee; color: #000; border: 1px solid #333; font-size: 10.5px; padding: 4px; }
    .danfe table td { border: 1px solid #999; padding: 4px; font-size: 12px; }
    .danfe .titulo { text-align: center; font-weight: 700; font-size: 15px; }
    .danfe .chave { font-family: 'Courier New', monospace; font-size: 14px; font-weight: 700; letter-spacing: 1px; }
</style>

<div class="card nao-imprimir" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center">
    <a class="btn btn-cinza" href="notas_fiscais.php"><i class="fas fa-arrow-left"></i> Voltar</a>
    <button class="btn" onclick="imprimirModelo()"><i class="fas fa-print"></i> Imprimir</button>
    <?php if ($modelo !== 'simplificado'): ?>
        <a class="btn btn-vermelho" href="danfe.php?id=<?= $idNota ?>&modelo=<?= $modelo ?>&formato=pdf&baixar=1"><i class="fas fa-file-pdf"></i> Baixar PDF</a>
        <a class="btn btn-claro" href="danfe.php?id=<?= $idNota ?>&modelo=<?= $modelo ?>&formato=pdf" target="_blank"><i class="fas fa-up-right-from-square"></i> Abrir PDF</a>
    <?php endif; ?>
    <a class="btn btn-verde" href="nfe_api.php?acao=xml&id=<?= (int) $nota['id'] ?>"><i class="fas fa-file-code"></i> Baixar XML</a>
    <a class="btn btn-claro" href="nfe_api.php?acao=xml&ver=1&id=<?= (int) $nota['id'] ?>" target="_blank"><i class="fas fa-code"></i> Ver XML</a>
    <span class="tag <?= $nota['comprador_tipo'] === 'CPF' ? 'tag-cpf' : 'tag-cnpj' ?>"><?= h($nota['comprador_tipo']) ?></span>
    <span class="tag tag-cinza"><?= h(NotasRepositorio::CATEGORIAS[$nota['categoria']] ?? $nota['categoria']) ?></span>
    <span class="muted"><?= h(NotasRepositorio::ORIGENS[$nota['origem']] ?? $nota['origem']) ?> · importada em <?= dataHoraBr($nota['importada_em'], true) ?></span>
</div>

<?php if ($nota['situacao'] === 'resumo'): ?>
    <div class="alerta alerta-aviso nao-imprimir" style="max-width:900px; margin:0 auto 12px">
        A SEFAZ entregou apenas o resumo desta NF-e. Na tela de notas, use o botão <i class="fas fa-handshake"></i> para manifestar ciência e baixar o XML completo com os itens.</div>
<?php elseif (!$oficial): ?>
    <div class="alerta alerta-info nao-imprimir" style="max-width:900px; margin:0 auto 12px">
        Representação gerada a partir de <?= h(mb_strtolower(NotasRepositorio::ORIGENS[$nota['origem']] ?? 'dados digitados', 'UTF-8')) ?>.
        Serve para controle interno; não substitui o DANFE/XML original do emitente.</div>
<?php endif; ?>

<div class="card nao-imprimir" style="padding:12px 20px">
    <div class="abas" style="margin-bottom:0; border-bottom:none">
        <?php foreach (Danfe::MODELOS as $chaveModelo => $rotulo): ?>
            <a href="?id=<?= $idNota ?>&modelo=<?= $chaveModelo ?>" style="text-decoration:none">
                <button type="button" class="<?= $modelo === $chaveModelo ? 'ativa' : '' ?>">
                    <i class="fas <?= ['completo' => 'fa-file-invoice', 'simplificado' => 'fa-file-lines', 'cupom' => 'fa-receipt'][$chaveModelo] ?>"></i> <?= h($rotulo) ?>
                </button></a>
        <?php endforeach; ?>
    </div>
</div>

<?php if ($modelo !== 'simplificado'): ?>
    <iframe id="quadroDanfe" src="danfe.php?id=<?= $idNota ?>&modelo=<?= $modelo ?>" title="<?= h(Danfe::MODELOS[$modelo]) ?>"
            style="width:100%; height:<?= $modelo === 'cupom' ? '900' : '1250' ?>px; border:none; border-radius:10px; background:#e9ecef"></iframe>
    <script>
        function imprimirModelo() { document.getElementById('quadroDanfe').contentWindow.print(); }
        // Ajusta a altura do quadro ao conteúdo
        document.getElementById('quadroDanfe').addEventListener('load', function () {
            this.style.height = (this.contentDocument.documentElement.scrollHeight + 10) + 'px';
        });
    </script>
<?php else: ?>
<script>function imprimirModelo() { window.print(); }</script>
<div class="danfe">
    <div class="linha">
        <div class="bloco" style="flex:2">
            <span class="rot">Emitente</span>
            <div class="val" style="font-size:15px"><?= h($nota['emitente_nome'] ?: 'NÃO INFORMADO') ?></div>
            <?php if (!empty($emit['logradouro']) && $emit['logradouro'] !== 'NAO INFORMADO'): ?>
                <div><?= h(trim(($emit['logradouro'] ?? '') . ', ' . ($emit['numero'] ?? '') . ' - ' . ($emit['bairro'] ?? ''), ' ,-')) ?></div>
            <?php endif; ?>
            <div><?= h(trim(($emit['municipio'] ?? '') !== 'NAO INFORMADO' ? ($emit['municipio'] ?? '') : '')) ?> <?= h($nota['emitente_uf']) ?></div>
            <div>CNPJ: <b><?= h(Documento::formatar($nota['emitente_cnpj']) ?: '—') ?></b>
                <?php if (!empty($emit['ie']) && $emit['ie'] !== 'ISENTO'): ?> · IE: <?= h($emit['ie']) ?><?php endif; ?></div>
        </div>
        <div class="bloco titulo">
            <?= $ehNfce ? 'DANFE NFC-e' : 'DANFE' ?><br>
            <span style="font-size:10px; font-weight:400">Documento Auxiliar da Nota Fiscal<?= $ehNfce ? ' de Consumidor' : '' ?> Eletrônica</span><br>
            <span style="font-size:13px">Nº <?= h(str_pad((string) $nota['numero'], 9, '0', STR_PAD_LEFT)) ?><br>Série <?= h($nota['serie'] ?: '—') ?></span>
        </div>
    </div>
    <div class="bloco"><span class="rot">Chave de acesso</span><span class="chave"><?= h($chaveFmt) ?></span></div>
    <div class="linha">
        <div class="bloco"><span class="rot">Natureza da operação</span><span class="val"><?= h($nota['natureza'] ?: 'VENDA') ?></span></div>
        <div class="bloco"><span class="rot">Protocolo de autorização</span><span class="val"><?= h($nota['protocolo'] ?: ($doXml['protocolo']['numero'] ?? '—')) ?></span>
            <?php if (!empty($doXml['protocolo']['data'])): ?> <?= dataHoraBr($doXml['protocolo']['data'], true) ?><?php endif; ?></div>
        <div class="bloco"><span class="rot">Data de emissão</span><span class="val"><?= dataHoraBr($nota['data_emissao'], true) ?></span></div>
    </div>

    <h3>Destinatário / Consumidor</h3>
    <div class="linha">
        <div class="bloco" style="flex:2"><span class="rot">Nome</span><span class="val"><?= h($nota['destinatario_nome'] ?: ($nota['destinatario_doc'] ? '—' : 'CONSUMIDOR NÃO IDENTIFICADO')) ?></span></div>
        <div class="bloco"><span class="rot">CPF / CNPJ</span><span class="val"><?= h(Documento::formatar($nota['destinatario_doc']) ?: '—') ?></span></div>
        <div class="bloco"><span class="rot">Controle interno</span><span class="val"><?= $nota['comprador_tipo'] === 'CPF' ? 'Compra no CPF' : 'Compra no CNPJ (MEI)' ?></span></div>
    </div>

    <h3>Dados dos produtos</h3>
    <table>
        <thead><tr><th>#</th><th>Código</th><th>Descrição</th><th>NCM</th><th>CFOP</th><th>Un.</th><th class="num">Qtd.</th><th class="num">Vl. unit.</th><th class="num">Desc.</th><th class="num">Vl. total</th></tr></thead>
        <tbody>
        <?php if (!$itens): ?><tr><td colspan="10" style="text-align:center">Itens não disponíveis (resumo da nota).</td></tr><?php endif; ?>
        <?php foreach ($itens as $i => $it): ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><?= h($it['ean'] ?: $it['codigo']) ?></td>
                <td><?= h($it['descricao']) ?></td>
                <td><?= h($it['ncm']) ?></td>
                <td><?= h($it['cfop']) ?></td>
                <td><?= h($it['unidade']) ?></td>
                <td class="num"><?= number_format((float) $it['quantidade'], 3, ',', '.') ?></td>
                <td class="num"><?= number_format((float) $it['valor_unitario'], 2, ',', '.') ?></td>
                <td class="num"><?= (float) $it['valor_desconto'] > 0 ? number_format((float) $it['valor_desconto'], 2, ',', '.') : '' ?></td>
                <td class="num"><?= number_format((float) $it['valor_total'], 2, ',', '.') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <h3>Cálculo do imposto / totais</h3>
    <div class="linha">
        <div class="bloco"><span class="rot">Valor dos produtos</span><span class="val"><?= moeda($nota['valor_produtos']) ?></span></div>
        <div class="bloco"><span class="rot">Desconto</span><span class="val"><?= moeda($nota['valor_desconto']) ?></span></div>
        <div class="bloco"><span class="rot">Frete</span><span class="val"><?= moeda($nota['valor_frete']) ?></span></div>
        <div class="bloco"><span class="rot">Outras despesas</span><span class="val"><?= moeda($nota['valor_outros']) ?></span></div>
        <?php if (!empty($doXml['valor_tributos'])): ?>
            <div class="bloco"><span class="rot">Tributos aprox.</span><span class="val"><?= moeda($doXml['valor_tributos']) ?></span></div>
        <?php endif; ?>
        <div class="bloco" style="background:#f3f3f3"><span class="rot">Valor total da nota</span><span class="val" style="font-size:16px"><?= moeda($nota['valor_total']) ?></span></div>
    </div>
    <div class="bloco"><span class="rot">Forma de pagamento</span><?= h($nota['forma_pagamento'] ?: '—') ?></div>

    <h3>Informações complementares</h3>
    <div class="bloco" style="min-height:40px"><?= h($doXml['info_complementar'] ?? $nota['observacao'] ?? '') ?></div>
</div>
<?php endif; ?>
<?php rodapePagina(); ?>
