<?php
require_once __DIR__ . '/nfe/layout.php';

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$baseUrl = $scheme . '://' . $host . $basePath . '/api/v1';
$baseApi = $scheme . '://' . $host . $basePath . '/api';

topoPagina('Documentação da API', 'api');
?>
<style>
.doc-grid { display:grid; gap:16px; grid-template-columns: 260px 1fr; align-items:start; }
.doc-nav { position:sticky; top:10px; background:#f8f9fa; border:1px solid #e5e7eb; border-radius:8px; padding:12px; }
.doc-nav a { display:block; padding:6px 8px; color:#333; text-decoration:none; border-radius:4px; font-size:14px; }
.doc-nav a:hover { background:#e9f7ee; color:#1f7a3a; }
.doc-section { margin-bottom:22px; }
.doc-section h2 { border-bottom:1px solid #e5e7eb; padding-bottom:8px; margin-top:0; }
.endpoint { border:1px solid #e5e7eb; border-radius:8px; margin:10px 0; overflow:hidden; }
.endpoint-hd { padding:10px 12px; background:#fafafa; display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
.method { font-weight:800; font-size:12px; padding:4px 8px; border-radius:4px; color:#fff; min-width:58px; text-align:center; }
.m-get { background:#2d7ff9; } .m-post { background:#28a745; } .m-patch { background:#e67e22; } .m-delete { background:#dc3545; }
.path { font-family:monospace; font-size:14px; }
.endpoint-bd { padding:10px 12px; font-size:14px; color:#444; }
pre.doc-code { background:#1e1e1e; color:#dcdcdc; padding:14px; border-radius:8px; overflow:auto; font-size:13px; line-height:1.5; margin:8px 0; }
code.inline { background:#f1f3f5; padding:2px 5px; border-radius:4px; font-size:.92em; }
.kv { width:100%; border-collapse:collapse; font-size:14px; }
.kv td, .kv th { padding:8px; border-bottom:1px solid #eee; vertical-align:top; }
.kv th { background:#f6f7f8; color:#333; width:180px; }
.badge { display:inline-block; padding:2px 8px; border-radius:10px; font-size:12px; font-weight:700; background:#eee; }
.badge-pub { background:#d1e7dd; color:#0f5132; }
.badge-auth { background:#fff3cd; color:#664d03; }
@media (max-width: 900px) { .doc-grid { grid-template-columns: 1fr; } .doc-nav { position:static; } }
</style>

<div class="card">
    <h1><i class="fas fa-book"></i> Documentação da API</h1>
    <p class="muted">API REST JSON do My_mercado para produtos/estoque, compras, preços, vendas, caixa e recebimento de chaves de NF-e/NFC-e.</p>
    <div class="linha-acoes">
        <a class="btn btn-verde" href="api_chaves.php"><i class="fas fa-key"></i> Gerenciar chaves</a>
        <a class="btn btn-claro" href="api/openapi.yaml" target="_blank"><i class="fas fa-file-code"></i> openapi.yaml</a>
        <a class="btn btn-claro" href="api/README-API.md" target="_blank"><i class="fas fa-file-lines"></i> README-API.md</a>
    </div>
</div>

<div class="doc-grid">
    <nav class="doc-nav">
        <b style="display:block; padding:6px 8px;">Conteúdo</b>
        <a href="#acesso">Acesso / Autenticação</a>
        <a href="#padroes">Padrões de resposta</a>
        <a href="#sistema">Sistema</a>
        <a href="#produtos">Produtos e Estoque</a>
        <a href="#compras">Compras</a>
        <a href="#notas">Notas / Fila de chaves</a>
        <a href="#precos">Preços</a>
        <a href="#vendas">Vendas e Caixa</a>
        <a href="#relatorios">Relatórios</a>
        <a href="#erros">Erros</a>
    </nav>

    <div>
        <div class="card doc-section" id="acesso">
            <h2>Acesso / Autenticação</h2>
            <table class="kv">
                <tr><th>URL base</th><td><code class="inline" id="docBase"><?= h($baseUrl) ?></code> <button class="btn btn-claro btn-sm" type="button" onclick="copiarTexto('<?= h($baseUrl) ?>', this)">Copiar</button></td></tr>
                <tr><th>Alternativa (localhost)</th><td><code class="inline"><?= h('http://localhost' . $basePath . '/api/v1') ?></code></td></tr>
                <tr><th>Autenticação</th><td>Header <code class="inline">X-API-Key: SUA_CHAVE</code> (recomendado) ou <code class="inline">Authorization: Bearer SUA_CHAVE</code>.</td></tr>
                <tr><th>Rota pública</th><td><code class="inline">GET /v1/health</code> (não exige chave).</td></tr>
                <tr><th>Formato</th><td>JSON. Envie <code class="inline">Content-Type: application/json</code> em POST/PATCH.</td></tr>
                <tr><th>Datas</th><td>Data/hora: ISO 8601 com fuso (<code class="inline">2026-09-09T19:01:10-03:00</code>). Data: <code class="inline">AAAA-MM-DD</code>.</td></tr>
            </table>
            <pre class="doc-code"><code>curl -H "X-API-Key: SUA_CHAVE" <?= h($baseUrl) ?>/produtos?busca=arroz</code></pre>
        </div>

        <div class="card doc-section" id="padroes">
            <h2>Padrões de resposta</h2>
            <p><b>Sucesso:</b></p>
            <pre class="doc-code"><code>{ "data": { ... }, "meta": { ... } }</code></pre>
            <p><b>Lista paginada:</b> <code class="inline">?page=1&amp;per_page=50</code> (máx. 200; relatórios até 1000).</p>
            <pre class="doc-code"><code>{ "data": [ ... ], "meta": { "page": 1, "per_page": 50, "total": 815, "total_pages": 17 } }</code></pre>
            <p><b>Erro:</b></p>
            <pre class="doc-code"><code>{ "error": { "code": "validacao", "message": "Dados inválidos.", "details": { "campo": "motivo" } } }</code></pre>
        </div>

        <div class="card doc-section" id="sistema">
            <h2>Sistema</h2>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/health</span><span class="badge badge-pub">público</span></div>
                <div class="endpoint-bd">Verifica se a API e o banco estão no ar.</div>
            </div>
        </div>

        <div class="card doc-section" id="produtos">
            <h2>Produtos e Estoque</h2>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/produtos</span><span class="badge badge-auth">auth</span></div>
                <div class="endpoint-bd">Lista produtos. Filtros: <code class="inline">busca</code>, <code class="inline">codigo_barras</code>, <code class="inline">com_estoque=1</code>, <code class="inline">page</code>, <code class="inline">per_page</code>.</div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/produtos/{id}</span></div>
                <div class="endpoint-bd">Detalhe do produto (inclui lotes e última compra).</div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/produtos/codigo/{ean}</span></div>
                <div class="endpoint-bd">Busca produto pelo código de barras (8 a 14 dígitos).</div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-patch">PATCH</span><span class="path">/v1/produtos/{id}</span></div>
                <div class="endpoint-bd">Atualiza <code class="inline">preco_venda</code> e/ou <code class="inline">codigo_barras</code> (vazio limpa).
                    <pre class="doc-code"><code>{ "preco_venda": 3.49, "codigo_barras": "7891234567895" }</code></pre>
                </div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/produtos/{id}/lotes</span></div>
                <div class="endpoint-bd">Lista lotes do produto. Use <code class="inline">?todos=1</code> para incluir zerados.</div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-post">POST</span><span class="path">/v1/produtos/{id}/movimentacoes</span></div>
                <div class="endpoint-bd">Movimenta estoque. <code class="inline">operacao</code>: <code class="inline">entrada</code>, <code class="inline">saida</code> (FIFO) ou <code class="inline">ajuste</code>.
                    <pre class="doc-code"><code>{ "operacao": "entrada", "quantidade": 12, "validade": "2027-03-31" }</code></pre>
                </div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/estoque/vencendo</span></div>
                <div class="endpoint-bd">Lotes que vencem em até <code class="inline">dias</code> (padrão 30), incluindo vencidos.</div>
            </div>
        </div>

        <div class="card doc-section" id="compras">
            <h2>Compras</h2>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/compras</span></div>
                <div class="endpoint-bd">Histórico de compras (itens de notas). Filtros: <code class="inline">produto</code>, <code class="inline">local</code>, <code class="inline">chave</code>, <code class="inline">codigo_barras</code>, <code class="inline">data_inicio</code>, <code class="inline">data_fim</code>, <code class="inline">order_by</code>, <code class="inline">order_dir</code>.</div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/compras/{id}</span></div>
                <div class="endpoint-bd">Detalhe de um item comprado.</div>
            </div>
        </div>

        <div class="card doc-section" id="notas">
            <h2>Notas / Fila de chaves (app Android)</h2>
            <p class="muted">O app envia a chave (44 dígitos) ou a URL do QR Code. A API guarda na fila; o importador do PC processa depois.</p>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-post">POST</span><span class="path">/v1/notas</span></div>
                <div class="endpoint-bd">Recebe chave de NF-e/NFC-e. Idempotente (reenvio retorna o registro existente).
                    <pre class="doc-code"><code>// por chave
{ "chave": "00000000000000000000000000000000000000000000", "origem": "android" }

// ou por URL do QR Code
{ "url": "https://...consulta?p=CHAVE44|2|1|1|1", "origem": "android" }</code></pre>
                </div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/notas/recebidas</span></div>
                <div class="endpoint-bd">Lista fila de chaves. Filtros: <code class="inline">status</code> (<code class="inline">pendente|processando|importada|erro</code>), <code class="inline">tipo</code> (<code class="inline">nfe|nfce</code>), paginação.</div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/notas/recebidas/{id}</span></div>
                <div class="endpoint-bd">Detalhe de uma chave recebida.</div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-patch">PATCH</span><span class="path">/v1/notas/recebidas/{id}</span></div>
                <div class="endpoint-bd">Atualiza status/mensagem da chave na fila.
                    <pre class="doc-code"><code>{ "status": "importada", "mensagem": "Importada pelo PC" }</code></pre>
                </div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/notas/{chave}</span></div>
                <div class="endpoint-bd">Consulta uma nota já importada pela chave de acesso (44 dígitos), com itens e totais.</div>
            </div>
        </div>

        <div class="card doc-section" id="precos">
            <h2>Preços</h2>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/precos/estatisticas?produto=...</span></div>
                <div class="endpoint-bd">Mínimo, média, máximo e quantidade de registros para o termo.</div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/precos/historico?produto=...</span></div>
                <div class="endpoint-bd">Série histórica de preços (para gráfico).</div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/precos/melhores?produto=...&amp;limit=10</span></div>
                <div class="endpoint-bd">Menores preços encontrados para o termo.</div>
            </div>
        </div>

        <div class="card doc-section" id="vendas">
            <h2>Vendas e Caixa</h2>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/vendas?data=AAAA-MM-DD&amp;fechado=0|1</span></div>
                <div class="endpoint-bd">Lista vendas do dia.</div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-post">POST</span><span class="path">/v1/vendas</span></div>
                <div class="endpoint-bd">Registra venda e baixa estoque.
                    <pre class="doc-code"><code>{ "itens": [{ "produto_id": 4, "quantidade": 2 }], "valor_recebido": 10.00 }</code></pre>
                </div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/vendas/{id}</span></div>
                <div class="endpoint-bd">Detalhe da venda.</div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-delete">DELETE</span><span class="path">/v1/vendas/{id}</span></div>
                <div class="endpoint-bd">Estorna a venda (devolve estoque). Não permite estornar venda de caixa fechado.</div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/caixa/resumo?data=AAAA-MM-DD</span></div>
                <div class="endpoint-bd">Resumo do caixa do dia (totais e produtos agrupados).</div>
            </div>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-post">POST</span><span class="path">/v1/caixa/fechamento</span></div>
                <div class="endpoint-bd">Fecha o caixa do dia.
                    <pre class="doc-code"><code>{ "data": "2026-10-20" }</code></pre>
                </div>
            </div>
        </div>

        <div class="card doc-section" id="relatorios">
            <h2>Relatórios</h2>
            <div class="endpoint">
                <div class="endpoint-hd"><span class="method m-get">GET</span><span class="path">/v1/relatorios/produtos</span></div>
                <div class="endpoint-bd">Venda x custo, margem, estoque e valor total do estoque. Filtros: <code class="inline">busca</code>, paginação.</div>
            </div>
        </div>

        <div class="card doc-section" id="erros">
            <h2>Erros</h2>
            <table class="kv">
                <tr><th>Status</th><th>Código</th><th>Quando</th></tr>
                <tr><td>400</td><td><code class="inline">requisicao_invalida</code></td><td>JSON malformado, parâmetro inválido.</td></tr>
                <tr><td>401</td><td><code class="inline">nao_autorizado</code></td><td>Chave ausente/inválida/inativa.</td></tr>
                <tr><td>404</td><td><code class="inline">nao_encontrado</code></td><td>Recurso ou rota inexistente.</td></tr>
                <tr><td>405</td><td><code class="inline">metodo_nao_permitido</code></td><td>Método HTTP não aceito na rota.</td></tr>
                <tr><td>409</td><td><code class="inline">conflito</code></td><td>Conflito de estado (ex.: código de barras duplicado, estorno de caixa fechado).</td></tr>
                <tr><td>422</td><td><code class="inline">validacao</code></td><td>Dados inválidos; <code class="inline">details</code> traz o erro por campo.</td></tr>
                <tr><td>500</td><td><code class="inline">erro_interno</code></td><td>Erro inesperado (registrado em <code class="inline">api/logs/</code>).</td></tr>
            </table>
        </div>
    </div>
</div>

<script>
function copiarTexto(texto, btn) {
    navigator.clipboard.writeText(texto).then(() => {
        const original = btn.innerHTML;
        btn.innerHTML = 'Copiado';
        setTimeout(() => btn.innerHTML = original, 1200);
    });
}
</script>
<?php rodapePagina(); ?>
