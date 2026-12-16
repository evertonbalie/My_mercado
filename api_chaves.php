<?php
require_once __DIR__ . '/api/bootstrap.php';
require_once __DIR__ . '/nfe/layout.php';

use Api\Database;
use Api\Services\ApiKeyService;

date_default_timezone_set('America/Sao_Paulo');

$svc = new ApiKeyService(Database::conexao());
// Migra chaves do config.php para o banco na primeira abertura
$svc->migrarDoConfig((array) Api\Config::get('api_keys', []));

$msg = null;
$erro = null;
$chaveNova = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';
    try {
        if ($acao === 'criar') {
            $nome = trim((string) ($_POST['nome'] ?? ''));
            $nova = $svc->criar($nome ?: 'Nova chave');
            $chaveNova = $nova['chave'] ?? null;
            $msg = 'Chave criada. Copie agora e guarde em local seguro.';
        } elseif ($acao === 'alternar') {
            $id = (int) ($_POST['id'] ?? 0);
            $svc->alternar($id);
            $msg = 'Status da chave atualizado.';
        } elseif ($acao === 'renomear') {
            $id = (int) ($_POST['id'] ?? 0);
            $nome = trim((string) ($_POST['nome'] ?? ''));
            $svc->renomear($id, $nome);
            $msg = 'Nome atualizado.';
        } elseif ($acao === 'excluir') {
            $id = (int) ($_POST['id'] ?? 0);
            $svc->excluir($id);
            $msg = 'Chave excluída.';
        }
    } catch (Throwable $e) {
        $erro = $e->getMessage();
    }
}

$chaves = $svc->listar();

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$baseUrl = $scheme . '://' . $host . $basePath . '/api/v1';

topoPagina('Chaves da API', 'api');
?>
<div class="card">
    <h1><i class="fas fa-key"></i> Chaves da API</h1>
    <p class="muted">Crie e gerencie as chaves usadas para acessar a API (<code>X-API-Key</code>). Cada aplicativo/integração deve ter sua própria chave.</p>

    <?php if ($msg): ?><div class="alerta alerta-ok"><i class="fas fa-circle-check"></i> <?= h($msg) ?></div><?php endif; ?>
    <?php if ($erro): ?><div class="alerta alerta-erro"><i class="fas fa-circle-xmark"></i> <?= h($erro) ?></div><?php endif; ?>

    <?php if ($chaveNova): ?>
        <div class="alerta alerta-info">
            <b>Nova chave (copie agora):</b>
            <div style="display:flex; gap:8px; margin-top:8px; align-items:center; flex-wrap:wrap;">
                <input id="chaveNova" value="<?= h($chaveNova) ?>" readonly style="font-family:monospace; font-size:15px; flex:1; min-width:260px;">
                <button class="btn btn-verde btn-sm" type="button" onclick="copiar('chaveNova', this)"><i class="fas fa-copy"></i> Copiar</button>
            </div>
        </div>
    <?php endif; ?>

    <form method="post" class="linha-acoes" style="margin-bottom:18px;">
        <input type="hidden" name="acao" value="criar">
        <div style="flex:1; min-width:220px;">
            <label for="nome">Nome da chave (ex.: App Android, Integração Loja)</label>
            <input id="nome" name="nome" placeholder="Nome para identificar onde a chave será usada" maxlength="80">
        </div>
        <div style="align-self:flex-end;">
            <button class="btn btn-verde" type="submit"><i class="fas fa-plus"></i> Gerar nova chave</button>
        </div>
    </form>

    <table>
        <thead>
            <tr>
                <th>Nome</th>
                <th>Chave</th>
                <th>Status</th>
                <th>Criada em</th>
                <th>Último uso</th>
                <th class="nao-imprimir">Ações</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$chaves): ?>
                <tr><td colspan="6" class="muted">Nenhuma chave cadastrada.</td></tr>
            <?php endif; ?>
            <?php foreach ($chaves as $c): ?>
                <?php $id = (int) $c['id']; $ativa = (int) $c['ativa'] === 1; ?>
                <tr>
                    <td>
                        <form method="post" style="display:flex; gap:6px; align-items:center;">
                            <input type="hidden" name="acao" value="renomear">
                            <input type="hidden" name="id" value="<?= $id ?>">
                            <input name="nome" value="<?= h($c['nome']) ?>" style="min-width:160px;">
                            <button class="btn btn-claro btn-sm nao-imprimir" type="submit" title="Salvar nome"><i class="fas fa-save"></i></button>
                        </form>
                    </td>
                    <td>
                        <div style="display:flex; gap:6px; align-items:center;">
                            <code id="k<?= $id ?>" style="font-size:12px; word-break:break-all;"><?= h($c['chave']) ?></code>
                            <button class="btn btn-claro btn-sm nao-imprimir" type="button" onclick="copiar('k<?= $id ?>', this)" title="Copiar"><i class="fas fa-copy"></i></button>
                        </div>
                    </td>
                    <td>
                        <?php if ($ativa): ?>
                            <span class="tag tag-cnpj">Ativa</span>
                        <?php else: ?>
                            <span class="tag tag-resumo">Inativa</span>
                        <?php endif; ?>
                    </td>
                    <td><?= h(dataHoraBr($c['criada_em'], true)) ?></td>
                    <td><?= $c['ultimo_uso_em'] ? h(dataHoraBr($c['ultimo_uso_em'], true)) : '<span class="muted">Nunca</span>' ?></td>
                    <td class="nao-imprimir">
                        <div style="display:flex; gap:6px; flex-wrap:wrap;">
                            <form method="post">
                                <input type="hidden" name="acao" value="alternar">
                                <input type="hidden" name="id" value="<?= $id ?>">
                                <button class="btn btn-cinza btn-sm" type="submit"><?= $ativa ? 'Desativar' : 'Ativar' ?></button>
                            </form>
                            <form method="post" onsubmit="return confirm('Excluir esta chave? Os apps que a usam vão parar de acessar a API.');">
                                <input type="hidden" name="acao" value="excluir">
                                <input type="hidden" name="id" value="<?= $id ?>">
                                <button class="btn btn-vermelho btn-sm" type="submit">Excluir</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="card">
    <h2><i class="fas fa-plug"></i> Como usar</h2>
    <div class="grade">
        <div>
            <label>URL base da API</label>
            <div style="display:flex; gap:6px;">
                <input id="baseUrl" value="<?= h($baseUrl) ?>" readonly style="font-family:monospace;">
                <button class="btn btn-claro btn-sm" type="button" onclick="copiar('baseUrl', this)"><i class="fas fa-copy"></i></button>
            </div>
        </div>
        <div>
            <label>Health check (público)</label>
            <div style="display:flex; gap:6px;">
                <input id="healthUrl" value="<?= h($baseUrl . '/health') ?>" readonly style="font-family:monospace;">
                <button class="btn btn-claro btn-sm" type="button" onclick="copiar('healthUrl', this)"><i class="fas fa-copy"></i></button>
            </div>
        </div>
    </div>
    <p class="muted" style="margin-top:12px;">Envie a chave no header <code>X-API-Key: SUA_CHAVE</code> (ou <code>Authorization: Bearer SUA_CHAVE</code>). Todas as rotas exigem chave, exceto <code>GET /v1/health</code>.</p>
    <pre style="background:#1e1e1e; color:#dcdcdc; padding:14px; border-radius:8px; overflow:auto; font-size:13px; line-height:1.5;"><code>curl -H "X-API-Key: SUA_CHAVE" <?= h($baseUrl) ?>/produtos

curl -X POST <?= h($baseUrl) ?>/notas \
  -H "X-API-Key: SUA_CHAVE" \
  -H "Content-Type: application/json" \
  -d '{"chave":"00000000000000000000000000000000000000000000","origem":"android"}'</code></pre>
    <p style="margin-top:10px;"><a class="btn btn-roxo" href="api_docs.php"><i class="fas fa-book"></i> Ver documentação completa da API</a></p>
</div>

<script>
function copiar(id, btn) {
    const el = document.getElementById(id);
    const texto = el.value !== undefined ? el.value : el.textContent;
    navigator.clipboard.writeText(texto).then(() => {
        const original = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-check"></i> Copiado';
        setTimeout(() => btn.innerHTML = original, 1200);
    });
}
</script>
<?php rodapePagina(); ?>
