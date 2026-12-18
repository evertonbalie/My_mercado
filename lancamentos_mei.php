<?php
require_once __DIR__ . '/nfe/LancamentosMei.php';
require_once __DIR__ . '/nfe/layout.php';

date_default_timezone_set('America/Sao_Paulo');
$lanc = new LancamentosMei();

$meses = $lanc->mesesDisponiveis();
$mes = preg_match('/^\d{4}-\d{2}$/', $_GET['mes'] ?? '') ? $_GET['mes'] : ($meses[0] ?? date('Y-m'));
if (!in_array($mes, $meses, true)) {
    $meses[] = $mes;
    rsort($meses);
}
$filtro = [
    'tipo' => in_array($_GET['tipo'] ?? '', ['entrada', 'saida'], true) ? $_GET['tipo'] : '',
    'categoria_id' => (int) ($_GET['categoria'] ?? 0),
    'busca' => trim((string) ($_GET['busca'] ?? '')),
];
$lista = $lanc->lancamentosDoMes($mes, $filtro);
$resumo = $lanc->resumoMes($mes);
$categorias = $lanc->categorias();
$regras = $lanc->regras();
$formasPg = $lanc->formasPagamento();
$taxaCartao = (float) $lanc->config('mei_taxa_cartao_media', 0);
$aba = $_GET['aba'] ?? 'lancamentos';

$nomeMes = static function (string $ym): string {
    $n = ['', 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];
    return $n[(int) substr($ym, 5, 2)] . '/' . substr($ym, 0, 4);
};
$catPorTipo = ['entrada' => [], 'saida' => []];
foreach ($categorias as $c) {
    $catPorTipo[$c['tipo']][] = $c;
}
$totalLista = ['entrada' => 0.0, 'saida' => 0.0];
foreach ($lista as $l) {
    $totalLista[$l['tipo']] += (float) $l['valor'];
}

topoPagina('Lançamentos MEI', 'lancamentos');
?>
<style>
    .tiles { display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); margin-bottom: 20px; }
    .tile { background: #fff; border-radius: 10px; padding: 14px 16px; box-shadow: 0 2px 10px rgba(0,0,0,.08); }
    .tile .rot { font-size: .8em; color: #666; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; }
    .tile .valor { font-size: 1.45em; font-weight: 700; margin: 4px 0; }
    .entrada { color: #0a7d24; } .saida { color: #c62828; }
    .tag-receita { background: #d1e7dd; color: #0f5132; } .tag-nao { background: #e2e3e5; color: #41464b; }
    .tag-classificar { background: #fff3cd; color: #997404; } .tag-conferir { background: #f8d7da; color: #842029; }
    .filtros { display: grid; gap: 10px; grid-template-columns: 140px 1fr 1fr auto; align-items: end; margin-bottom: 14px; }
    @media (max-width: 760px) { .filtros { grid-template-columns: 1fr 1fr; } }
    .barra-lote { display: none; gap: 8px; align-items: center; background: #e7f1ff; padding: 10px; border-radius: 8px; margin-bottom: 10px; flex-wrap: wrap; }
    .barra-lote select { width: auto; flex: 1; min-width: 200px; }
    .tabela-wrap { overflow-x: auto; }
    td .sub { display: block; font-size: 12px; color: #777; }
    .modal { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.45); z-index: 1000; align-items: flex-start; justify-content: center; padding: 30px 12px; overflow-y: auto; }
    .modal.aberto { display: flex; }
    .modal .card { width: 100%; max-width: 620px; margin: 0; }
    .lista-pdv { list-style: none; padding: 0; margin: 8px 0; }
    .lista-pdv li { display: flex; justify-content: space-between; padding: 6px 0; border-bottom: 1px dashed #ddd; }
    .dica { background: #f8f9fa; border-left: 4px solid #28a745; padding: 10px 14px; border-radius: 6px; margin: 10px 0; font-size: .92em; }
    .acoes-linha { white-space: nowrap; }
</style>

<div class="card" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px">
    <h1 style="margin:0"><i class="fas fa-book"></i> Lançamentos MEI · <?= h($nomeMes($mes)) ?></h1>
    <form style="display:flex; gap:8px; align-items:center; flex-wrap:wrap">
        <input type="hidden" name="aba" value="<?= h($aba) ?>">
        <select name="mes" onchange="this.form.submit()" style="width:auto">
            <?php foreach ($meses as $m): ?><option value="<?= h($m) ?>" <?= $m === $mes ? 'selected' : '' ?>><?= h($nomeMes($m)) ?></option><?php endforeach; ?>
        </select>
        <button type="button" class="btn btn-verde" onclick="abrirLancamento()"><i class="fas fa-plus"></i> Novo lançamento</button>
        <a class="btn btn-roxo" href="relatorio_mensal_mei.php?mes=<?= h($mes) ?>" target="_blank"><i class="fas fa-print"></i> Relatório mensal</a>
    </form>
</div>

<div class="tiles">
    <div class="tile"><div class="rot">Receita bruta do mês</div>
        <div class="valor entrada"><?= moeda($resumo['receita_bruta']) ?></div>
        <div class="muted">vai para o Relatório Mensal</div></div>
    <?php foreach (['pix' => 'Pix', 'cartao' => 'Cartão', 'dinheiro' => 'Dinheiro'] as $f => $rot): ?>
        <div class="tile"><div class="rot">Vendas · <?= $rot ?></div>
            <div class="valor"><?= moeda($resumo['por_forma'][$f] ?? 0) ?></div>
            <div class="muted"><?= $resumo['receita_bruta'] > 0 ? number_format(($resumo['por_forma'][$f] ?? 0) / $resumo['receita_bruta'] * 100, 1, ',', '.') . '% da receita' : '—' ?></div></div>
    <?php endforeach; ?>
    <div class="tile"><div class="rot">Saídas do mês</div>
        <div class="valor saida"><?= moeda($resumo['saidas']) ?></div>
        <div class="muted">não é receita (entradas): <?= moeda($resumo['nao_receita']) ?></div></div>
</div>

<?php if ($resumo['a_classificar'] > 0): ?>
    <div class="alerta alerta-aviso"><i class="fas fa-triangle-exclamation"></i> <b><?= $resumo['a_classificar'] ?></b> lançamento(s) "a classificar" neste mês. Confira e escolha a categoria certa (ou crie uma regra para os próximos).</div>
<?php endif; ?>
<?php if (empty($resumo['por_forma']['dinheiro']) && $resumo['receita_bruta'] > 0): ?>
    <div class="alerta alerta-info"><i class="fas fa-money-bill-wave"></i> Nenhuma venda em <b>dinheiro</b> lançada neste mês. Se você recebeu em espécie, faça o <a href="#" onclick="mostrarAba('caixa');return false">fechamento de caixa</a> de cada dia.</div>
<?php endif; ?>
<?php if ($taxaCartao <= 0 && !empty($resumo['por_forma']['cartao'])): ?>
    <div class="alerta alerta-info"><i class="fas fa-credit-card"></i> Os depósitos de cartão estão pelo valor <b>líquido</b> (já sem a taxa). A receita do MEI é o valor <b>bruto</b>: informe a taxa média da maquininha na aba <a href="#" onclick="mostrarAba('importar');return false">Importar extrato</a> ou edite o valor bruto nos lançamentos.</div>
<?php endif; ?>

<div class="card">
    <div class="abas">
        <button data-aba="lancamentos" onclick="mostrarAba('lancamentos')"><i class="fas fa-list"></i> Lançamentos</button>
        <button data-aba="caixa" onclick="mostrarAba('caixa')"><i class="fas fa-cash-register"></i> Fechamento de caixa</button>
        <button data-aba="importar" onclick="mostrarAba('importar')"><i class="fas fa-file-csv"></i> Importar extrato</button>
        <button data-aba="categorias" onclick="mostrarAba('categorias')"><i class="fas fa-tags"></i> Categorias e regras</button>
        <button data-aba="formas" onclick="mostrarAba('formas')"><i class="fas fa-credit-card"></i> Formas de pagamento</button>
    </div>

    <!-- ===================== LANÇAMENTOS ===================== -->
    <div class="aba" id="aba-lancamentos">
        <form class="filtros">
            <input type="hidden" name="mes" value="<?= h($mes) ?>">
            <div><label>Tipo</label><select name="tipo" onchange="this.form.submit()">
                <option value="">Todos</option>
                <option value="entrada" <?= $filtro['tipo'] === 'entrada' ? 'selected' : '' ?>>Entradas</option>
                <option value="saida" <?= $filtro['tipo'] === 'saida' ? 'selected' : '' ?>>Saídas</option>
            </select></div>
            <div><label>Categoria</label><select name="categoria" onchange="this.form.submit()">
                <option value="">Todas</option>
                <?php foreach (['entrada' => 'Entradas', 'saida' => 'Saídas'] as $t => $rot): ?>
                    <optgroup label="<?= $rot ?>">
                        <?php foreach ($catPorTipo[$t] as $c): ?><option value="<?= $c['id'] ?>" <?= $filtro['categoria_id'] === (int) $c['id'] ? 'selected' : '' ?>><?= h($c['nome']) ?></option><?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select></div>
            <div><label>Buscar</label><input name="busca" value="<?= h($filtro['busca']) ?>" placeholder="Nome ou descrição"></div>
            <button class="btn"><i class="fas fa-search"></i></button>
        </form>

        <div class="barra-lote" id="barraLote">
            <b><span id="qtdSel">0</span> selecionado(s)</b>
            <select id="loteCategoria">
                <?php foreach (['entrada' => 'Entradas', 'saida' => 'Saídas'] as $t => $rot): ?>
                    <optgroup label="<?= $rot ?>"><?php foreach ($catPorTipo[$t] as $c): if (!$c['ativa']) continue; ?><option value="<?= $c['id'] ?>"><?= h($c['nome']) ?></option><?php endforeach; ?></optgroup>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-sm" onclick="recategorizar()">Aplicar categoria</button>
        </div>

        <div class="tabela-wrap">
        <table>
            <thead><tr>
                <th style="width:30px"><input type="checkbox" onclick="document.querySelectorAll('.sel').forEach(c => c.checked = this.checked); atualizarLote()"></th>
                <th>Data</th><th>Descrição</th><th>Categoria</th><th>Forma</th><th class="num">Valor</th><th></th>
            </tr></thead>
            <tbody>
            <?php if (!$lista): ?>
                <tr><td colspan="7" class="muted" style="text-align:center; padding:24px">Nenhum lançamento neste mês. Importe o extrato ou lance manualmente.</td></tr>
            <?php endif; ?>
            <?php foreach ($lista as $l):
                $classificar = str_contains((string) $l['categoria_nome'], 'a classificar');
                // Pix alto de pessoa física merece conferência: pode ser aporte/transferência e não venda
                $conferir = $l['tipo'] === 'entrada' && $l['forma'] === 'pix' && (float) $l['valor'] >= 200 && !$l['manual'];
                ?>
                <tr>
                    <td><input type="checkbox" class="sel" value="<?= $l['id'] ?>" onchange="atualizarLote()"></td>
                    <td style="white-space:nowrap"><?= dataHoraBr($l['data']) ?><span class="sub"><?= h(substr((string) $l['hora'], 0, 5)) ?></span></td>
                    <td><?= h($l['contraparte'] ?: $l['descricao']) ?>
                        <span class="sub"><?= h($l['contraparte'] ? $l['descricao'] : '') ?><?= $l['com_nf'] ? ' · com NF' : '' ?><?= $l['observacao'] ? ' · ' . h($l['observacao']) : '' ?></span></td>
                    <td><span class="tag <?= $classificar ? 'tag-classificar' : ($l['conta_receita'] ? 'tag-receita' : 'tag-nao') ?>"><?= h($l['categoria_nome'] ?? 'Sem categoria') ?></span>
                        <?php if ($conferir): ?><span class="tag tag-conferir" title="Pix alto: confirme se é venda ou transferência/aporte">conferir</span><?php endif; ?></td>
                    <td><?= h(LancamentosMei::FORMAS[$l['forma']] ?? $l['forma']) ?></td>
                    <td class="num <?= $l['tipo'] ?>"><?= $l['tipo'] === 'saida' ? '−' : '+' ?> <?= moeda($l['valor']) ?>
                        <?php if ($l['valor_bruto'] !== null && (float) $l['valor_bruto'] != (float) $l['valor']): ?><span class="sub">bruto <?= moeda($l['valor_bruto']) ?></span><?php endif; ?></td>
                    <td class="acoes-linha">
                        <button class="btn btn-claro btn-sm" title="Editar" onclick="abrirLancamento(<?= $l['id'] ?>)"><i class="fas fa-pen"></i></button>
                        <button class="btn btn-claro btn-sm" title="Excluir" onclick="excluirLancamento(<?= $l['id'] ?>)"><i class="fas fa-trash"></i></button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <?php if ($lista): ?>
            <tfoot><tr><td colspan="5" class="num"><b><?= count($lista) ?> lançamento(s)</b></td>
                <td class="num"><span class="entrada">+ <?= moeda($totalLista['entrada']) ?></span><br><span class="saida">− <?= moeda($totalLista['saida']) ?></span></td><td></td></tr></tfoot>
            <?php endif; ?>
        </table>
        </div>
    </div>

    <!-- ===================== FECHAMENTO DE CAIXA ===================== -->
    <div class="aba" id="aba-caixa">
        <div class="dica"><b>Boa prática:</b> no fim de cada dia, conte o dinheiro da gaveta, desconte o troco inicial e lance aqui o total das <b>vendas em dinheiro</b>. Pix e cartão não entram aqui: eles vêm do extrato da InfinitePay.</div>
        <div class="grade" style="max-width:640px">
            <div><label>Dia</label><input type="date" id="cxData" value="<?= date('Y-m-d') ?>" onchange="carregarCaixa()"></div>
            <div><label>Vendas em dinheiro (R$)</label><input id="cxValor" inputmode="decimal" placeholder="0,00"></div>
        </div>
        <div style="max-width:640px; margin-top:10px"><label>Observação</label><input id="cxObs" placeholder="Ex.: troco inicial R$ 50 já descontado"></div>
        <div id="cxPdv" class="muted" style="max-width:640px"></div>
        <div class="linha-acoes"><button class="btn btn-verde" onclick="salvarCaixa(this)"><i class="fas fa-save"></i> Salvar fechamento</button><span id="cxMsg"></span></div>
    </div>

    <!-- ===================== IMPORTAR ===================== -->
    <div class="aba" id="aba-importar">
        <div class="dica">
            No app da InfinitePay, exporte o <b>extrato em CSV</b> (colunas Data, Hora, Tipo de transação, Nome, Detalhe, Valor).
            Pode importar o mesmo período mais de uma vez: <b>linhas já importadas são ignoradas</b>.
            Cada linha recebe uma categoria pelas <a href="#" onclick="mostrarAba('categorias');return false">regras</a>.
        </div>
        <form id="formImportar" class="grade" style="max-width:640px" onsubmit="importar(event)">
            <div style="grid-column:1/-1"><label>Arquivo CSV</label><input type="file" name="arquivo" accept=".csv,text/csv" required></div>
            <div><label>Taxa média do cartão (%)</label><input name="taxa_cartao" inputmode="decimal" value="<?= $taxaCartao > 0 ? h(number_format($taxaCartao, 2, ',', '')) : '' ?>" placeholder="ex.: 1,99">
                <span class="muted">Usada para calcular o valor bruto dos "Depósitos de vendas". Deixe vazio para usar o líquido.</span></div>
            <div style="align-self:end"><button class="btn btn-verde" id="btnImportar"><i class="fas fa-file-import"></i> Importar</button></div>
        </form>
        <div id="resImportar"></div>
    </div>

    <!-- ===================== CATEGORIAS E REGRAS ===================== -->
    <div class="aba" id="aba-categorias">
        <h2>Categorias</h2>
        <p class="muted">"Conta como receita" define o que entra no faturamento do MEI. Transferências entre contas suas, aportes e empréstimos <b>não</b> são receita.</p>
        <div class="tabela-wrap"><table>
            <thead><tr><th>Nome</th><th>Tipo</th><th>Receita?</th><th>Atividade</th><th>Ativa</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($categorias as $c): ?>
                <tr><td><?= h($c['nome']) ?><span class="sub"><?= h($c['descricao']) ?></span></td>
                    <td><span class="<?= $c['tipo'] ?>"><?= $c['tipo'] === 'entrada' ? 'Entrada' : 'Saída' ?></span></td>
                    <td><?= $c['conta_receita'] ? '<span class="tag tag-receita">Sim</span>' : '<span class="tag tag-nao">Não</span>' ?></td>
                    <td><?= $c['tipo'] === 'entrada' ? h(LancamentosMei::ATIVIDADES[$c['atividade']] ?? '') : '—' ?></td>
                    <td><?= $c['ativa'] ? 'Sim' : 'Não' ?></td>
                    <td><button class="btn btn-claro btn-sm" onclick='abrirCategoria(<?= h(json_encode($c, JSON_UNESCAPED_UNICODE)) ?>)'><i class="fas fa-pen"></i></button></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <div class="linha-acoes"><button class="btn" onclick="abrirCategoria()"><i class="fas fa-plus"></i> Nova categoria</button></div>

        <h2 style="margin-top:28px">Regras de classificação automática</h2>
        <p class="muted">Se o texto da regra aparecer no nome/descrição do lançamento importado, ele recebe a categoria. Vale a regra de <b>menor prioridade</b> primeiro. Lançamentos que você editou à mão não são alterados.</p>
        <div class="tabela-wrap"><table>
            <thead><tr><th>Prioridade</th><th>Se contiver</th><th>Categoria</th><th>Ativa</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($regras as $r): ?>
                <tr><td><?= (int) $r['prioridade'] ?></td><td><code><?= h($r['texto']) ?></code></td>
                    <td><span class="<?= $r['categoria_tipo'] ?>"><?= $r['categoria_tipo'] === 'entrada' ? '↓' : '↑' ?></span> <?= h($r['categoria_nome']) ?></td>
                    <td><?= $r['ativa'] ? 'Sim' : 'Não' ?></td>
                    <td class="acoes-linha"><button class="btn btn-claro btn-sm" onclick='abrirRegra(<?= h(json_encode($r, JSON_UNESCAPED_UNICODE)) ?>)'><i class="fas fa-pen"></i></button>
                        <button class="btn btn-claro btn-sm" onclick="excluirRegra(<?= $r['id'] ?>)"><i class="fas fa-trash"></i></button></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <div class="linha-acoes">
            <button class="btn" onclick="abrirRegra()"><i class="fas fa-plus"></i> Nova regra</button>
            <button class="btn btn-cinza" onclick="reaplicarRegras(this)"><i class="fas fa-rotate"></i> Reaplicar regras nos importados</button>
            <span id="msgRegras" class="muted"></span>
        </div>
    </div>

    <!-- ===================== FORMAS DE PAGAMENTO ===================== -->
    <div class="aba" id="aba-formas">
        <p class="muted">Formas de cobrança usadas no PDV (tela Vendas). A taxa e o prazo servem de referência para conferir os repasses da maquininha.</p>
        <div class="tabela-wrap"><table>
            <thead><tr><th>Nome</th><th>Tipo</th><th class="num">Taxa</th><th class="num">Prazo de repasse</th><th>Ativa</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($formasPg as $f): ?>
                <tr><td><?= h($f['nome']) ?></td><td><?= h(LancamentosMei::TIPOS_FORMA_PAGAMENTO[$f['tipo']] ?? $f['tipo']) ?></td>
                    <td class="num"><?= number_format((float) $f['taxa_percentual'], 2, ',', '.') ?>%</td>
                    <td class="num"><?= (int) $f['prazo_dias'] ?> dia(s)</td><td><?= $f['ativa'] ? 'Sim' : 'Não' ?></td>
                    <td><button class="btn btn-claro btn-sm" onclick='abrirForma(<?= h(json_encode($f, JSON_UNESCAPED_UNICODE)) ?>)'><i class="fas fa-pen"></i></button></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <div class="linha-acoes"><button class="btn" onclick="abrirForma()"><i class="fas fa-plus"></i> Nova forma de pagamento</button></div>
    </div>
</div>

<!-- ===================== MODAIS ===================== -->
<div class="modal" id="mLanc"><div class="card">
    <h2 id="mLancTitulo">Novo lançamento</h2>
    <form id="fLanc" onsubmit="salvarForm(event, 'salvar_lancamento', 'mLanc')">
        <input type="hidden" name="id">
        <div class="grade">
            <div><label>Tipo</label><select name="tipo" onchange="filtrarCategorias(this.form)"><option value="entrada">Entrada</option><option value="saida">Saída</option></select></div>
            <div><label>Data</label><input type="date" name="data" required></div>
            <div><label>Hora</label><input type="time" name="hora"></div>
        </div>
        <div class="grade" style="margin-top:10px">
            <div style="grid-column:span 2"><label>Categoria</label><select name="categoria_id" required></select></div>
            <div><label>Forma</label><select name="forma"><?php foreach (LancamentosMei::FORMAS as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></div>
        </div>
        <div class="grade" style="margin-top:10px">
            <div><label>Valor (que entrou/saiu)</label><input name="valor" inputmode="decimal" required></div>
            <div><label>Valor bruto (opcional)</label><input name="valor_bruto" inputmode="decimal" placeholder="antes da taxa"></div>
            <div><label>Taxa (opcional)</label><input name="taxa" inputmode="decimal"></div>
        </div>
        <div class="grade" style="margin-top:10px">
            <div><label>Cliente / fornecedor</label><input name="contraparte"></div>
            <div><label>Descrição</label><input name="descricao"></div>
        </div>
        <div style="margin-top:10px"><label>Observação</label><input name="observacao"></div>
        <label style="margin-top:10px; display:flex; gap:8px; align-items:center; font-weight:normal"><input type="checkbox" name="com_nf" value="1" style="width:auto"> Venda com nota fiscal emitida</label>
        <div class="linha-acoes"><button class="btn btn-verde"><i class="fas fa-save"></i> Salvar</button><button type="button" class="btn btn-cinza" onclick="fechar('mLanc')">Cancelar</button></div>
    </form>
</div></div>

<div class="modal" id="mCat"><div class="card">
    <h2>Categoria</h2>
    <form onsubmit="salvarForm(event, 'salvar_categoria', 'mCat')">
        <input type="hidden" name="id">
        <div class="grade">
            <div style="grid-column:span 2"><label>Nome</label><input name="nome" required></div>
            <div><label>Tipo</label><select name="tipo"><option value="entrada">Entrada</option><option value="saida">Saída</option></select></div>
        </div>
        <div class="grade" style="margin-top:10px">
            <div><label>Atividade (relatório)</label><select name="atividade"><?php foreach (LancamentosMei::ATIVIDADES as $k => $v): ?><option value="<?= $k ?>"><?= h($v) ?></option><?php endforeach; ?></select></div>
            <div><label>Ordem</label><input name="ordem" type="number" value="100"></div>
        </div>
        <div style="margin-top:10px"><label>Descrição</label><input name="descricao"></div>
        <label style="margin-top:10px; display:flex; gap:8px; font-weight:normal"><input type="checkbox" name="conta_receita" value="1" style="width:auto"> Conta como receita do MEI (só entradas)</label>
        <label style="display:flex; gap:8px; font-weight:normal"><input type="checkbox" name="ativa" value="1" style="width:auto" checked> Ativa</label>
        <div class="linha-acoes"><button class="btn btn-verde"><i class="fas fa-save"></i> Salvar</button><button type="button" class="btn btn-cinza" onclick="fechar('mCat')">Cancelar</button></div>
    </form>
</div></div>

<div class="modal" id="mRegra"><div class="card">
    <h2>Regra de classificação</h2>
    <form onsubmit="salvarForm(event, 'salvar_regra', 'mRegra')">
        <input type="hidden" name="id">
        <div class="grade">
            <div style="grid-column:span 2"><label>Se o lançamento contiver</label><input name="texto" required placeholder="Ex.: COMPAR, Receita Federal, nome do cliente"></div>
            <div><label>Prioridade</label><input name="prioridade" type="number" value="100"></div>
        </div>
        <div style="margin-top:10px"><label>Categoria</label><select name="categoria_id" required>
            <?php foreach (['entrada' => 'Entradas', 'saida' => 'Saídas'] as $t => $rot): ?>
                <optgroup label="<?= $rot ?>"><?php foreach ($catPorTipo[$t] as $c): ?><option value="<?= $c['id'] ?>"><?= h($c['nome']) ?></option><?php endforeach; ?></optgroup>
            <?php endforeach; ?>
        </select></div>
        <label style="margin-top:10px; display:flex; gap:8px; font-weight:normal"><input type="checkbox" name="ativa" value="1" style="width:auto" checked> Ativa</label>
        <div class="linha-acoes"><button class="btn btn-verde"><i class="fas fa-save"></i> Salvar</button><button type="button" class="btn btn-cinza" onclick="fechar('mRegra')">Cancelar</button></div>
    </form>
</div></div>

<div class="modal" id="mForma"><div class="card">
    <h2>Forma de pagamento</h2>
    <form onsubmit="salvarForm(event, 'salvar_forma', 'mForma')">
        <input type="hidden" name="id">
        <div class="grade">
            <div style="grid-column:span 2"><label>Nome</label><input name="nome" required placeholder="Ex.: Crédito parcelado 3x"></div>
            <div><label>Tipo</label><select name="tipo"><?php foreach (LancamentosMei::TIPOS_FORMA_PAGAMENTO as $k => $v): ?><option value="<?= $k ?>"><?= h($v) ?></option><?php endforeach; ?></select></div>
        </div>
        <div class="grade" style="margin-top:10px">
            <div><label>Taxa (%)</label><input name="taxa_percentual" inputmode="decimal" value="0"></div>
            <div><label>Prazo de repasse (dias)</label><input name="prazo_dias" type="number" value="0"></div>
            <div><label>Ordem</label><input name="ordem" type="number" value="100"></div>
        </div>
        <label style="margin-top:10px; display:flex; gap:8px; font-weight:normal"><input type="checkbox" name="ativa" value="1" style="width:auto" checked> Ativa (aparece no PDV)</label>
        <div class="linha-acoes"><button class="btn btn-verde"><i class="fas fa-save"></i> Salvar</button><button type="button" class="btn btn-cinza" onclick="fechar('mForma')">Cancelar</button></div>
    </form>
</div></div>

<script>
const CATEGORIAS = <?= json_encode($categorias, JSON_UNESCAPED_UNICODE) ?>;
const API = 'lancamentos_mei_api.php';
const brl = v => Number(v || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const numBr = v => (v === null || v === undefined || v === '') ? '' : Number(v).toFixed(2).replace('.', ',');

function mostrarAba(nome) {
    document.querySelectorAll('.aba').forEach(a => a.classList.toggle('ativa', a.id === 'aba-' + nome));
    document.querySelectorAll('.abas button').forEach(b => b.classList.toggle('ativa', b.dataset.aba === nome));
    const u = new URL(location); u.searchParams.set('aba', nome); history.replaceState(null, '', u);
    if (nome === 'caixa') carregarCaixa();
}
mostrarAba(<?= json_encode($aba) ?>);

async function post(dados) {
    const f = dados instanceof FormData ? dados : Object.entries(dados).reduce((fd, [k, v]) => (fd.append(k, v), fd), new FormData());
    const r = await fetch(API, { method: 'POST', body: f });
    return r.json();
}
function abrir(id) { document.getElementById(id).classList.add('aberto'); }
function fechar(id) { document.getElementById(id).classList.remove('aberto'); }
document.querySelectorAll('.modal').forEach(m => m.addEventListener('click', e => { if (e.target === m) fechar(m.id); }));

function preencher(form, dados) {
    form.reset();
    for (const [k, v] of Object.entries(dados || {})) {
        const el = form.elements[k];
        if (!el) continue;
        if (el.type === 'checkbox') el.checked = !!Number(v);
        else el.value = v ?? '';
    }
}

async function salvarForm(ev, acao, modal) {
    ev.preventDefault();
    const f = new FormData(ev.target); f.append('acao', acao);
    ev.target.querySelectorAll('input[type=checkbox]').forEach(c => { if (!c.checked) f.append(c.name, '0'); });
    const r = await post(f);
    if (!r.ok) return alert(r.erro);
    fechar(modal); location.reload();
}

// ---- Lançamentos
function filtrarCategorias(form, selecionada) {
    const sel = form.elements.categoria_id, tipo = form.elements.tipo.value;
    sel.innerHTML = CATEGORIAS.filter(c => c.tipo === tipo && (Number(c.ativa) || c.id == selecionada))
        .map(c => `<option value="${c.id}">${esc(c.nome)}${Number(c.conta_receita) ? ' (receita)' : ''}</option>`).join('');
    if (selecionada) sel.value = selecionada;
}
async function abrirLancamento(id) {
    const form = document.getElementById('fLanc');
    let dados = { tipo: 'entrada', data: new Date().toLocaleDateString('sv-SE'), forma: 'pix' };
    if (id) {
        const r = await (await fetch(API + '?acao=lancamento&id=' + id)).json();
        if (!r.ok) return alert(r.erro);
        dados = r.lancamento;
        dados.valor = numBr(dados.valor); dados.valor_bruto = numBr(dados.valor_bruto); dados.taxa = Number(dados.taxa) ? numBr(dados.taxa) : '';
    }
    preencher(form, dados);
    filtrarCategorias(form, dados.categoria_id);
    document.getElementById('mLancTitulo').textContent = id ? 'Editar lançamento' : 'Novo lançamento';
    abrir('mLanc');
}
async function excluirLancamento(id) {
    if (!confirm('Excluir este lançamento?')) return;
    const r = await post({ acao: 'excluir_lancamento', id });
    r.ok ? location.reload() : alert(r.erro);
}
function selecionados() { return [...document.querySelectorAll('.sel:checked')].map(c => c.value); }
function atualizarLote() {
    const n = selecionados().length;
    document.getElementById('qtdSel').textContent = n;
    document.getElementById('barraLote').style.display = n ? 'flex' : 'none';
}
async function recategorizar() {
    const r = await post({ acao: 'recategorizar', ids: selecionados().join(','), categoria_id: document.getElementById('loteCategoria').value });
    if (!r.ok) return alert(r.erro);
    if (r.ignorados) alert(r.alterados + ' alterado(s). ' + r.ignorados + ' ignorado(s): a categoria é de outro tipo (entrada/saída).');
    location.reload();
}

// ---- Fechamento de caixa
async function carregarCaixa() {
    const data = document.getElementById('cxData').value;
    const r = await (await fetch(API + '?acao=caixa_dia&data=' + data)).json();
    const box = document.getElementById('cxPdv');
    let html = '';
    if (r.pdv && r.pdv.length) {
        html += '<p><b>Vendas registradas no PDV neste dia</b> (para conferência):</p><ul class="lista-pdv">'
            + r.pdv.map(p => `<li><span>${esc(p.forma)}</span><b>${brl(p.total)}</b></li>`).join('') + '</ul>';
        const din = r.pdv.find(p => p.forma === 'Dinheiro');
        if (din && !r.caixa && !document.getElementById('cxValor').value) document.getElementById('cxValor').value = numBr(din.total);
    } else {
        html += '<p>Nenhuma venda registrada no PDV neste dia.</p>';
    }
    if (r.caixa) {
        html += `<div class="alerta alerta-info">Já existe fechamento neste dia: <b>${brl(r.caixa.valor)}</b>. Salvar de novo vai <b>substituir</b> esse valor.</div>`;
        document.getElementById('cxValor').value = numBr(r.caixa.valor);
        document.getElementById('cxObs').value = r.caixa.observacao || '';
    }
    box.innerHTML = html;
    box.dataset.caixaId = r.caixa ? r.caixa.id : '';
}
async function salvarCaixa(btn) {
    const catDinheiro = CATEGORIAS.find(c => c.nome === 'Venda – Dinheiro') || CATEGORIAS.find(c => c.tipo === 'entrada' && Number(c.conta_receita));
    btn.disabled = true;
    const r = await post({
        acao: 'salvar_lancamento', id: document.getElementById('cxPdv').dataset.caixaId || '', origem: 'caixa',
        tipo: 'entrada', forma: 'dinheiro', categoria_id: catDinheiro.id, data: document.getElementById('cxData').value,
        valor: document.getElementById('cxValor').value, descricao: 'Fechamento de caixa (dinheiro)', observacao: document.getElementById('cxObs').value,
    });
    btn.disabled = false;
    document.getElementById('cxMsg').innerHTML = r.ok ? '<span class="entrada"><i class="fas fa-check"></i> Fechamento salvo.</span>' : `<span class="saida">${esc(r.erro)}</span>`;
    if (r.ok) carregarCaixa();
}

// ---- Importação
async function importar(ev) {
    ev.preventDefault();
    const btn = document.getElementById('btnImportar'); btn.disabled = true;
    const f = new FormData(ev.target); f.append('acao', 'importar_csv');
    const r = await post(f);
    btn.disabled = false;
    const box = document.getElementById('resImportar');
    if (!r.ok) { box.innerHTML = `<div class="alerta alerta-erro">${esc(r.erro)}</div>`; return; }
    const per = r.periodo[0] ? ` de ${r.periodo[0].split('-').reverse().join('/')} a ${r.periodo[1].split('-').reverse().join('/')}` : '';
    box.innerHTML = `<div class="alerta alerta-ok"><b>${r.importadas}</b> lançamento(s) importado(s)${per}.
        ${r.duplicadas ? `<br>${r.duplicadas} já existiam e foram ignorados.` : ''}
        ${r.ignoradas ? `<br>${r.ignoradas} linha(s) sem data/valor ignoradas.` : ''}
        ${r.a_classificar ? `<br><b>${r.a_classificar}</b> ficaram "a classificar": confira na aba Lançamentos.` : ''}
        <br><a href="?mes=${(r.periodo[1] || '').slice(0, 7)}&aba=lancamentos">Ver lançamentos</a></div>`;
}

// ---- Categorias, regras e formas
function abrirCategoria(c) { preencher(document.querySelector('#mCat form'), c || { ativa: 1, ordem: 100 }); abrir('mCat'); }
function abrirRegra(r) { preencher(document.querySelector('#mRegra form'), r || { ativa: 1, prioridade: 100 }); abrir('mRegra'); }
function abrirForma(f) {
    const d = f ? { ...f, taxa_percentual: numBr(f.taxa_percentual) } : { ativa: 1, ordem: 100, taxa_percentual: '0', prazo_dias: 0 };
    preencher(document.querySelector('#mForma form'), d); abrir('mForma');
}
async function excluirRegra(id) {
    if (!confirm('Excluir esta regra?')) return;
    const r = await post({ acao: 'excluir_regra', id });
    r.ok ? location.reload() : alert(r.erro);
}
async function reaplicarRegras(btn) {
    btn.disabled = true;
    const r = await post({ acao: 'reaplicar_regras' });
    btn.disabled = false;
    document.getElementById('msgRegras').textContent = r.ok ? r.alterados + ' lançamento(s) reclassificado(s).' : r.erro;
    if (r.ok && r.alterados) setTimeout(() => location.reload(), 900);
}
</script>
<?php rodapePagina(); ?>
