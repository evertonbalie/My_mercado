<?php
require_once __DIR__ . '/nfe/NotasRepositorio.php';
require_once __DIR__ . '/nfe/SefazDistribuicao.php';
require_once __DIR__ . '/nfe/MeuDanfe.php';
require_once __DIR__ . '/nfe/layout.php';

date_default_timezone_set('America/Sao_Paulo');
$repo = new NotasRepositorio();
$cfg = $repo->configMei();
$certificadoOk = SefazDistribuicao::configurado();
$meuDanfeApiOk = MeuDanfe::apiKeyConfigurada() !== '';

$filtros = [
    'ano' => $_GET['ano'] ?? date('Y'),
    'mes' => $_GET['mes'] ?? '',
    'comprador' => $_GET['comprador'] ?? '',
    'categoria' => $_GET['categoria'] ?? '',
    'busca' => trim((string) ($_GET['busca'] ?? '')),
];
$notas = $repo->listar($filtros, 500);
$totalFiltro = array_sum(array_column($notas, 'valor_total'));
$anos = $repo->anosDisponiveis();
$meses = [1 => 'Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];

$rotuloCnpj = 'CNPJ do MEI' . ($cfg['cnpj'] ? ' · ' . Documento::formatar($cfg['cnpj']) : ' — configure nas Despesas');
$rotuloCpf = 'Meu CPF' . ($cfg['cpf'] ? ' · ' . Documento::formatar($cfg['cpf']) : '');
$rotuloOutro = 'Outro CPF/CNPJ (só controle)';

topoPagina('Notas Fiscais', 'notas');
?>
<div class="card">
    <h1><i class="fas fa-file-import"></i> Importar nota fiscal</h1>

    <?php if (!$cfg['cnpj'] && !$cfg['cpf']): ?>
        <div class="alerta alerta-aviso"><i class="fas fa-circle-info"></i>
            Cadastre o <b>CNPJ do MEI</b> (e, se quiser, seu CPF) em <a href="despesas_mei.php#config">Despesas &amp; Limite MEI</a>:
            sem o CNPJ configurado nenhuma nota é contabilizada; todas ficam como "Outro CPF/CNPJ" até você classificar.</div>
    <?php endif; ?>

    <div class="alerta alerta-info" style="margin-bottom:14px"><i class="fas fa-filter"></i>
        <b>Regra de classificação:</b> somente nota com destinatário igual ao <b>CNPJ do MEI</b> entra nas despesas/compras e na regra dos 80%.
        Meu CPF e <b>Outro CPF/CNPJ</b> ficam separados só para controle. Veja o resultado em <a href="despesas_mei.php?ano=<?= (int)$filtros['ano'] ?>">Despesas &amp; Limite MEI</a>.</div>

    <div class="grade" style="margin-bottom:16px">
        <div>
            <label for="comprador">Comprado por</label>
            <select id="comprador">
                <option value="">Detectar pelo destinatário (padrão: fora do MEI)</option>
                <option value="CNPJ"><?= h($rotuloCnpj) ?></option>
                <option value="CPF"><?= h($rotuloCpf) ?></option>
                <option value="OUTRO"><?= h($rotuloOutro) ?></option>
            </select>
        </div>
        <div>
            <label for="categoria">Categoria da despesa</label>
            <select id="categoria">
                <option value="">Automática (CNPJ MEI = revenda, CPF = pessoal, outros = controle)</option>
                <?php foreach (NotasRepositorio::CATEGORIAS as $k => $v): ?>
                    <option value="<?= $k ?>"><?= h($v) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>

    <div class="abas">
        <button class="ativa" data-aba="aba-chave"><i class="fas fa-key"></i> Por chave (automático)</button>
        <button data-aba="aba-xml"><i class="fas fa-file-code"></i> Upload de XML</button>
        <button data-aba="aba-manual"><i class="fas fa-keyboard"></i> Lançamento manual</button>
    </div>

    <!-- ===================== POR CHAVE ===================== -->
    <section class="aba ativa" id="aba-chave">
        <label for="chave">Chave de acesso (44 dígitos) ou link do QR Code</label>
        <div style="display:flex; gap:10px">
            <input id="chave" placeholder="1526 1222 4869 6500 0179 6500 6000 8255 5590 0825 5561" autocomplete="off" style="font-family:monospace; font-size:16px">
            <button class="btn btn-verde" id="btnChave" onclick="importarPorChave()"><i class="fas fa-cloud-arrow-down"></i> Importar</button>
        </div>
        <p class="muted">
            <b>NF-e (modelo 55)</b>: <?php if ($certificadoOk): ?>baixa o XML oficial direto da SEFAZ <span class="tag tag-cnpj">certificado configurado</span>
            <?php elseif ($meuDanfeApiOk): ?>baixa o XML automaticamente pela API do Meu Danfe <span class="tag tag-cnpj">Api-Key configurada · R$ 0,03 por busca</span>
            <?php else: ?>a chave é copiada e o <b>meudanfe.com.br</b> abre numa nova aba; cole (Ctrl+V), clique em BUSCAR e em <i>Baixar XML</i>,
                e esta tela importa o arquivo da pasta Downloads sozinha <span class="tag tag-cinza">grátis</span><?php endif; ?>.
            <b>NFC-e (modelo 65, cupom do Pará)</b>: abre a consulta da SEFA com a chave já copiada; você resolve o captcha e o resto é automático.
            Em todos os casos a nota é salva e o XML fica disponível no leiaute NF-e 4.00.
        </p>
        <div id="resultadoChave"></div>
    </section>

    <!-- ===================== UPLOAD XML ===================== -->
    <section class="aba" id="aba-xml">
        <label for="arquivos">Arquivos XML de NF-e / NFC-e (pode selecionar vários)</label>
        <div id="zonaXml" style="border:2px dashed #b6d4fe; border-radius:10px; padding:28px; text-align:center; background:#f8fbff; cursor:pointer"
             onclick="document.getElementById('arquivos').click()">
            <i class="fas fa-file-arrow-up" style="font-size:2em; color:#007bff"></i>
            <p style="margin:8px 0 0">Arraste os XMLs aqui ou clique para escolher</p>
            <p class="muted" id="nomesArquivos" style="margin:4px 0 0"></p>
        </div>
        <input type="file" id="arquivos" accept=".xml,text/xml,application/xml" multiple style="display:none">
        <div class="linha-acoes">
            <button class="btn btn-verde" id="btnXml" onclick="enviarXml()"><i class="fas fa-upload"></i> Importar XML</button>
            <span class="muted">O fornecedor é obrigado a enviar o XML da NF-e ao destinatário: peça por e-mail.</span>
        </div>
        <div id="resultadoXml"></div>
    </section>

    <!-- ===================== MANUAL ===================== -->
    <section class="aba" id="aba-manual">
        <form id="formManual" onsubmit="return enviarManual(event)">
            <div class="grade">
                <div style="grid-column: span 2"><label>Chave de acesso (opcional)</label><input name="chave" placeholder="se a nota tiver" style="font-family:monospace"></div>
                <div><label>Modelo</label>
                    <select name="modelo"><option value="65">NFC-e (cupom)</option><option value="55">NF-e</option></select></div>
                <div><label>Número</label><input name="numero" inputmode="numeric"></div>
                <div><label>Série</label><input name="serie" value="1" inputmode="numeric"></div>
                <div><label>Data / hora de emissão *</label><input type="datetime-local" name="data_emissao" required></div>
            </div>
            <div class="grade" style="margin-top:12px">
                <div style="grid-column: span 2"><label>Estabelecimento (emitente) *</label><input name="emitente_nome" required></div>
                <div><label>CNPJ do emitente</label><input name="emitente_cnpj" placeholder="00.000.000/0000-00"></div>
                <div><label>UF</label><input name="emitente_uf" value="PA" maxlength="2"></div>
                <div><label>CPF/CNPJ na nota (destinatário)</label><input name="destinatario_doc"></div>
                <div><label>Forma de pagamento</label>
                    <select name="forma_pagamento">
                        <?php foreach (NfeXml::FORMAS_PAGAMENTO as $k => $v): ?>
                            <option value="<?= $k ?>" <?= $k === '17' ? 'selected' : '' ?>><?= h($v) ?></option>
                        <?php endforeach; ?>
                    </select></div>
            </div>

            <h2 style="margin-top:20px">Itens</h2>
            <div style="overflow-x:auto">
                <table id="tabItens">
                    <thead><tr><th style="width:34%">Descrição *</th><th>EAN</th><th style="width:70px">Un.</th><th style="width:100px">Qtd. *</th>
                        <th style="width:120px">Vl. unit. *</th><th class="num" style="width:110px">Total</th><th style="width:40px"></th></tr></thead>
                    <tbody></tbody>
                </table>
            </div>
            <div class="linha-acoes">
                <button type="button" class="btn btn-claro btn-sm" onclick="novaLinha()"><i class="fas fa-plus"></i> Adicionar item</button>
                <span class="muted">Sem itens? Deixe em branco e informe só o valor total abaixo.</span>
            </div>
            <div class="grade" style="margin-top:14px">
                <div><label>Desconto (R$)</label><input name="valor_desconto" inputmode="decimal" oninput="recalcular()"></div>
                <div><label>Frete (R$)</label><input name="valor_frete" inputmode="decimal" oninput="recalcular()"></div>
                <div><label>Outras despesas (R$)</label><input name="valor_outros" inputmode="decimal" oninput="recalcular()"></div>
                <div><label>Valor total (sem itens)</label><input name="valor_total" inputmode="decimal" oninput="recalcular()"></div>
                <div><label>Total da nota</label><input id="totalManual" readonly style="font-weight:700; background:#f1f3f5"></div>
            </div>
            <div style="margin-top:12px"><label>Observação</label><input name="observacao" maxlength="500"></div>
            <div class="linha-acoes">
                <button class="btn btn-verde" id="btnManual"><i class="fas fa-floppy-disk"></i> Salvar nota</button>
            </div>
            <div id="resultadoManual"></div>
        </form>
    </section>
</div>

<!-- ===================== LISTA ===================== -->
<div class="card">
    <h1><i class="fas fa-folder-open"></i> Notas importadas</h1>
    <form class="grade" style="align-items:end; margin-bottom:14px">
        <div><label>Ano</label><select name="ano">
            <option value="">Todos</option>
            <?php foreach ($anos as $a): ?><option <?= (string) $a === (string) $filtros['ano'] ? 'selected' : '' ?>><?= $a ?></option><?php endforeach; ?>
        </select></div>
        <div><label>Mês</label><select name="mes"><option value="">Todos</option>
            <?php foreach ($meses as $n => $m): ?><option value="<?= $n ?>" <?= (string) $n === (string) $filtros['mes'] ? 'selected' : '' ?>><?= $m ?></option><?php endforeach; ?>
        </select></div>
        <div><label>Comprador</label><select name="comprador"><option value="">Todos</option>
            <?php foreach (NotasRepositorio::TIPOS_COMPRADOR as $k => $v): ?>
                <option value="<?= $k ?>" <?= $filtros['comprador'] === $k ? 'selected' : '' ?>><?= h($v) ?></option>
            <?php endforeach; ?></select></div>
        <div><label>Categoria</label><select name="categoria"><option value="">Todas</option>
            <?php foreach (NotasRepositorio::CATEGORIAS as $k => $v): ?><option value="<?= $k ?>" <?= $filtros['categoria'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?>
        </select></div>
        <div><label>Buscar</label><input name="busca" value="<?= h($filtros['busca']) ?>" placeholder="emitente, número, chave"></div>
        <div><button class="btn"><i class="fas fa-filter"></i> Filtrar</button></div>
    </form>

    <div style="overflow-x:auto">
    <table>
        <thead><tr>
            <th>Emissão</th><th>Emitente</th><th>Nota</th><th>Comprador</th><th>Categoria</th><th class="num">Valor</th><th>Origem</th><th style="width:130px">Ações</th>
        </tr></thead>
        <tbody>
        <?php if (!$notas): ?>
            <tr><td colspan="8" style="text-align:center; padding:30px" class="muted">Nenhuma nota neste filtro.</td></tr>
        <?php endif; ?>
        <?php foreach ($notas as $n): ?>
            <tr data-id="<?= (int) $n['id'] ?>">
                <td><?= dataHoraBr($n['data_emissao']) ?></td>
                <td><b><?= h($n['emitente_nome'] ?: '—') ?></b><br><span class="muted"><?= h(Documento::formatar($n['emitente_cnpj'])) ?></span></td>
                <td><?= $n['modelo'] === '55' ? 'NF-e' : 'NFC-e' ?> <?= h($n['numero']) ?>
                    <br><span class="muted"><?= (int) $n['qtd_itens'] ?> itens</span>
                    <?php if ($n['situacao'] === 'resumo'): ?><br><span class="tag tag-resumo">só resumo</span><?php endif; ?></td>
                <td><select class="sel-comprador btn-sm" style="width:auto">
                        <?php foreach (NotasRepositorio::TIPOS_COMPRADOR as $k => $v): ?>
                            <option value="<?= $k ?>" <?= $n['comprador_tipo'] === $k ? 'selected' : '' ?>><?= h($v) ?></option>
                        <?php endforeach; ?></select>
                    <br><span class="muted"><?= h(Documento::formatar($n['destinatario_doc']) ?: 'sem destinatário') ?></span></td>
                <td><select class="sel-categoria" style="width:auto; font-size:13px; padding:5px">
                        <?php foreach (NotasRepositorio::CATEGORIAS as $k => $v): ?>
                            <option value="<?= $k ?>" <?= $n['categoria'] === $k ? 'selected' : '' ?>><?= h($v) ?></option>
                        <?php endforeach; ?></select></td>
                <td class="num"><b><?= moeda($n['valor_total']) ?></b></td>
                <td><span class="muted"><?= h(NotasRepositorio::ORIGENS[$n['origem']] ?? $n['origem']) ?></span></td>
                <td style="white-space:nowrap">
                    <a class="btn btn-claro btn-sm" href="nota_ver.php?id=<?= (int) $n['id'] ?>" title="Ver nota (DANFE)"><i class="fas fa-eye"></i></a>
                    <a class="btn btn-claro btn-sm" href="danfe.php?id=<?= (int) $n['id'] ?>&formato=pdf" target="_blank" title="DANFE em PDF"><i class="fas fa-file-pdf" style="color:#dc3545"></i></a>
                    <a class="btn btn-claro btn-sm" href="nfe_api.php?acao=xml&id=<?= (int) $n['id'] ?>" title="Baixar XML"><i class="fas fa-file-code"></i></a>
                    <?php if ($n['situacao'] === 'resumo' && $n['chave']): ?>
                        <button class="btn btn-roxo btn-sm" title="Manifestar ciência e baixar XML completo" onclick="manifestar('<?= h($n['chave']) ?>', this)"><i class="fas fa-handshake"></i></button>
                    <?php endif; ?>
                    <button class="btn btn-claro btn-sm" title="Excluir" onclick="excluirNota(<?= (int) $n['id'] ?>)"><i class="fas fa-trash" style="color:#dc3545"></i></button>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <?php if ($notas): ?>
        <tfoot><tr><td colspan="5" class="num"><b><?= count($notas) ?> notas no filtro</b></td><td class="num"><b><?= moeda($totalFiltro) ?></b></td><td colspan="2"></td></tr></tfoot>
        <?php endif; ?>
    </table>
    </div>
</div>

<div id="modalLog">
    <div class="log-content">
        <div style="display:flex; justify-content:space-between; border-bottom:1px solid #333; margin-bottom:10px; padding-bottom:5px">
            <span><i class="fas fa-terminal"></i> <span id="tituloLog">Importação</span></span>
            <button onclick="document.getElementById('modalLog').style.display='none'" style="background:none; color:red; border:none; cursor:pointer; font-weight:bold">X FECHAR</button>
        </div>
        <div id="consoleSaida"></div>
    </div>
</div>

<script>
const API = 'nfe_api.php';
// Caminho das NF-e 55 sem certificado/Api-Key: site do Meu Danfe no navegador normal (o captcha
// da Cloudflare recusa navegadores controlados por Selenium, então este passo é seu).
const MODO_NFE55 = <?= json_encode($certificadoOk ? 'sefaz' : ($meuDanfeApiOk ? 'meudanfe_api' : 'meudanfe_navegador')) ?>;

function chaveValida(c) {
    if (!/^\d{44}$/.test(c)) return false;
    let soma = 0, peso = 2;
    for (let i = 42; i >= 0; i--) { soma += Number(c[i]) * peso; peso = peso === 9 ? 2 : peso + 1; }
    const resto = soma % 11;
    return (resto < 2 ? 0 : 11 - resto) === Number(c[43]);
}
const fmt = v => 'R$ ' + Number(v || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const comprador = () => document.getElementById('comprador').value;
const categoria = () => document.getElementById('categoria').value;

function alerta(tipo, html) { return `<div class="alerta alerta-${tipo}">${html}</div>`; }

async function post(dados) {
    const resp = await fetch(API, { method: 'POST', body: dados });
    let json;
    try { json = await resp.json(); } catch (e) { throw new Error('Resposta inválida do servidor (HTTP ' + resp.status + ').'); }
    return json;
}
function form(obj) { const f = new FormData(); Object.entries(obj).forEach(([k, v]) => f.append(k, v ?? '')); return f; }

// ---------- abas ----------
document.querySelectorAll('.abas button').forEach(b => b.addEventListener('click', () => {
    document.querySelectorAll('.abas button').forEach(x => x.classList.toggle('ativa', x === b));
    document.querySelectorAll('.aba').forEach(a => a.classList.toggle('ativa', a.id === b.dataset.aba));
}));

// ---------- por chave ----------
document.getElementById('chave').addEventListener('keydown', e => { if (e.key === 'Enter') importarPorChave(); });

async function importarPorChave() {
    const chave = document.getElementById('chave').value;
    const out = document.getElementById('resultadoChave');
    const btn = document.getElementById('btnChave');

    // A aba do site precisa abrir AGORA, ainda dentro do clique; depois de esperar o servidor,
    // o navegador bloquearia como pop-up.
    let janela = null;
    const digitos = (chave.replace(/\s+/g, '').match(/\d{44}/) || [''])[0];
    if (MODO_NFE55 === 'meudanfe_navegador' && chaveValida(digitos) && digitos.substring(20, 22) === '55') {
        navigator.clipboard?.writeText(digitos).catch(() => {});
        janela = window.open('https://meudanfe.com.br/', '_blank');
        if (janela) janela.opener = null;
    }

    btn.disabled = true;
    out.innerHTML = alerta('info', '<i class="fas fa-spinner fa-spin"></i> Validando chave...');
    try {
        const r = await post(form({ acao: 'analisar_chave', chave }));
        if (!r.ok) { out.innerHTML = alerta('erro', esc(r.erro)); return; }
        const i = r.info;
        const resumo = `<b>${esc(i.modelo_nome)}</b> nº ${esc(i.numero)} série ${esc(i.serie)} · emitida em ${String(i.mes).padStart(2, '0')}/${i.ano} · ${esc(i.uf)} · emitente ${esc(r.emitente_formatado)}`;

        switch (r.caminho) {
            case 'ja_importada':
                if (janela) janela.close();
                out.innerHTML = alerta('aviso', `${resumo}<br>Esta nota já foi importada. <a href="nota_ver.php?id=${r.existente.id}">Ver nota</a>`);
                break;
            case 'sefaz':
                out.innerHTML = alerta('info', `${resumo}<br><i class="fas fa-spinner fa-spin"></i> Consultando a SEFAZ (Distribuição DF-e)...`);
                await baixarSefaz(i.chave, 'importar_chave', out, resumo);
                break;
            case 'sefa_navegador':
                out.innerHTML = alerta('info', `${resumo}<br>Abrindo a consulta da SEFA no Chrome. A chave foi copiada: é só colar (Ctrl+V), resolver o captcha e clicar em Consultar.`);
                rodarRobo('executar_importacao.php', i.chave, 'Importação NFC-e (SEFA)');
                break;
            case 'meudanfe_api':
                out.innerHTML = alerta('info', `${resumo}<br><i class="fas fa-spinner fa-spin"></i> Buscando o XML no Meu Danfe (pode levar até 40 segundos)...`);
                await baixarMeuDanfeApi(i.chave, out, resumo);
                break;
            case 'meudanfe_navegador':
                out.innerHTML = alerta('info', `${resumo}
                    <ol style="margin:10px 0 6px 18px; padding:0">
                        <li>${janela ? 'O <b>meudanfe.com.br</b> abriu em outra aba e a chave já está copiada.' : 'Clique em <b>Abrir meudanfe.com.br</b> abaixo (a chave será copiada).'}</li>
                        <li>Cole a chave (Ctrl+V) e clique em <b>BUSCAR</b>. Se pedir "Confirme que é humano", clique.</li>
                        <li>Clique em <b>Baixar XML</b>. Esta tela encontra o arquivo em Downloads e importa sozinha.</li>
                    </ol>
                    <div class="linha-acoes"><button class="btn ${janela ? 'btn-claro btn-sm' : 'btn-verde'}" onclick="abrirMeuDanfe('${i.chave}', ${r.agora}, true)">
                        <i class="fas fa-up-right-from-square"></i> ${janela ? 'Abrir de novo' : 'Abrir meudanfe.com.br'}</button></div>
                    <div id="statusDownload" class="muted" style="margin-top:8px"></div>`);
                abrirMeuDanfe(i.chave, r.agora, false);
                break;
            case 'nfce_outra_uf':
                out.innerHTML = alerta('aviso', `${resumo}<br>A leitura automática de NFC-e está pronta só para o Pará. Use a aba <b>Upload de XML</b> ou <b>Lançamento manual</b>.`);
                break;
            default:
                out.innerHTML = alerta('erro', `${resumo}<br>Modelo de documento não suportado.`);
        }
    } catch (e) {
        out.innerHTML = alerta('erro', esc(e.message));
    } finally {
        btn.disabled = false;
    }
}

async function baixarSefaz(chave, acao, out, resumo) {
    const r = await post(form({ acao, chave, comprador: comprador(), categoria: categoria() }));
    if (!r.ok) { out.innerHTML = alerta('erro', (resumo ? resumo + '<br>' : '') + esc(r.erro)); return; }
    const link = `<a href="nota_ver.php?id=${r.resultado.id}">Ver nota</a> · <a href="${API}?acao=xml&id=${r.resultado.id}">Baixar XML</a>`;
    if (r.resumo) {
        out.innerHTML = alerta('aviso', `${esc(r.mensagem)}<br>${link}<div class="linha-acoes">
            <button class="btn btn-roxo" onclick="manifestar('${chave}', this)"><i class="fas fa-handshake"></i> Manifestar ciência e baixar XML</button></div>`);
    } else {
        out.innerHTML = alerta('ok', `<i class="fas fa-check"></i> ${esc(r.mensagem)} ${link}`);
        setTimeout(() => location.reload(), 2500);
    }
}

async function manifestar(chave, botao) {
    if (!confirm('Registrar na SEFAZ a "Ciência da Operação" desta NF-e em nome do seu CNPJ/CPF e baixar o XML completo?')) return;
    botao.disabled = true;
    const out = document.getElementById('resultadoChave');
    document.querySelector('[data-aba="aba-chave"]').click();
    out.innerHTML = alerta('info', '<i class="fas fa-spinner fa-spin"></i> Enviando Ciência da Operação e consultando de novo...');
    try { await baixarSefaz(chave, 'manifestar', out, ''); }
    catch (e) { out.innerHTML = alerta('erro', esc(e.message)); }
    finally { botao.disabled = false; }
}

async function baixarMeuDanfeApi(chave, out, resumo) {
    const r = await post(form({ acao: 'importar_meudanfe', chave, comprador: comprador(), categoria: categoria() }));
    if (!r.ok) { out.innerHTML = alerta('erro', resumo + '<br>' + esc(r.erro)); return; }
    const id = r.resultado.id;
    out.innerHTML = alerta(r.resultado.status === 'duplicada' ? 'aviso' : 'ok',
        `<i class="fas fa-check"></i> ${esc(r.mensagem)} <a href="nota_ver.php?id=${id}">Ver nota</a> · <a href="${API}?acao=xml&id=${id}">Baixar XML</a>`);
    if (r.resultado.status !== 'duplicada') setTimeout(() => location.reload(), 2500);
}

// Modo grátis: abre o site (o captcha é resolvido por você) e vigia a pasta Downloads.
let vigiaDownload = null;
async function abrirMeuDanfe(chave, desde, abrirSite) {
    if (abrirSite) {
        window.open('https://meudanfe.com.br/', '_blank', 'noopener');
        try { await navigator.clipboard.writeText(chave); } catch (e) { /* sem permissão: a chave aparece na tela */ }
    }
    const status = document.getElementById('statusDownload');
    const fim = Date.now() + 10 * 60 * 1000;
    clearInterval(vigiaDownload);
    status.innerHTML = `<i class="fas fa-spinner fa-spin"></i> Aguardando o download do XML... (chave copiada: <code>${chave}</code>)
        <button class="btn btn-claro btn-sm" onclick="pararVigia()">Parar</button>`;
    let ocupado = false;
    vigiaDownload = setInterval(async () => {
        if (ocupado) return;
        if (Date.now() > fim) { pararVigia('Tempo esgotado (10 min). Se já baixou, use a aba Upload de XML.'); return; }
        ocupado = true;
        try {
            const r = await post(form({ acao: 'procurar_download', chave, desde, comprador: comprador(), categoria: categoria() }));
            if (!r.ok) { pararVigia(esc(r.erro)); return; }
            if (r.encontrado) {
                clearInterval(vigiaDownload);
                const id = r.resultado.id;
                document.getElementById('resultadoChave').innerHTML = alerta(r.resultado.status === 'duplicada' ? 'aviso' : 'ok',
                    `<i class="fas fa-check"></i> Arquivo <b>${esc(r.arquivo)}</b> encontrado. ${esc(r.mensagem)}
                     <a href="nota_ver.php?id=${id}">Ver nota</a> · <a href="${API}?acao=xml&id=${id}">Baixar XML</a>`);
                if (r.resultado.status !== 'duplicada') setTimeout(() => location.reload(), 3000);
            }
        } catch (e) { /* tenta de novo no próximo ciclo */ }
        finally { ocupado = false; }
    }, 3000);
}
function pararVigia(msg) {
    clearInterval(vigiaDownload);
    const status = document.getElementById('statusDownload');
    if (status) status.innerHTML = msg || 'Monitoramento parado.';
}

let importando = false;
function rodarRobo(script, chave, titulo) {
    const modal = document.getElementById('modalLog');
    const saida = document.getElementById('consoleSaida');
    document.getElementById('tituloLog').textContent = titulo;
    modal.style.display = 'block';
    if (importando) return;
    importando = true;
    saida.innerHTML = '🔵 Iniciando... aguarde o Chrome abrir.<br>';
    const url = script + '?' + new URLSearchParams({ chave, comprador: comprador(), categoria: categoria() });
    const ev = new EventSource(url);
    ev.onmessage = e => {
        if (e.data === 'END') {
            ev.close(); importando = false;
            saida.innerHTML += "<br><b style='color:white'>🎉 PROCESSO CONCLUÍDO!</b> Atualizando em 3s...";
            setTimeout(() => location.reload(), 3000);
            return;
        }
        saida.appendChild(document.createTextNode(e.data));
        saida.appendChild(document.createElement('br'));
        const log = document.querySelector('.log-content'); log.scrollTop = log.scrollHeight;
    };
    ev.onerror = () => { saida.innerHTML += "<br><span style='color:red'>🔴 Conexão com o servidor encerrada.</span>"; ev.close(); importando = false; };
}

// ---------- upload XML ----------
const inputArquivos = document.getElementById('arquivos');
const zona = document.getElementById('zonaXml');
let arquivosSelecionados = [];
function mostrarArquivos() {
    document.getElementById('nomesArquivos').textContent = arquivosSelecionados.length
        ? arquivosSelecionados.length + ' arquivo(s): ' + arquivosSelecionados.map(f => f.name).join(', ') : '';
}
inputArquivos.addEventListener('change', () => { arquivosSelecionados = [...inputArquivos.files]; mostrarArquivos(); });
['dragover', 'dragenter'].forEach(ev => zona.addEventListener(ev, e => { e.preventDefault(); zona.style.background = '#e7f1ff'; }));
['dragleave', 'drop'].forEach(ev => zona.addEventListener(ev, e => { e.preventDefault(); zona.style.background = '#f8fbff'; }));
zona.addEventListener('drop', e => { arquivosSelecionados = [...e.dataTransfer.files].filter(f => /\.xml$/i.test(f.name)); mostrarArquivos(); });

async function enviarXml() {
    const out = document.getElementById('resultadoXml');
    if (!arquivosSelecionados.length) { out.innerHTML = alerta('aviso', 'Escolha ao menos um arquivo XML.'); return; }
    const f = form({ acao: 'upload_xml', comprador: comprador(), categoria: categoria() });
    arquivosSelecionados.forEach(a => f.append('arquivos[]', a));
    const btn = document.getElementById('btnXml'); btn.disabled = true;
    out.innerHTML = alerta('info', '<i class="fas fa-spinner fa-spin"></i> Lendo arquivos...');
    try {
        const r = await post(f);
        if (!r.ok) { out.innerHTML = alerta('erro', esc(r.erro)); return; }
        out.innerHTML = r.resultados.map(x => alerta(x.ok ? 'ok' : (x.status === 'duplicada' ? 'aviso' : 'erro'),
            `<b>${esc(x.arquivo)}</b>: ${esc(x.mensagem)}` + (x.id ? ` · <a href="nota_ver.php?id=${x.id}">ver</a>` : ''))).join('');
        if (r.resultados.some(x => x.ok)) setTimeout(() => location.reload(), 3000);
    } catch (e) { out.innerHTML = alerta('erro', esc(e.message)); }
    finally { btn.disabled = false; }
}

// ---------- manual ----------
const num = v => { v = String(v || '').trim(); if (v.includes(',')) v = v.replace(/\./g, '').replace(',', '.'); return parseFloat(v) || 0; };
function novaLinha() {
    const tr = document.createElement('tr');
    tr.innerHTML = `<td><input class="it-desc"></td><td><input class="it-ean" inputmode="numeric"></td><td><input class="it-un" value="UN"></td>
        <td><input class="it-qtd" value="1" inputmode="decimal"></td><td><input class="it-vun" inputmode="decimal"></td>
        <td class="num it-total">R$ 0,00</td><td><button type="button" class="btn btn-claro btn-sm" title="Remover"><i class="fas fa-xmark"></i></button></td>`;
    tr.querySelectorAll('input').forEach(i => i.addEventListener('input', recalcular));
    tr.querySelector('button').addEventListener('click', () => { tr.remove(); recalcular(); });
    document.querySelector('#tabItens tbody').appendChild(tr);
    tr.querySelector('.it-desc').focus();
}
function recalcular() {
    const f = document.getElementById('formManual');
    let soma = 0;
    document.querySelectorAll('#tabItens tbody tr').forEach(tr => {
        const t = num(tr.querySelector('.it-qtd').value) * num(tr.querySelector('.it-vun').value);
        tr.querySelector('.it-total').textContent = fmt(t);
        if (tr.querySelector('.it-desc').value.trim()) soma += t;
    });
    if (!soma) soma = num(f.valor_total.value);
    document.getElementById('totalManual').value = fmt(soma - num(f.valor_desconto.value) + num(f.valor_frete.value) + num(f.valor_outros.value));
}
async function enviarManual(ev) {
    ev.preventDefault();
    const f = ev.target;
    const dados = Object.fromEntries(new FormData(f).entries());
    dados.acao = 'manual';
    dados.comprador = comprador();
    dados.categoria = categoria();
    dados.itens = [...document.querySelectorAll('#tabItens tbody tr')].map(tr => ({
        descricao: tr.querySelector('.it-desc').value, ean: tr.querySelector('.it-ean').value, unidade: tr.querySelector('.it-un').value,
        quantidade: tr.querySelector('.it-qtd').value, valor_unitario: tr.querySelector('.it-vun').value,
    }));
    const out = document.getElementById('resultadoManual');
    const btn = document.getElementById('btnManual'); btn.disabled = true;
    try {
        const resp = await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(dados) });
        const r = await resp.json();
        if (!r.ok) { out.innerHTML = alerta('erro', esc(r.erro)); return; }
        out.innerHTML = alerta('ok', `<i class="fas fa-check"></i> ${esc(r.mensagem)} <a href="nota_ver.php?id=${r.resultado.id}">Ver nota</a>`);
        setTimeout(() => location.reload(), 2500);
    } catch (e) { out.innerHTML = alerta('erro', esc(e.message)); }
    finally { btn.disabled = false; }
}
novaLinha();
document.querySelector('[name=data_emissao]').value = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16);

// ---------- lista ----------
document.querySelectorAll('tr[data-id]').forEach(tr => {
    const id = tr.dataset.id;
    tr.querySelector('.sel-comprador').addEventListener('change', async e => {
        const r = await post(form({ acao: 'classificar', id, comprador: e.target.value }));
        if (!r.ok) alert('Não foi possível alterar.');
    });
    tr.querySelector('.sel-categoria').addEventListener('change', async e => {
        const r = await post(form({ acao: 'classificar', id, categoria: e.target.value }));
        if (!r.ok) alert('Não foi possível alterar.');
    });
});
async function excluirNota(id) {
    if (!confirm('Excluir esta nota do controle? Os preços já lançados no comparador continuam lá.')) return;
    const r = await post(form({ acao: 'excluir', id }));
    if (r.ok) document.querySelector(`tr[data-id="${id}"]`).remove(); else alert('Não foi possível excluir.');
}
</script>
<?php rodapePagina(); ?>
