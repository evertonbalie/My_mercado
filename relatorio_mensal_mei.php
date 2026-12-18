<?php
/** Relatório Mensal das Receitas Brutas (modelo do Anexo da Resolução CGSN), pronto para imprimir e assinar. */
require_once __DIR__ . '/nfe/LancamentosMei.php';
require_once __DIR__ . '/nfe/layout.php';

date_default_timezone_set('America/Sao_Paulo');
$lanc = new LancamentosMei();
$mes = preg_match('/^\d{4}-\d{2}$/', $_GET['mes'] ?? '') ? $_GET['mes'] : date('Y-m');
$r = $lanc->resumoMes($mes);
$rel = $r['relatorio'];

$cnpj = preg_replace('/\D/', '', (string) $lanc->config('mei_cnpj', ''));
$cnpjFmt = strlen($cnpj) === 14 ? vsprintf('%s.%s.%s/%s-%s', [substr($cnpj, 0, 2), substr($cnpj, 2, 3), substr($cnpj, 5, 3), substr($cnpj, 8, 4), substr($cnpj, 12, 2)]) : '';
$nome = (string) $lanc->config('mei_nome', '');
$meses = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
$periodo = ucfirst($meses[(int) substr($mes, 5, 2)]) . ' de ' . substr($mes, 0, 4);

$comercio = $rel['comercio']['sem_nf'] + $rel['comercio']['com_nf'];
$industria = $rel['industria']['sem_nf'] + $rel['industria']['com_nf'];
$servico = $rel['servico']['sem_nf'] + $rel['servico']['com_nf'];

// Notas de compra do mês no CNPJ (documentos que devem ficar anexados)
$notas = [];
try {
    $st = $lanc->pdo()->prepare("SELECT data_emissao, numero, emitente_nome, valor_total FROM notas_fiscais
        WHERE strftime('%Y-%m', data_emissao) = ? AND comprador_tipo = 'CNPJ' ORDER BY data_emissao");
    $st->execute([$mes]);
    $notas = $st->fetchAll();
} catch (Throwable $e) {
}

topoPagina('Relatório Mensal ' . $mes, 'lancamentos');
?>
<style>
    .rel { max-width: 820px; margin: 0 auto; }
    .rel table td { border: 1px solid #999; padding: 8px 10px; }
    .rel .secao td { background: #e9ecef; font-weight: 700; }
    .rel .total td { font-weight: 700; }
    .assinatura { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 50px; text-align: center; }
    .assinatura div { border-top: 1px solid #333; padding-top: 6px; }
    @media print { .card { padding: 0; } }
</style>

<div class="card rel nao-imprimir" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; justify-content:space-between">
    <form style="display:flex; gap:8px; align-items:center">
        <label style="margin:0">Mês</label><input type="month" name="mes" value="<?= h($mes) ?>" onchange="this.form.submit()" style="width:auto">
    </form>
    <div style="display:flex; gap:8px">
        <a class="btn btn-claro" href="lancamentos_mei.php?mes=<?= h($mes) ?>"><i class="fas fa-arrow-left"></i> Lançamentos</a>
        <button class="btn btn-roxo" onclick="print()"><i class="fas fa-print"></i> Imprimir</button>
    </div>
</div>
<?php if ($r['a_classificar'] > 0): ?>
    <div class="alerta alerta-aviso rel nao-imprimir"><i class="fas fa-triangle-exclamation"></i> Há <?= $r['a_classificar'] ?> lançamento(s) "a classificar" neste mês. Classifique antes de imprimir.</div>
<?php endif; ?>
<?php if (!$cnpjFmt): ?>
    <div class="alerta alerta-aviso rel nao-imprimir">CNPJ do MEI não configurado: preencha em <a href="despesas_mei.php#config">Despesas &amp; Limite MEI</a>.</div>
<?php endif; ?>

<div class="card rel">
    <h2 style="text-align:center; margin-bottom:4px">RELATÓRIO MENSAL DAS RECEITAS BRUTAS</h2>
    <p style="text-align:center; margin-top:0" class="muted">Microempreendedor Individual</p>
    <table>
        <tr><td style="width:40%">CNPJ</td><td><?= h($cnpjFmt ?: '____________________') ?></td></tr>
        <tr><td>Empreendedor individual</td><td><?= h($nome ?: '____________________') ?></td></tr>
        <tr><td>Período de apuração</td><td><?= h($periodo) ?></td></tr>
    </table>
    <br>
    <table>
        <tr class="secao"><td colspan="2">RECEITA BRUTA MENSAL – REVENDA DE MERCADORIAS (COMÉRCIO)</td></tr>
        <tr><td>I – Revenda de mercadorias com dispensa de emissão de documento fiscal</td><td class="num"><?= moeda($rel['comercio']['sem_nf']) ?></td></tr>
        <tr><td>II – Revenda de mercadorias com documento fiscal emitido</td><td class="num"><?= moeda($rel['comercio']['com_nf']) ?></td></tr>
        <tr class="total"><td>III – Total das receitas com revenda de mercadorias (I + II)</td><td class="num"><?= moeda($comercio) ?></td></tr>

        <tr class="secao"><td colspan="2">RECEITA BRUTA MENSAL – VENDA DE PRODUTOS INDUSTRIALIZADOS (INDÚSTRIA)</td></tr>
        <tr><td>IV – Venda de produtos industrializados com dispensa de emissão de documento fiscal</td><td class="num"><?= moeda($rel['industria']['sem_nf']) ?></td></tr>
        <tr><td>V – Venda de produtos industrializados com documento fiscal emitido</td><td class="num"><?= moeda($rel['industria']['com_nf']) ?></td></tr>
        <tr class="total"><td>VI – Total das receitas com venda de produtos industrializados (IV + V)</td><td class="num"><?= moeda($industria) ?></td></tr>

        <tr class="secao"><td colspan="2">RECEITA BRUTA MENSAL – PRESTAÇÃO DE SERVIÇOS</td></tr>
        <tr><td>VII – Receita com prestação de serviços com dispensa de emissão de documento fiscal</td><td class="num"><?= moeda($rel['servico']['sem_nf']) ?></td></tr>
        <tr><td>VIII – Receita com prestação de serviços com documento fiscal emitido</td><td class="num"><?= moeda($rel['servico']['com_nf']) ?></td></tr>
        <tr class="total"><td>IX – Total das receitas com prestação de serviços (VII + VIII)</td><td class="num"><?= moeda($servico) ?></td></tr>

        <tr class="secao"><td>X – Total geral das receitas brutas no mês (III + VI + IX)</td><td class="num"><?= moeda($comercio + $industria + $servico) ?></td></tr>
    </table>

    <div class="assinatura">
        <div>Local e data</div>
        <div>Assinatura do empresário</div>
    </div>

    <p style="margin-top:30px; font-size:.9em"><b>Encontram-se anexados a este relatório:</b> os documentos fiscais comprobatórios das entradas de mercadorias e serviços tomados referentes ao período; as notas fiscais relativas às operações ou prestações realizadas eventualmente emitidas.</p>

    <h3 style="margin-top:24px; font-size:1em">Composição da receita (controle interno)</h3>
    <table>
        <?php foreach ($r['por_forma'] as $forma => $valor): ?>
            <tr><td>Vendas – <?= h(LancamentosMei::FORMAS[$forma] ?? $forma) ?></td><td class="num"><?= moeda($valor) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$r['por_forma']): ?><tr><td colspan="2" class="muted">Sem receitas lançadas.</td></tr><?php endif; ?>
    </table>

    <?php if ($notas): ?>
        <h3 style="margin-top:24px; font-size:1em">Notas de compra do mês no CNPJ (anexar)</h3>
        <table>
            <?php foreach ($notas as $n): ?>
                <tr><td><?= dataHoraBr($n['data_emissao']) ?></td><td>NF <?= h($n['numero']) ?> · <?= h($n['emitente_nome']) ?></td><td class="num"><?= moeda($n['valor_total']) ?></td></tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
    <p class="muted nao-imprimir" style="margin-top:16px">Guarde o relatório assinado com os documentos por 5 anos. Ele deve estar pronto até o dia 20 do mês seguinte.</p>
</div>
<?php rodapePagina(); ?>
