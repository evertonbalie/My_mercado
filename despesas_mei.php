<?php
require_once __DIR__ . '/nfe/NotasRepositorio.php';
require_once __DIR__ . '/nfe/layout.php';

date_default_timezone_set('America/Sao_Paulo');
$repo = new NotasRepositorio();
$cfg = $repo->configMei();
$anos = $repo->anosDisponiveis();
$ano = (int) ($_GET['ano'] ?? date('Y'));

$resumo = $repo->resumoAnual($ano);
$receita = $repo->receitaAnual($ano);
$receitaMensal = $repo->receitaMensalPdv($ano);
$limite = $repo->limiteDoAno($ano);

$totalCnpj = $resumo['totais']['CNPJ'];
$totalCpf = $resumo['totais']['CPF'];
$totalOutro = $resumo['totais']['OUTRO'];
$controleDestinatario = $repo->controlePorDestinatario($ano);
$revenda = $resumo['categorias']['CNPJ']['revenda'] ?? 0.0;
$fat = $receita['valor'];
$anoInicio = $cfg['inicio_atividade'] !== '' && (int) substr($cfg['inicio_atividade'], 0, 4) === $ano;

/** Faixa do medidor -> [classe de status, ícone, rótulo]. */
function faixa(float $pct, array $cortes): array
{
    foreach ($cortes as [$ate, $status, $icone, $rotulo]) {
        if ($pct <= $ate) {
            return [$status, $icone, $rotulo];
        }
    }
    return array_slice(end($cortes), 1);
}

$pctFat = $limite['valor'] > 0 ? $fat / $limite['valor'] * 100 : 0;
[$stFat, $icFat, $txtFat] = faixa($pctFat, [
    [80, 'bom', 'fa-circle-check', 'Dentro do limite'],
    [100, 'atencao', 'fa-triangle-exclamation', 'Perto do limite: planeje o restante do ano'],
    [120, 'serio', 'fa-circle-exclamation', 'Acima do limite (até 20%): desenquadramento a partir de janeiro do ano seguinte'],
    [PHP_INT_MAX, 'critico', 'fa-circle-xmark', 'Mais de 20% acima: desenquadramento retroativo a janeiro deste ano'],
]);

$tetoRevenda = $fat * 0.8;
$pctRevenda = $tetoRevenda > 0 ? $revenda / $tetoRevenda * 100 : ($revenda > 0 ? 999 : 0);
$saldoRevenda = $tetoRevenda - $revenda;
[$stRev, $icRev, $txtRev] = faixa($pctRevenda, [
    [85, 'bom', 'fa-circle-check', 'Compras para revenda compatíveis com o faturamento'],
    [100, 'atencao', 'fa-triangle-exclamation', 'Compras perto de 80% do faturamento'],
    [PHP_INT_MAX, 'critico', 'fa-circle-exclamation', 'Compras para revenda acima de 80% do faturamento'],
]);

$tetoDespesas = $fat * 1.2;
$pctDesp = $tetoDespesas > 0 ? $totalCnpj / $tetoDespesas * 100 : ($totalCnpj > 0 ? 999 : 0);
[$stDesp, $icDesp, $txtDesp] = faixa($pctDesp, [
    [85, 'bom', 'fa-circle-check', 'Despesas do CNPJ compatíveis com as receitas'],
    [100, 'atencao', 'fa-triangle-exclamation', 'Despesas perto de 120% das receitas'],
    [PHP_INT_MAX, 'critico', 'fa-circle-exclamation', 'Despesas do CNPJ superam as receitas em mais de 20%'],
]);

$meses = [1 => 'Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
$serieCnpj = $serieCpf = $serieOutro = $serieReceita = [];
foreach ($meses as $m => $_) {
    $serieCnpj[] = round($resumo['mensal'][$m]['CNPJ'], 2);
    $serieCpf[] = round($resumo['mensal'][$m]['CPF'], 2);
    $serieOutro[] = round($resumo['mensal'][$m]['OUTRO'], 2);
    $serieReceita[] = round($receitaMensal[$m], 2);
}

function medidor(string $titulo, float $valor, float $teto, float $pct, string $status, string $icone, string $texto, string $nota): void
{
    $largura = max(0, min(100, $pct));
    ?>
    <div class="medidor">
        <div class="medidor-topo"><b><?= h($titulo) ?></b><span class="num"><?= moeda($valor) ?> <span class="muted">de <?= moeda($teto) ?></span></span></div>
        <div class="barra" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= round($pct) ?>" aria-label="<?= h($titulo) ?>">
            <div class="barra-cheia st-<?= $status ?>" style="width: <?= $largura ?>%"></div>
        </div>
        <div class="medidor-rodape">
            <span class="status"><i class="fas <?= $icone ?> ic-<?= $status ?>"></i> <?= h($texto) ?></span>
            <b><?= $pct >= 999 ? '—' : number_format($pct, 1, ',', '.') . '%' ?></b>
        </div>
        <div class="muted" style="margin-top:4px"><?= $nota ?></div>
    </div>
    <?php
}

topoPagina('Despesas & Limite MEI', 'despesas');
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<style>
    :root { --s-cnpj: #257de0; --s-cpf: #f47230; --s-outro: #8a8f98; --bom: #0aac23; --atencao: #fbb315; --serio: #f18a59; --critico: #dc3c3d; }
    .tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; margin-bottom: 20px; }
    .tile { background: #fff; border-radius: 10px; padding: 16px 18px; box-shadow: 0 2px 10px rgba(0,0,0,.08); }
    .tile .rot { font-size: .85em; color: #666; font-weight: 600; }
    .tile .valor { font-size: 1.7em; font-weight: 700; margin: 4px 0 2px; color: #191919; }
    .marca { display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: 6px; vertical-align: middle; }
    .medidor { padding: 14px 0; border-bottom: 1px solid #eee; }
    .medidor:last-child { border-bottom: none; }
    .medidor-topo, .medidor-rodape { display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
    .barra { height: 14px; background: #efefef; border-radius: 7px; overflow: hidden; margin: 8px 0 6px; }
    .barra-cheia { height: 100%; border-radius: 7px; }
    .st-bom { background: var(--bom); } .st-atencao { background: var(--atencao); } .st-serio { background: var(--serio); } .st-critico { background: var(--critico); }
    .ic-bom { color: var(--bom); } .ic-atencao { color: #b07a00; } .ic-serio { color: #c8602f; } .ic-critico { color: var(--critico); }
    .colunas { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
    @media (max-width: 800px) { .colunas { grid-template-columns: 1fr; } }
    .grafico { position: relative; height: 300px; }
    details summary { cursor: pointer; font-weight: 600; color: #007bff; margin-top: 12px; }
</style>

<div class="card" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px">
    <h1 style="margin:0"><i class="fas fa-scale-balanced"></i> Despesas &amp; Limite MEI <?= $ano ?></h1>
    <form style="display:flex; gap:8px; align-items:center">
        <label for="ano" style="margin:0">Ano</label>
        <select id="ano" name="ano" onchange="this.form.submit()" style="width:auto">
            <?php foreach ($anos as $a): ?><option <?= $a === $ano ? 'selected' : '' ?>><?= $a ?></option><?php endforeach; ?>
        </select>
    </form>
</div>

<?php if (!$cfg['cnpj']): ?>
    <div class="alerta alerta-aviso"><i class="fas fa-circle-info"></i> Preencha o <b>CNPJ do MEI</b> em <a href="#config">Configurações do MEI</a>: sem ele nenhuma nota é contabilizada nas despesas, compras ou limite. CPF e outros documentos ficam só no controle.</div>
<?php endif; ?>
<?php if ($resumo['sem_data']): ?>
    <div class="alerta alerta-aviso"><i class="fas fa-calendar-xmark"></i> <?= $resumo['sem_data'] ?> nota(s) sem data de emissão não entram nos totais por ano.</div>
<?php endif; ?>

<div class="tiles">
    <div class="tile"><div class="rot"><span class="marca" style="background:var(--s-cnpj)"></span>CNPJ do MEI (conta)</div>
        <div class="valor"><?= moeda($totalCnpj) ?></div><div class="muted"><?= $resumo['qtd']['CNPJ'] ?> notas • revenda <?= moeda($revenda) ?></div></div>
    <div class="tile"><div class="rot">Pode comprar p/ revenda (80%)</div>
        <div class="valor" style="color:<?= $saldoRevenda >= 0 ? '#0aac23' : '#dc3c3d' ?>"><?= moeda(max(0,$saldoRevenda)) ?></div>
        <div class="muted"><?= $saldoRevenda >= 0 ? 'saldo até o teto de 80% do faturamento' : 'excedeu ' . moeda(abs($saldoRevenda)) . ' do teto de 80%' ?></div></div>
    <div class="tile"><div class="rot"><span class="marca" style="background:var(--s-cpf)"></span>Meu CPF (fora do MEI)</div>
        <div class="valor"><?= moeda($totalCpf) ?></div><div class="muted"><?= $resumo['qtd']['CPF'] ?> notas · só controle</div></div>
    <div class="tile"><div class="rot"><span class="marca" style="background:var(--s-outro)"></span>Outros CPF/CNPJ (fora)</div>
        <div class="valor"><?= moeda($totalOutro) ?></div><div class="muted"><?= $resumo['qtd']['OUTRO'] ?> notas · não contabilizam</div></div>
    <div class="tile"><div class="rot">Total controlado (todos)</div>
        <div class="valor"><?= moeda($totalCnpj + $totalCpf + $totalOutro) ?></div><div class="muted"><?= $resumo['qtd']['CNPJ'] + $resumo['qtd']['CPF'] + $resumo['qtd']['OUTRO'] ?> notas no ano</div></div>
    <div class="tile"><div class="rot">Faturamento do MEI</div>
        <div class="valor"><?= moeda($fat) ?></div>
        <div class="muted"><?= ['informada' => 'valor informado manualmente', 'lancamentos' => 'soma dos <a href="lancamentos_mei.php">Lançamentos MEI</a>', 'pdv' => 'soma das vendas do PDV'][$receita['fonte']] ?></div></div>
</div>

<div class="card">
    <h2><i class="fas fa-gauge-high"></i> Limites do MEI em <?= $ano ?></h2>
    <?php
    medidor('Faturamento x limite anual', $fat, $limite['valor'], $pctFat, $stFat, $icFat, $txtFat,
        $limite['proporcional']
            ? 'Ano de abertura: limite proporcional de ' . $limite['meses'] . ' meses × ' . moeda($cfg['limite_anual'] / 12) . '. Restam ' . moeda(max(0, $limite['valor'] - $fat)) . '.'
            : 'Restam ' . moeda(max(0, $limite['valor'] - $fat)) . ' para faturar no ano · média mensal possível: ' . moeda($limite['valor'] / 12) . '.');

    medidor('Compras para revenda x 80% do faturamento', $revenda, $tetoRevenda, $pctRevenda, $stRev, $icRev, $txtRev,
        ($anoInicio ? '<b>Ano de início de atividade: esta regra não se aplica.</b> ' : '')
        . 'Regra do MEI: compras para revenda devem ficar até 80% da receita bruta. '
        . 'Somente notas com destinatário = CNPJ do MEI entram: ' . moeda($revenda) . '. '
        . ($saldoRevenda >= 0
            ? 'Ainda pode comprar para revenda: ' . moeda($saldoRevenda) . '.'
            : 'Excesso sobre 80%: ' . moeda(abs($saldoRevenda)) . '.')
        . ' (teto por faturamento atual: ' . moeda($tetoRevenda) . '; teto no limite anual: ' . moeda($limite['valor'] * 0.8) . ').');

    medidor('Despesas totais do CNPJ x 120% do faturamento', $totalCnpj, $tetoDespesas, $pctDesp, $stDesp, $icDesp, $txtDesp,
        ($anoInicio ? '<b>Ano de início de atividade: esta regra não se aplica.</b> ' : '')
        . 'Despesas pagas mais de 20% acima das receitas do período também são motivo de exclusão.');
    ?>
    <p class="muted" style="margin-bottom:0">Referência: LC 123/2006, art. 18-A (limite) e art. 29, IX e XII (despesas e compras). Confirme os valores vigentes com seu contador.</p>
</div>

<div class="card">
    <h2>Compras por mês em <?= $ano ?>, por destinatário (R$)</h2>
    <div class="grafico"><canvas id="grafMensal" aria-label="Gráfico de compras mensais por destinatário"></canvas></div>
    <details>
        <summary>Ver como tabela</summary>
        <table style="margin-top:10px">
            <thead><tr><th>Mês</th><th class="num">CNPJ MEI</th><th class="num">Meu CPF</th><th class="num">Outros</th><th class="num">Revenda (CNPJ)</th><th class="num">Vendas PDV</th><th class="num">CNPJ acumulado</th></tr></thead>
            <tbody>
            <?php $acum = 0; foreach ($meses as $m => $nome): $acum += $resumo['mensal'][$m]['CNPJ']; ?>
                <tr><td><?= $nome ?></td><td class="num"><?= moeda($resumo['mensal'][$m]['CNPJ']) ?></td><td class="num"><?= moeda($resumo['mensal'][$m]['CPF']) ?></td>
                    <td class="num"><?= moeda($resumo['mensal'][$m]['OUTRO']) ?></td>
                    <td class="num"><?= moeda($resumo['mensal'][$m]['revenda']) ?></td><td class="num"><?= moeda($receitaMensal[$m]) ?></td><td class="num"><?= moeda($acum) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </details>
</div>

<div class="colunas">
    <div class="card">
        <h2>Por categoria</h2>
        <table>
            <thead><tr><th>Categoria</th><th class="num">CNPJ MEI</th><th class="num">Meu CPF</th><th class="num">Outros</th></tr></thead>
            <tbody>
            <?php foreach (NotasRepositorio::CATEGORIAS as $k => $rot): ?>
                <tr><td><?= h($rot) ?></td>
                    <td class="num"><?= moeda($resumo['categorias']['CNPJ'][$k] ?? 0) ?></td>
                    <td class="num"><?= moeda($resumo['categorias']['CPF'][$k] ?? 0) ?></td>
                    <td class="num"><?= moeda($resumo['categorias']['OUTRO'][$k] ?? 0) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="muted">Para mudar CPF/CNPJ ou a categoria de uma nota, use a lista em <a href="notas_fiscais.php?ano=<?= $ano ?>">Notas Fiscais</a>.</p>
        <p class="muted" style="margin-top:8px"><b>Regra deste app:</b> entra nas despesas/compras e no cálculo dos 80% <b>somente</b> a nota cujo destinatário é o <b>CNPJ do MEI</b> configurado. Meu CPF e Outros CPF/CNPJ ficam no controle, mas não contabilizam.</p>
    </div>
    <div class="card">
        <h2>Maiores fornecedores</h2>
        <table>
            <thead><tr><th>Fornecedor</th><th></th><th class="num">Notas</th><th class="num">Total</th></tr></thead>
            <tbody>
            <?php if (!$resumo['fornecedores']): ?><tr><td colspan="4" class="muted">Nenhuma nota no ano.</td></tr><?php endif; ?>
            <?php foreach ($resumo['fornecedores'] as $f): ?>
                <tr><td><?= h($f['emitente_nome'] ?: '—') ?><br><span class="muted"><?= h(Documento::formatar($f['emitente_cnpj'])) ?></span></td>
                    <td><span class="tag <?= $f['comprador_tipo'] === 'CNPJ' ? 'tag-cnpj' : ($f['comprador_tipo'] === 'CPF' ? 'tag-cpf' : 'tag-cinza') ?>"><?= h(NotasRepositorio::TIPOS_COMPRADOR[$f['comprador_tipo']] ?? $f['comprador_tipo']) ?></span></td>
                    <td class="num"><?= (int) $f['qtd'] ?></td><td class="num"><?= moeda($f['total']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <h2><i class="fas fa-address-card"></i> Controle por destinatário em <?= $ano ?></h2>
    <?php if (!$controleDestinatario): ?>
        <p class="muted" style="margin-bottom:0">Nenhuma nota com destinatário informado neste ano.</p>
    <?php else: ?>
        <div style="overflow-x:auto">
        <table>
            <thead><tr><th>Documento</th><th>Destinatário</th><th>Classificação</th><th class="num">Notas</th><th class="num">Total</th><th>Conta no MEI?</th></tr></thead>
            <tbody>
            <?php foreach ($controleDestinatario as $c): ?>
                <tr>
                    <td><?= h(Documento::formatar($c['destinatario_doc']) ?: '—') ?></td>
                    <td><?= h($c['destinatario_nome'] ?: '—') ?></td>
                    <td><?= h(NotasRepositorio::TIPOS_COMPRADOR[$c['comprador_tipo']] ?? $c['comprador_tipo']) ?></td>
                    <td class="num"><?= (int) $c['qtd'] ?></td>
                    <td class="num"><?= moeda($c['total']) ?></td>
                    <td><span class="tag <?= $c['comprador_tipo'] === 'CNPJ' ? 'tag-cnpj' : 'tag-cinza' ?>"><?= $c['comprador_tipo'] === 'CNPJ' ? 'Sim' : 'Não' ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
    <p class="muted" style="margin-bottom:0">CPF e outros documentos ficam aqui só para controle: não entram nas despesas, compras nem limite do MEI.</p>
</div>

<div class="card" id="config">
    <h2><i class="fas fa-gear"></i> Configurações do MEI</h2>
    <form id="formConfig" class="grade" onsubmit="return salvarConfig(event)">
        <div><label>Nome / razão social</label><input name="nome" value="<?= h($cfg['nome']) ?>"></div>
        <div><label>CNPJ do MEI</label><input name="cnpj" value="<?= h(Documento::formatar($cfg['cnpj'])) ?>" placeholder="00.000.000/0001-00"></div>
        <div><label>Seu CPF</label><input name="cpf" value="<?= h(Documento::formatar($cfg['cpf'])) ?>" placeholder="000.000.000-00"></div>
        <div><label>Limite anual de faturamento (R$)</label><input name="limite_anual" value="<?= number_format($cfg['limite_anual'], 2, ',', '.') ?>"></div>
        <div><label>Início da atividade (mês)</label><input type="month" name="inicio_atividade" value="<?= h(substr($cfg['inicio_atividade'], 0, 7)) ?>"></div>
        <div><label>Faturamento de <?= $ano ?> (deixe vazio = PDV)</label>
            <input name="receita_valor" value="<?= $receita['manual'] !== null ? number_format($receita['manual'], 2, ',', '.') : '' ?>" placeholder="PDV: <?= number_format($receita['pdv'], 2, ',', '.') ?>">
            <input type="hidden" name="receita_ano" value="<?= $ano ?>"></div>
        <div style="align-self:end"><button class="btn btn-verde"><i class="fas fa-floppy-disk"></i> Salvar</button></div>
    </form>
    <div id="msgConfig"></div>

    <h2 style="margin-top:24px">Compras antigas</h2>
    <p class="muted">Traz as notas que já estavam no comparador de preços (importadas antes deste módulo) para o controle de despesas, agrupadas por chave.</p>
    <div class="linha-acoes">
        <select id="histComprador" style="width:auto"><option value="CNPJ">Lançar como CNPJ do MEI</option><option value="CPF">Lançar como meu CPF</option><option value="OUTRO">Lançar como outro CPF/CNPJ (controle)</option></select>
        <button class="btn btn-roxo" onclick="importarHistorico(this)"><i class="fas fa-clock-rotate-left"></i> Importar histórico</button>
        <button class="btn btn-claro" onclick="reclassificarAuto(this)"><i class="fas fa-wand-magic-sparkles"></i> Separar por documento (MEI x fora)</button>
        <span id="msgHistorico" class="muted"></span>
    </div>
    <p class="muted" style="margin-top:8px">Só o documento igual ao CNPJ do MEI configurado entra nas contas. A separação automática usa o destinatário salvo na nota/XML; se não houver destinatário, a nota vai para "Outros" (fora do MEI) e pode ser ajustada em Notas Fiscais.</p>
</div>

<script>
const reais = v => 'R$ ' + Number(v || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

new Chart(document.getElementById('grafMensal'), {
    type: 'bar',
    data: {
        labels: <?= json_encode(array_values($meses)) ?>,
        datasets: [
            { label: 'CNPJ do MEI', data: <?= json_encode($serieCnpj) ?>, backgroundColor: '#257de0', borderRadius: { topLeft: 4, topRight: 4 }, borderSkipped: 'bottom', borderColor: '#ffffff', borderWidth: { left: 1, right: 1 } },
            { label: 'Meu CPF', data: <?= json_encode($serieCpf) ?>, backgroundColor: '#f47230', borderRadius: { topLeft: 4, topRight: 4 }, borderSkipped: 'bottom', borderColor: '#ffffff', borderWidth: { left: 1, right: 1 } },
            { label: 'Outros CPF/CNPJ', data: <?= json_encode($serieOutro) ?>, backgroundColor: '#8a8f98', borderRadius: { topLeft: 4, topRight: 4 }, borderSkipped: 'bottom', borderColor: '#ffffff', borderWidth: { left: 1, right: 1 } },
        ],
    },
    options: {
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        datasets: { bar: { barPercentage: 0.8, categoryPercentage: 0.7 } },
        plugins: {
            legend: { position: 'top', align: 'start', labels: { color: '#191919', usePointStyle: true, pointStyle: 'rectRounded' } },
            tooltip: { callbacks: { label: c => ` ${c.dataset.label}: ${reais(c.parsed.y)}` } },
        },
        scales: {
            x: { grid: { display: false }, ticks: { color: '#666666' } },
            y: { beginAtZero: true, grid: { color: '#efefef' }, border: { display: false },
                 ticks: { color: '#666666', callback: v => 'R$ ' + Number(v).toLocaleString('pt-BR') } },
        },
    },
});

async function salvarConfig(ev) {
    ev.preventDefault();
    const f = new FormData(ev.target); f.append('acao', 'config_mei');
    const r = await (await fetch('nfe_api.php', { method: 'POST', body: f })).json();
    document.getElementById('msgConfig').innerHTML = r.ok
        ? '<div class="alerta alerta-ok">Configurações salvas.</div>'
        : `<div class="alerta alerta-erro">${String(r.erro).replace(/</g, '&lt;')}</div>`;
    if (r.ok) setTimeout(() => location.reload(), 1200);
}

async function importarHistorico(btn) {
    if (!confirm('Importar as compras antigas para o controle de notas?')) return;
    btn.disabled = true;
    const f = new FormData(); f.append('acao', 'importar_historico'); f.append('comprador', document.getElementById('histComprador').value);
    const r = await (await fetch('nfe_api.php', { method: 'POST', body: f })).json();
    btn.disabled = false;
    alert(r.ok ? r.criadas + ' nota(s) importada(s) do histórico.' : r.erro);
    if (r.ok) location.reload();
}

async function reclassificarAuto(btn) {
    btn.disabled = true;
    const msg = document.getElementById('msgHistorico');
    msg.textContent = 'Separando documentos...';
    const f = new FormData(); f.append('acao', 'reclassificar_auto'); f.append('ano', '<?= $ano ?>');
    const r = await (await fetch('nfe_api.php', { method: 'POST', body: f })).json();
    btn.disabled = false;
    msg.textContent = r.ok ? ('Analisadas: ' + r.total + ' | Reclassificadas: ' + r.alteradas) : (r.erro || 'Falha');
    if (r.ok && r.alteradas > 0) setTimeout(() => location.reload(), 800);
}
</script>
<?php rodapePagina(); ?>
