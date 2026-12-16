<?php
/**
 * Endpoint JSON do módulo de notas fiscais.
 *
 * POST acao=analisar_chave     chave            -> valida/decompõe e diz qual caminho de importação usar
 * POST acao=importar_chave     chave, comprador, categoria -> NF-e 55 via SEFAZ (certificado A1)
 * POST acao=manifestar         chave            -> Ciência da Operação + nova consulta
 * POST acao=importar_meudanfe  chave, comprador, categoria -> NF-e 55 pela API oficial do Meu Danfe
 * POST acao=procurar_download  chave, desde, comprador, categoria -> acha o XML baixado do meudanfe.com.br
 * POST acao=upload_xml         arquivos[], comprador, categoria
 * POST acao=manual             JSON da nota digitada
 * POST acao=classificar        id, comprador, categoria
 * POST acao=excluir            id
 * POST acao=config_mei         cnpj, cpf, nome, limite_anual, inicio_atividade, receita_ano, receita_valor
 * POST acao=importar_historico comprador (CNPJ | CPF | OUTRO)
 * GET  acao=xml&id=            download do XML
 */
require_once __DIR__ . '/nfe/NotasRepositorio.php';
require_once __DIR__ . '/nfe/SefazDistribuicao.php';
require_once __DIR__ . '/nfe/MeuDanfe.php';

date_default_timezone_set('America/Sao_Paulo');

function responder(array $dados, int $http = 200): void
{
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($dados, JSON_UNESCAPED_UNICODE);
    exit;
}

function falhar(string $mensagem, int $http = 400): void
{
    responder(['ok' => false, 'erro' => $mensagem], $http);
}

function numeroBr($v): float
{
    $v = trim((string) $v);
    if ($v === '') {
        return 0.0;
    }
    if (strpos($v, ',') !== false) {
        $v = str_replace(['.', ','], ['', '.'], $v);
    }
    return (float) preg_replace('/[^\d.\-]/', '', $v);
}

$acao = $_POST['acao'] ?? $_GET['acao'] ?? '';
$corpoJson = null;
if (stripos($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '', 'application/json') !== false) {
    $corpoJson = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $acao = $corpoJson['acao'] ?? $acao;
}

try {
    $repo = new NotasRepositorio();
} catch (Throwable $e) {
    falhar('Não foi possível abrir o banco de dados: ' . $e->getMessage(), 500);
}

try {
    switch ($acao) {
        // -----------------------------------------------------------------
        case 'analisar_chave': {
            $info = ChaveAcesso::decompor((string) ($_POST['chave'] ?? ''));
            $existente = $repo->porChave($info['chave']);
            $certificado = SefazDistribuicao::configurado();

            if ($existente && $existente['situacao'] === 'completa') {
                $caminho = 'ja_importada';
            } elseif ($info['modelo'] === '55') {
                // Certificado (SEFAZ, grátis) > API Meu Danfe (automático) > site Meu Danfe (captcha manual)
                $caminho = $certificado ? 'sefaz' : (MeuDanfe::apiKeyConfigurada() !== '' ? 'meudanfe_api' : 'meudanfe_navegador');
            } elseif ($info['modelo'] === '65') {
                $caminho = $info['uf'] === 'PA' ? 'sefa_navegador' : 'nfce_outra_uf';
            } else {
                $caminho = 'nao_suportado';
            }

            responder([
                'ok' => true,
                'info' => $info,
                'emitente_formatado' => Documento::formatar($info['emitente_doc']),
                'caminho' => $caminho,
                'existente' => $existente ? ['id' => (int) $existente['id'], 'situacao' => $existente['situacao']] : null,
                'certificado' => $certificado,
                'agora' => time(),
                'pasta_downloads' => MeuDanfe::pastaDownloads(),
            ]);
        }

        // -----------------------------------------------------------------
        case 'importar_meudanfe': {
            $info = ChaveAcesso::decompor((string) ($_POST['chave'] ?? ''));
            if ($info['modelo'] !== '55') {
                falhar('O Meu Danfe só busca NF-e (modelo 55). Esta chave é de ' . $info['modelo_nome'] . '.');
            }
            $apiKey = MeuDanfe::apiKeyConfigurada();
            if ($apiKey === '') {
                falhar('Api-Key do Meu Danfe não configurada em nfe/config.php.');
            }
            @set_time_limit(90);
            $ret = (new MeuDanfe($apiKey))->buscarXml($info['chave']);
            if ($ret['xml'] === null) {
                falhar($ret['mensagem']);
            }
            $nota = NfeXml::ler($ret['xml']);
            $resultado = $repo->salvar($nota, 'meudanfe', $_POST['comprador'] ?? null, $_POST['categoria'] ?? null, $ret['xml']);
            responder(['ok' => true, 'resultado' => $resultado, 'resumo' => false, 'mensagem' => $resultado['mensagem']]);
        }

        case 'procurar_download': {
            $info = ChaveAcesso::decompor((string) ($_POST['chave'] ?? ''));
            $desde = (int) ($_POST['desde'] ?? 0) ?: time() - 600;
            $pasta = MeuDanfe::pastaDownloads();
            if ($pasta === null) {
                falhar('Não achei a pasta Downloads. Informe "pasta_downloads" em nfe/config.php ou use a aba Upload de XML.');
            }
            $arquivo = MeuDanfe::procurarNoDownloads($info['chave'], $desde, $pasta);
            if ($arquivo === null) {
                responder(['ok' => true, 'encontrado' => false]);
            }
            $conteudo = (string) file_get_contents($arquivo);
            $nota = NfeXml::ler($conteudo);
            if ($nota['chave'] !== $info['chave']) {
                responder(['ok' => true, 'encontrado' => false]);
            }
            $resultado = $repo->salvar($nota, 'meudanfe', $_POST['comprador'] ?? null, $_POST['categoria'] ?? null, $conteudo);
            responder(['ok' => true, 'encontrado' => true, 'arquivo' => basename($arquivo), 'resultado' => $resultado,
                'mensagem' => $resultado['mensagem']]);
        }

        // -----------------------------------------------------------------
        case 'importar_chave':
        case 'manifestar': {
            $info = ChaveAcesso::decompor((string) ($_POST['chave'] ?? ''));
            if ($info['modelo'] !== '55') {
                falhar('O download pela SEFAZ só existe para NF-e (modelo 55). Esta chave é de ' . $info['modelo_nome'] . '.');
            }
            if (!SefazDistribuicao::configurado()) {
                falhar('Configure o certificado digital A1 em nfe/config.php para baixar NF-e pela SEFAZ.');
            }
            $sefaz = new SefazDistribuicao();

            $manifestacao = null;
            if ($acao === 'manifestar') {
                $manifestacao = $sefaz->manifestarCiencia($info['chave']);
                if (!$manifestacao['ok']) {
                    falhar('A SEFAZ recusou a Ciência da Operação: ' . $manifestacao['cstat'] . ' - ' . $manifestacao['motivo']);
                }
            }

            $ret = $sefaz->consultarChave($info['chave']);
            if ($ret['cstat'] !== '138' || !$ret['documentos']) {
                $dica = [
                    '137' => 'Nenhum documento encontrado para o seu CNPJ/CPF. A nota foi emitida contra outro destinatário ou ainda não chegou ao Ambiente Nacional.',
                    '656' => 'Consumo indevido: a SEFAZ bloqueia consultas repetidas por cerca de 1 hora. Tente mais tarde.',
                    '641' => 'Esta NF-e foi emitida para outro CNPJ/CPF, não para o titular do certificado.',
                    '632' => 'Solicitação fora do prazo: a SEFAZ só entrega notas dos últimos 90 dias.',
                ][$ret['cstat']] ?? '';
                falhar(trim("SEFAZ: {$ret['cstat']} - {$ret['motivo']}. $dica"));
            }

            $comprador = $_POST['comprador'] ?? null;
            $categoria = $_POST['categoria'] ?? null;
            $resultado = null;
            $resumo = false;
            foreach ($ret['documentos'] as $docSefaz) {
                if (stripos($docSefaz['schema'], 'procNFe') !== false || stripos($docSefaz['schema'], 'resNFe') !== false) {
                    $nota = NfeXml::ler($docSefaz['xml']);
                    $resumo = $nota['situacao'] === 'resumo';
                    $resultado = $repo->salvar($nota, 'sefaz_dfe', $comprador, $categoria, $resumo ? null : $docSefaz['xml']);
                    if (!$resumo) {
                        break;
                    }
                }
            }
            if (!$resultado) {
                falhar('A SEFAZ devolveu documentos, mas nenhum era a NF-e (talvez só eventos).');
            }

            responder([
                'ok' => true,
                'resultado' => $resultado,
                'resumo' => $resumo,
                'mensagem' => $resumo
                    ? 'A SEFAZ liberou só o resumo da nota (valor, emitente, data). Para baixar o XML completo com os itens, clique em "Manifestar ciência e baixar XML".'
                    : $resultado['mensagem'],
                'manifestacao' => $manifestacao,
            ]);
        }

        // -----------------------------------------------------------------
        case 'upload_xml': {
            if (empty($_FILES['arquivos'])) {
                falhar('Nenhum arquivo enviado.');
            }
            $arquivos = $_FILES['arquivos'];
            $nomes = (array) $arquivos['name'];
            $comprador = $_POST['comprador'] ?? null;
            $categoria = $_POST['categoria'] ?? null;
            $resultados = [];

            foreach ($nomes as $i => $nome) {
                $tmp = ((array) $arquivos['tmp_name'])[$i] ?? '';
                $erroUp = ((array) $arquivos['error'])[$i] ?? UPLOAD_ERR_NO_FILE;
                if ($erroUp !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
                    $resultados[] = ['arquivo' => $nome, 'ok' => false, 'mensagem' => 'Falha no envio do arquivo.'];
                    continue;
                }
                if (filesize($tmp) > 5 * 1024 * 1024) {
                    $resultados[] = ['arquivo' => $nome, 'ok' => false, 'mensagem' => 'Arquivo maior que 5 MB.'];
                    continue;
                }
                try {
                    $conteudo = (string) file_get_contents($tmp);
                    $nota = NfeXml::ler($conteudo);
                    $r = $repo->salvar($nota, 'upload_xml', $comprador ?: null, $categoria ?: null, $conteudo);
                    $resultados[] = ['arquivo' => $nome, 'ok' => $r['status'] !== 'duplicada', 'status' => $r['status'],
                        'id' => $r['id'], 'mensagem' => $r['mensagem'] . ' ' . $nota['emitente']['nome'] . ' - R$ ' . number_format($nota['valor_total'], 2, ',', '.')];
                } catch (Throwable $e) {
                    $resultados[] = ['arquivo' => $nome, 'ok' => false, 'mensagem' => $e->getMessage()];
                }
            }
            responder(['ok' => true, 'resultados' => $resultados]);
        }

        // -----------------------------------------------------------------
        case 'manual': {
            $d = $corpoJson ?? [];
            $chave = ChaveAcesso::limpar((string) ($d['chave'] ?? ''));
            $info = null;
            if ($chave !== '') {
                $info = ChaveAcesso::decompor($chave); // lança erro se inválida
            }

            $emitNome = trim((string) ($d['emitente_nome'] ?? ''));
            if ($emitNome === '') {
                falhar('Informe o nome do estabelecimento (emitente).');
            }
            $emitCnpj = Documento::limpar($d['emitente_cnpj'] ?? '') ?: ($info['emitente_doc'] ?? '');
            if ($emitCnpj !== '' && strlen($emitCnpj) === 14 && !Documento::cnpjValido($emitCnpj)) {
                falhar('CNPJ do emitente inválido.');
            }
            $emissao = trim((string) ($d['data_emissao'] ?? ''));
            $ts = $emissao !== '' ? strtotime(str_replace('T', ' ', $emissao)) : false;
            if (!$ts) {
                falhar('Informe a data de emissão.');
            }

            $itens = [];
            foreach ((array) ($d['itens'] ?? []) as $it) {
                $desc = trim((string) ($it['descricao'] ?? ''));
                $qtd = numeroBr($it['quantidade'] ?? 0);
                $vun = numeroBr($it['valor_unitario'] ?? 0);
                if ($desc === '' || $qtd <= 0 || $vun <= 0) {
                    continue;
                }
                $itens[] = [
                    'codigo' => trim((string) ($it['codigo'] ?? '')),
                    'ean' => trim((string) ($it['ean'] ?? '')),
                    'descricao' => mb_strtoupper($desc, 'UTF-8'),
                    'ncm' => preg_replace('/\D/', '', (string) ($it['ncm'] ?? '')),
                    'cfop' => preg_replace('/\D/', '', (string) ($it['cfop'] ?? '')),
                    'unidade' => mb_strtoupper(trim((string) ($it['unidade'] ?? 'UN')) ?: 'UN', 'UTF-8'),
                    'quantidade' => $qtd,
                    'valor_unitario' => $vun,
                    'valor_total' => round($qtd * $vun, 2),
                    'valor_desconto' => numeroBr($it['valor_desconto'] ?? 0),
                ];
            }
            $valorInformado = numeroBr($d['valor_total'] ?? 0);
            if (!$itens && $valorInformado <= 0) {
                falhar('Inclua ao menos um item ou informe o valor total da nota.');
            }
            if (!$itens) {
                // Nota só com o total (ex.: cupom sem detalhamento): vira um item único.
                $itens[] = ['descricao' => 'COMPRA SEM DETALHAMENTO DE ITENS', 'unidade' => 'UN', 'quantidade' => 1,
                    'valor_unitario' => $valorInformado, 'valor_total' => $valorInformado];
            }

            $nota = [
                'chave' => $chave ?: null,
                'modelo' => $info['modelo'] ?? ((string) ($d['modelo'] ?? '65') === '55' ? '55' : '65'),
                'serie' => $info['serie'] ?? (string) (int) ($d['serie'] ?? 1),
                'numero' => $info['numero'] ?? trim((string) ($d['numero'] ?? '')),
                'data_emissao' => date('Y-m-d H:i:s', $ts),
                'natureza' => 'VENDA',
                'emitente' => ['cnpj' => $emitCnpj, 'nome' => mb_strtoupper($emitNome, 'UTF-8'), 'uf' => $info['uf'] ?? strtoupper((string) ($d['emitente_uf'] ?? 'PA'))],
                'destinatario' => ['doc' => Documento::limpar($d['destinatario_doc'] ?? ''), 'nome' => trim((string) ($d['destinatario_nome'] ?? ''))],
                'itens' => $itens,
                'valor_desconto' => numeroBr($d['valor_desconto'] ?? 0),
                'valor_frete' => numeroBr($d['valor_frete'] ?? 0),
                'valor_outros' => numeroBr($d['valor_outros'] ?? 0),
                'pagamentos' => [['tipo' => (string) ($d['forma_pagamento'] ?? '99'), 'valor' => 0]],
                'info_complementar' => trim((string) ($d['observacao'] ?? '')),
                'observacao' => trim((string) ($d['observacao'] ?? '')),
                'situacao' => 'completa',
            ];
            // Total da nota = soma dos itens - desconto + frete + outros
            $soma = array_sum(array_column($itens, 'valor_total'));
            $nota['valor_produtos'] = round($soma, 2);
            $nota['valor_total'] = round($soma - $nota['valor_desconto'] + $nota['valor_frete'] + $nota['valor_outros'], 2);
            $nota['pagamentos'][0]['valor'] = $nota['valor_total'];

            $r = $repo->salvar($nota, 'manual', $d['comprador'] ?? null, $d['categoria'] ?? null, null);
            responder(['ok' => $r['status'] !== 'duplicada', 'resultado' => $r, 'mensagem' => $r['mensagem'],
                'erro' => $r['status'] === 'duplicada' ? $r['mensagem'] : null]);
        }

        // -----------------------------------------------------------------
        case 'classificar': {
            $ok = $repo->atualizarClassificacao((int) ($_POST['id'] ?? 0), $_POST['comprador'] ?? null, $_POST['categoria'] ?? null);
            responder(['ok' => $ok]);
        }

        case 'excluir': {
            responder(['ok' => $repo->excluir((int) ($_POST['id'] ?? 0))]);
        }

        // -----------------------------------------------------------------
        case 'reclassificar_auto': {
            $ano = isset($_POST['ano']) && $_POST['ano'] !== '' ? (int) $_POST['ano'] : null;
            $r = $repo->reclassificarAutomatico($ano);
            responder($r);
        }

        case 'config_mei': {
            $cnpj = Documento::limpar($_POST['cnpj'] ?? '');
            $cpf = Documento::limpar($_POST['cpf'] ?? '');
            if ($cnpj !== '' && !Documento::cnpjValido($cnpj)) {
                falhar('CNPJ inválido.');
            }
            if ($cpf !== '' && !Documento::cpfValido($cpf)) {
                falhar('CPF inválido.');
            }
            $repo->salvarConfig('mei_cnpj', $cnpj);
            $repo->salvarConfig('mei_cpf', $cpf);
            $repo->salvarConfig('mei_nome', trim((string) ($_POST['nome'] ?? '')));
            $limite = numeroBr($_POST['limite_anual'] ?? '');
            $repo->salvarConfig('mei_limite_anual', $limite > 0 ? $limite : NotasRepositorio::LIMITE_MEI_PADRAO);
            $inicio = (string) ($_POST['inicio_atividade'] ?? '');
            $repo->salvarConfig('mei_inicio_atividade', preg_match('/^\d{4}-\d{2}(-\d{2})?$/', $inicio) ? substr($inicio . '-01', 0, 10) : '');

            $ano = (int) ($_POST['receita_ano'] ?? 0);
            if ($ano >= 2000 && $ano <= 2100 && array_key_exists('receita_valor', $_POST)) {
                $valor = trim((string) $_POST['receita_valor']);
                $repo->salvarConfig('mei_receita_' . $ano, $valor === '' ? null : numeroBr($valor));
            }
            responder(['ok' => true]);
        }

        case 'importar_historico': {
            $tipo = (string) ($_POST['comprador'] ?? 'OUTRO');
            $tipo = in_array($tipo, array_keys(NotasRepositorio::TIPOS_COMPRADOR), true) ? $tipo : 'OUTRO';
            $qtd = $repo->importarHistorico($tipo);
            responder(['ok' => true, 'criadas' => $qtd]);
        }

        // -----------------------------------------------------------------
        case 'xml': {
            $nota = $repo->porId((int) ($_GET['id'] ?? 0));
            if (!$nota) {
                falhar('Nota não encontrada.', 404);
            }
            $caminho = $repo->caminhoXml($nota);
            $conteudo = $caminho ? file_get_contents($caminho) : NfeXml::gerar($repo->notaCanonica((int) $nota['id']));
            $nome = $caminho ? basename($caminho) : (($nota['chave'] ?: 'nota-' . $nota['id']) . '-nfe.xml');
            header('Content-Type: application/xml; charset=utf-8');
            header('Content-Disposition: ' . (isset($_GET['ver']) ? 'inline' : 'attachment') . '; filename="' . $nome . '"');
            echo $conteudo;
            exit;
        }

        default:
            falhar('Ação desconhecida.');
    }
} catch (InvalidArgumentException $e) {
    falhar($e->getMessage());
} catch (Throwable $e) {
    falhar($e->getMessage(), 500);
}
