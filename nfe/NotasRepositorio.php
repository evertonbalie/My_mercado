<?php
require_once __DIR__ . '/ChaveAcesso.php';
require_once __DIR__ . '/NfeXml.php';
require_once __DIR__ . '/CatalogoProdutos.php';

/**
 * Persistência das notas fiscais de compra (tabelas notas_fiscais / notas_fiscais_itens)
 * e cálculos do controle de despesas / limite do MEI.
 *
 * Cada item salvo também vai para a tabela "compras", que alimenta o comparador de preços.
 */
class NotasRepositorio
{
    public const CATEGORIAS = [
        'revenda' => 'Mercadoria para revenda',
        'insumo' => 'Insumo / matéria-prima',
        'uso_consumo' => 'Uso e consumo do negócio',
        'pessoal' => 'Despesa pessoal',
        'controle' => 'Controle (fora do MEI)',
    ];

    public const TIPOS_COMPRADOR = [
        'CNPJ' => 'CNPJ do MEI',
        'CPF' => 'Meu CPF',
        'OUTRO' => 'Outro CPF/CNPJ',
    ];

    public const ORIGENS = [
        'sefaz_dfe' => 'SEFAZ (Distribuição DF-e)',
        'meudanfe' => 'Meu Danfe',
        'sefa_consulta' => 'Consulta pública SEFA',
        'upload_xml' => 'Upload de XML',
        'manual' => 'Digitação manual',
        'historico' => 'Histórico de compras',
    ];

    /** Limite anual de faturamento do MEI (LC 123/2006, art. 18-A §1º). Editável na tela. */
    public const LIMITE_MEI_PADRAO = 81000.00;

    private PDO $pdo;
    private string $pastaXml;

    public function __construct(?PDO $pdo = null)
    {
        $raiz = dirname(__DIR__);
        $this->pdo = $pdo ?? new PDO('sqlite:' . $raiz . DIRECTORY_SEPARATOR . 'meus_precos.db');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->pastaXml = $raiz . DIRECTORY_SEPARATOR . 'notas_xml';
        $this->criarTabelas();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    private function criarTabelas(): void
    {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS notas_fiscais (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            chave TEXT UNIQUE,
            modelo TEXT,
            serie TEXT,
            numero TEXT,
            data_emissao DATETIME,
            natureza TEXT,
            emitente_cnpj TEXT,
            emitente_nome TEXT,
            emitente_uf TEXT,
            destinatario_doc TEXT,
            destinatario_nome TEXT,
            comprador_tipo TEXT NOT NULL DEFAULT 'OUTRO',
            categoria TEXT NOT NULL DEFAULT 'revenda',
            valor_produtos REAL DEFAULT 0,
            valor_desconto REAL DEFAULT 0,
            valor_frete REAL DEFAULT 0,
            valor_outros REAL DEFAULT 0,
            valor_total REAL DEFAULT 0,
            forma_pagamento TEXT,
            protocolo TEXT,
            origem TEXT,
            situacao TEXT NOT NULL DEFAULT 'completa',
            xml_arquivo TEXT,
            observacao TEXT,
            importada_em DATETIME
        )");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS notas_fiscais_itens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nota_id INTEGER NOT NULL REFERENCES notas_fiscais(id) ON DELETE CASCADE,
            n_item INTEGER,
            codigo TEXT,
            ean TEXT,
            descricao TEXT,
            ncm TEXT,
            cfop TEXT,
            unidade TEXT,
            quantidade REAL,
            valor_unitario REAL,
            valor_total REAL,
            valor_desconto REAL DEFAULT 0
        )");
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_nf_emissao ON notas_fiscais(data_emissao)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_nf_itens_nota ON notas_fiscais_itens(nota_id)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS configuracoes (chave TEXT PRIMARY KEY, valor TEXT)');
    }

    // =====================================================================
    // CONFIGURAÇÕES DO MEI
    // =====================================================================

    public function config(string $chave, $padrao = null)
    {
        $st = $this->pdo->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
        $st->execute([$chave]);
        $v = $st->fetchColumn();
        return ($v === false || $v === null || $v === '') ? $padrao : $v;
    }

    public function salvarConfig(string $chave, $valor): void
    {
        $st = $this->pdo->prepare('INSERT INTO configuracoes (chave, valor) VALUES (?, ?)
            ON CONFLICT(chave) DO UPDATE SET valor = excluded.valor');
        $st->execute([$chave, $valor === null ? null : (string) $valor]);
    }

    public function configMei(): array
    {
        return [
            'cnpj' => (string) $this->config('mei_cnpj', ''),
            'cpf' => (string) $this->config('mei_cpf', ''),
            'nome' => (string) $this->config('mei_nome', ''),
            'limite_anual' => (float) $this->config('mei_limite_anual', self::LIMITE_MEI_PADRAO),
            'inicio_atividade' => (string) $this->config('mei_inicio_atividade', ''), // Y-m-d
        ];
    }

    /** Só o CNPJ configurado do MEI conta; qualquer outro documento fica em OUTRO (controle). */
    public function detectarComprador(array $nota): ?string
    {
        $cfg = $this->configMei();
        $cnpj = Documento::limpar($cfg['cnpj']);
        $cpf = Documento::limpar($cfg['cpf']);
        $doc = Documento::limpar($nota['destinatario']['doc'] ?? '');
        if ($doc !== '') {
            if ($cnpj !== '' && $doc === $cnpj) {
                return 'CNPJ';
            }
            if ($cpf !== '' && $doc === $cpf) {
                return 'CPF';
            }
            return 'OUTRO';
        }
        return $cnpj !== '' ? 'OUTRO' : null;
    }

    // =====================================================================
    // GRAVAÇÃO
    // =====================================================================

    public function porChave(string $chave): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM notas_fiscais WHERE chave = ?');
        $st->execute([$chave]);
        return $st->fetch() ?: null;
    }

    public function porId(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM notas_fiscais WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public function itens(int $notaId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM notas_fiscais_itens WHERE nota_id = ? ORDER BY n_item, id');
        $st->execute([$notaId]);
        return $st->fetchAll();
    }

    /**
     * Salva uma nota canônica (ver NfeXml).
     *
     * @param string      $origem         sefaz_dfe | sefa_consulta | upload_xml | manual | historico
     * @param string|null $compradorTipo  CNPJ | CPF | OUTRO (null = detecta pelo destinatário, padrão OUTRO)
     * @param string|null $xmlOriginal    XML recebido da SEFAZ/upload. Null = gera o XML no leiaute 4.00.
     * @param bool        $registrarCompras  também grava os itens na tabela "compras" (comparador de preços)
     * @return array{id:int, status:string, mensagem:string}
     *         status: nova | atualizada | duplicada
     */
    public function salvar(array $nota, string $origem, ?string $compradorTipo = null, ?string $categoria = null, ?string $xmlOriginal = null, bool $registrarCompras = true): array
    {
        $chave = preg_replace('/\D/', '', (string) ($nota['chave'] ?? '')) ?: null;
        if ($chave !== null && strlen($chave) !== 44) {
            $chave = null;
        }
        $nota['chave'] = $chave;
        $nota['origem'] = $origem;

        $compradorTipo = in_array($compradorTipo, array_keys(self::TIPOS_COMPRADOR), true)
            ? $compradorTipo
            : ($this->detectarComprador($nota) ?? 'OUTRO');
        $categoria = isset(self::CATEGORIAS[(string) $categoria])
            ? $categoria
            : ($compradorTipo === 'CNPJ' ? 'revenda' : ($compradorTipo === 'CPF' ? 'pessoal' : 'controle'));

        $existente = $chave ? $this->porChave($chave) : null;
        if ($existente) {
            // Só substitui se a nova versão for mais completa (resumo -> nota completa).
            $melhora = $existente['situacao'] === 'resumo' && ($nota['situacao'] ?? 'completa') === 'completa';
            if (!$melhora) {
                return ['id' => (int) $existente['id'], 'status' => 'duplicada', 'mensagem' => 'Esta nota já estava importada (nº ' . $existente['numero'] . ').'];
            }
        }

        // Valores: se a nota não trouxe o total, calcula pelos itens.
        $somaItens = 0.0;
        foreach ($nota['itens'] ?? [] as $i => $it) {
            $vt = (float) ($it['valor_total'] ?? 0);
            if ($vt <= 0) {
                $vt = round((float) ($it['quantidade'] ?? 0) * (float) ($it['valor_unitario'] ?? 0), 2);
                $nota['itens'][$i]['valor_total'] = $vt;
            }
            $somaItens += $vt;
        }
        if (empty($nota['valor_produtos'])) {
            $nota['valor_produtos'] = round($somaItens, 2);
        }
        if (empty($nota['valor_total'])) {
            $nota['valor_total'] = round((float) $nota['valor_produtos'] - (float) ($nota['valor_desconto'] ?? 0)
                + (float) ($nota['valor_frete'] ?? 0) + (float) ($nota['valor_outros'] ?? 0), 2);
        }

        $formaPagamento = '';
        if (!empty($nota['pagamentos'])) {
            $formaPagamento = implode(', ', array_unique(array_map(
                static fn($p) => NfeXml::FORMAS_PAGAMENTO[str_pad((string) ($p['tipo'] ?? '99'), 2, '0', STR_PAD_LEFT)] ?? 'Outros',
                $nota['pagamentos']
            )));
        }

        $dados = [
            ':chave' => $chave,
            ':modelo' => (string) ($nota['modelo'] ?? ''),
            ':serie' => (string) ($nota['serie'] ?? ''),
            ':numero' => (string) ($nota['numero'] ?? ''),
            ':emissao' => $nota['data_emissao'] ?? null,
            ':natureza' => (string) ($nota['natureza'] ?? ''),
            ':ecnpj' => Documento::limpar($nota['emitente']['cnpj'] ?? ''),
            ':enome' => (string) ($nota['emitente']['nome'] ?? ''),
            ':euf' => (string) ($nota['emitente']['uf'] ?? ''),
            ':ddoc' => Documento::limpar($nota['destinatario']['doc'] ?? ''),
            ':dnome' => (string) ($nota['destinatario']['nome'] ?? ''),
            ':comprador' => $compradorTipo,
            ':categoria' => $categoria,
            ':vprod' => (float) $nota['valor_produtos'],
            ':vdesc' => (float) ($nota['valor_desconto'] ?? 0),
            ':vfrete' => (float) ($nota['valor_frete'] ?? 0),
            ':voutros' => (float) ($nota['valor_outros'] ?? 0),
            ':vtotal' => (float) $nota['valor_total'],
            ':pag' => $formaPagamento,
            ':prot' => (string) ($nota['protocolo']['numero'] ?? ''),
            ':origem' => $origem,
            ':situacao' => (string) ($nota['situacao'] ?? 'completa'),
            ':obs' => (string) ($nota['observacao'] ?? ''),
            ':importada' => (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s'),
        ];

        $this->pdo->beginTransaction();
        try {
            if ($existente) {
                $id = (int) $existente['id'];
                $sets = [];
                foreach (array_keys($dados) as $param) {
                    $coluna = self::COLUNAS[$param];
                    if (!in_array($coluna, ['chave', 'comprador_tipo', 'categoria'], true)) {
                        $sets[] = "$coluna = $param";
                    }
                }
                $st = $this->pdo->prepare('UPDATE notas_fiscais SET ' . implode(', ', $sets) . ' WHERE id = :id');
                $params = array_diff_key($dados, [':chave' => 1, ':comprador' => 1, ':categoria' => 1]);
                $params[':id'] = $id;
                $st->execute($params);
                $this->pdo->prepare('DELETE FROM notas_fiscais_itens WHERE nota_id = ?')->execute([$id]);
                $status = 'atualizada';
            } else {
                $colunas = implode(', ', array_map(static fn($p) => self::COLUNAS[$p], array_keys($dados)));
                $st = $this->pdo->prepare("INSERT INTO notas_fiscais ($colunas) VALUES (" . implode(', ', array_keys($dados)) . ')');
                $st->execute($dados);
                $id = (int) $this->pdo->lastInsertId();
                $status = 'nova';
            }

            $stItem = $this->pdo->prepare('INSERT INTO notas_fiscais_itens
                (nota_id, n_item, codigo, ean, descricao, ncm, cfop, unidade, quantidade, valor_unitario, valor_total, valor_desconto)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach (array_values($nota['itens'] ?? []) as $i => $it) {
                $stItem->execute([
                    $id, $i + 1, (string) ($it['codigo'] ?? ''), NfeXml::eanValido((string) ($it['ean'] ?? '')),
                    (string) ($it['descricao'] ?? ''), (string) ($it['ncm'] ?? ''), (string) ($it['cfop'] ?? ''),
                    strtoupper((string) ($it['unidade'] ?? 'UN')) ?: 'UN', (float) ($it['quantidade'] ?? 0),
                    (float) ($it['valor_unitario'] ?? 0), (float) ($it['valor_total'] ?? 0), (float) ($it['valor_desconto'] ?? 0),
                ]);
            }

            // Arquivo XML: o original quando existe; senão, gerado no leiaute 4.00.
            $arquivo = $this->gravarXml($id, $nota, $xmlOriginal);
            $this->pdo->prepare('UPDATE notas_fiscais SET xml_arquivo = ? WHERE id = ?')->execute([$arquivo, $id]);

            if ($registrarCompras && ($nota['situacao'] ?? 'completa') === 'completa') {
                $produtos = $this->registrarNoComparador($nota);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $msg = $status === 'nova' ? 'Nota importada com sucesso.' : 'Nota atualizada: o resumo foi substituído pela nota completa.';
        if (isset($produtos)) {
            $msg .= " Produtos: {$produtos['novos']} novo(s) cadastrado(s), {$produtos['existentes']} já existia(m).";
        }
        return ['id' => $id, 'status' => $status, 'mensagem' => $msg, 'produtos' => $produtos ?? null];
    }

    private const COLUNAS = [
        ':chave' => 'chave', ':modelo' => 'modelo', ':serie' => 'serie', ':numero' => 'numero',
        ':emissao' => 'data_emissao', ':natureza' => 'natureza', ':ecnpj' => 'emitente_cnpj',
        ':enome' => 'emitente_nome', ':euf' => 'emitente_uf', ':ddoc' => 'destinatario_doc',
        ':dnome' => 'destinatario_nome', ':comprador' => 'comprador_tipo', ':categoria' => 'categoria',
        ':vprod' => 'valor_produtos', ':vdesc' => 'valor_desconto', ':vfrete' => 'valor_frete',
        ':voutros' => 'valor_outros', ':vtotal' => 'valor_total', ':pag' => 'forma_pagamento',
        ':prot' => 'protocolo', ':origem' => 'origem', ':situacao' => 'situacao', ':obs' => 'observacao',
        ':importada' => 'importada_em',
    ];

    private function gravarXml(int $id, array $nota, ?string $xmlOriginal): ?string
    {
        $ano = !empty($nota['data_emissao']) ? substr((string) $nota['data_emissao'], 0, 4) : date('Y');
        $pasta = $this->pastaXml . DIRECTORY_SEPARATOR . $ano;
        if (!is_dir($pasta) && !mkdir($pasta, 0775, true) && !is_dir($pasta)) {
            return null;
        }
        // As notas têm CPF/CNPJ: só saem pelo nfe_api.php, nunca por link direto.
        $protecao = $this->pastaXml . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($protecao)) {
            @file_put_contents($protecao, "Require all denied\n");
        }

        if ($xmlOriginal === null) {
            if (empty($nota['chave'])) {
                // Nota digitada sem chave: o leiaute exige uma, então montamos uma com os dados da nota.
                $emissao = $nota['data_emissao'] ?? date('Y-m-d');
                $nota['chave'] = ChaveAcesso::montar(
                    ChaveAcesso::cufDaUf((string) ($nota['emitente']['uf'] ?? 'PA')),
                    date('ym', strtotime((string) $emissao)),
                    (string) ($nota['emitente']['cnpj'] ?? ''),
                    (string) ($nota['modelo'] ?: '55'),
                    (int) ($nota['serie'] ?? 1),
                    (int) ($nota['numero'] ?? $id),
                    '1',
                    str_pad((string) $id, 8, '0', STR_PAD_LEFT)
                );
                $nota['info_complementar'] = trim(($nota['info_complementar'] ?? '') . ' Nota lancada sem chave de acesso; chave gerada internamente.');
            }
            $conteudo = NfeXml::gerar($nota);
            $nomeArquivo = $nota['chave'] . '-nfe.xml';
        } else {
            $conteudo = $xmlOriginal;
            $nomeArquivo = ($nota['chave'] ?: 'nota-' . $id) . '-procNFe.xml';
        }

        $caminho = $pasta . DIRECTORY_SEPARATOR . $nomeArquivo;
        if (file_put_contents($caminho, $conteudo, LOCK_EX) === false) {
            return null;
        }
        return 'notas_xml/' . $ano . '/' . $nomeArquivo;
    }

    /**
     * Grava os itens no comparador de preços (tabela compras) com o nome oficial do produto,
     * cadastrando no estoque só os produtos que ainda não existem (CatalogoProdutos).
     * Reimportar a mesma nota não duplica: mesma chave + produto + preço + quantidade = já gravado.
     * @return array{novos:int, existentes:int}
     */
    private function registrarNoComparador(array $nota): array
    {
        $catalogo = new CatalogoProdutos($this->pdo);
        $check = $this->pdo->prepare('SELECT id FROM compras WHERE chave = ? AND produto = ? AND preco = ? AND quantidade = ?');
        $ins = $this->pdo->prepare('INSERT INTO compras (produto, preco, unidade, chave, numero_nota, local, data_importacao, quantidade, data_emissao, codigo_barras)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $agora = (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
        $chave = (string) ($nota['chave'] ?? '');
        $contagem = ['novos' => 0, 'existentes' => 0];

        foreach ($nota['itens'] ?? [] as $it) {
            $descricao = trim((string) ($it['descricao'] ?? ''));
            $preco = (float) ($it['valor_unitario'] ?? 0);
            $qtd = (float) ($it['quantidade'] ?? 0);
            if ($descricao === '' || $preco <= 0) {
                continue;
            }
            $produto = $catalogo->garantir($descricao, (string) ($it['ean'] ?? ''));
            $contagem[$produto['novo'] ? 'novos' : 'existentes']++;

            if ($chave !== '') {
                $check->execute([$chave, $produto['nome'], $preco, $qtd]);
                if ($check->fetch()) {
                    continue;
                }
            }
            $ins->execute([
                $produto['nome'], $preco, strtoupper((string) ($it['unidade'] ?? 'UN')), $chave,
                (string) ($nota['numero'] ?? ''), (string) ($nota['emitente']['nome'] ?? ''), $agora,
                $qtd, $nota['data_emissao'] ?? null,
                CatalogoProdutos::eanDoItem($descricao, (string) ($it['ean'] ?? '')) ?: null,
            ]);
        }
        return $contagem;
    }

    // =====================================================================
    // CONSULTA / EDIÇÃO
    // =====================================================================

    /** Converte a linha do banco de volta para nota canônica (para gerar XML / DANFE). */
    public function notaCanonica(int $id): ?array
    {
        $n = $this->porId($id);
        if (!$n) {
            return null;
        }
        return [
            'chave' => $n['chave'],
            'modelo' => $n['modelo'],
            'serie' => $n['serie'],
            'numero' => $n['numero'],
            'data_emissao' => $n['data_emissao'],
            'natureza' => $n['natureza'],
            'emitente' => ['cnpj' => $n['emitente_cnpj'], 'nome' => $n['emitente_nome'], 'uf' => $n['emitente_uf']],
            'destinatario' => ['doc' => $n['destinatario_doc'], 'nome' => $n['destinatario_nome']],
            'itens' => $this->itens($id),
            'valor_produtos' => $n['valor_produtos'],
            'valor_desconto' => $n['valor_desconto'],
            'valor_frete' => $n['valor_frete'],
            'valor_outros' => $n['valor_outros'],
            'valor_total' => $n['valor_total'],
            'origem' => $n['origem'],
            'protocolo' => $n['protocolo'] ? ['numero' => $n['protocolo'], 'data' => null, 'cstat' => '100', 'motivo' => ''] : null,
        ];
    }

    public function listar(array $f = [], int $limite = 200): array
    {
        [$where, $params] = $this->filtros($f);
        $st = $this->pdo->prepare("SELECT n.*, (SELECT COUNT(*) FROM notas_fiscais_itens i WHERE i.nota_id = n.id) AS qtd_itens
            FROM notas_fiscais n $where ORDER BY n.data_emissao DESC, n.id DESC LIMIT " . (int) $limite);
        $st->execute($params);
        return $st->fetchAll();
    }

    private function filtros(array $f): array
    {
        $w = [];
        $p = [];
        if (!empty($f['ano'])) {
            $w[] = "strftime('%Y', n.data_emissao) = :ano";
            $p[':ano'] = (string) $f['ano'];
        }
        if (!empty($f['mes'])) {
            $w[] = "CAST(strftime('%m', n.data_emissao) AS INTEGER) = :mes";
            $p[':mes'] = (int) $f['mes'];
        }
        if (!empty($f['comprador']) && in_array($f['comprador'], array_keys(self::TIPOS_COMPRADOR), true)) {
            $w[] = 'n.comprador_tipo = :comprador';
            $p[':comprador'] = $f['comprador'];
        }
        if (!empty($f['categoria'])) {
            $w[] = 'n.categoria = :categoria';
            $p[':categoria'] = $f['categoria'];
        }
        if (!empty($f['busca'])) {
            $w[] = '(n.emitente_nome LIKE :busca OR n.chave LIKE :busca OR n.numero LIKE :busca)';
            $p[':busca'] = '%' . $f['busca'] . '%';
        }
        return [$w ? 'WHERE ' . implode(' AND ', $w) : '', $p];
    }

    public function atualizarClassificacao(int $id, ?string $comprador, ?string $categoria): bool
    {
        $sets = [];
        $p = [':id' => $id];
        if (in_array($comprador, array_keys(self::TIPOS_COMPRADOR), true)) {
            $sets[] = 'comprador_tipo = :c';
            $p[':c'] = $comprador;
        }
        if ($categoria !== null && isset(self::CATEGORIAS[$categoria])) {
            $sets[] = 'categoria = :cat';
            $p[':cat'] = $categoria;
        }
        if (!$sets) {
            return false;
        }
        $st = $this->pdo->prepare('UPDATE notas_fiscais SET ' . implode(', ', $sets) . ' WHERE id = :id');
        $st->execute($p);
        return $st->rowCount() > 0;
    }

    /** Reclassifica pelo destinatário: só o CNPJ do MEI permanece como CNPJ; o resto vai para OUTRO. */
    public function reclassificarAutomatico(?int $ano = null): array
    {
        $sql = "SELECT id, chave, emitente_cnpj, emitente_nome, emitente_uf, destinatario_doc, destinatario_nome, comprador_tipo, categoria FROM notas_fiscais";
        $params = [];
        if ($ano) {
            $sql .= " WHERE strftime('%Y', data_emissao) = ?";
            $params[] = (string) $ano;
        }
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $alteradas = 0;
        $vistos = 0;
        $upd = $this->pdo->prepare("UPDATE notas_fiscais SET comprador_tipo = ?,
            categoria = CASE WHEN ? = 'OUTRO' AND categoria IN ('revenda', 'insumo', 'uso_consumo') THEN 'controle' ELSE categoria END
            WHERE id = ?");
        foreach ($st->fetchAll() as $n) {
            $vistos++;
            $detectado = $this->detectarComprador([
                'destinatario' => ['doc' => $n['destinatario_doc'] ?? ''],
            ]) ?? 'OUTRO';
            if ($detectado === $n['comprador_tipo']) {
                continue;
            }
            $upd->execute([$detectado, $detectado, (int) $n['id']]);
            $alteradas += $upd->rowCount();
        }
        return ['ok' => true, 'total' => $vistos, 'alteradas' => $alteradas];
    }

    /** Remove a nota e seus itens. Os preços já lançados no comparador (tabela compras) são mantidos. */
    public function excluir(int $id): bool
    {
        $n = $this->porId($id);
        if (!$n) {
            return false;
        }
        $this->pdo->beginTransaction();
        $this->pdo->prepare('DELETE FROM notas_fiscais_itens WHERE nota_id = ?')->execute([$id]);
        $this->pdo->prepare('DELETE FROM notas_fiscais WHERE id = ?')->execute([$id]);
        $this->pdo->commit();
        if (!empty($n['xml_arquivo'])) {
            $caminho = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $n['xml_arquivo']);
            if (is_file($caminho)) {
                @unlink($caminho);
            }
        }
        return true;
    }

    public function caminhoXml(array $nota): ?string
    {
        if (empty($nota['xml_arquivo'])) {
            return null;
        }
        $caminho = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $nota['xml_arquivo']);
        return is_file($caminho) ? $caminho : null;
    }

    /**
     * Traz as compras antigas (tabela compras, agrupadas por chave) para o controle de notas.
     * Não mexe na tabela compras. Retorna quantas notas foram criadas.
     */
    public function importarHistorico(string $compradorTipo = 'OUTRO'): int
    {
        $compradorTipo = in_array($compradorTipo, array_keys(self::TIPOS_COMPRADOR), true) ? $compradorTipo : 'OUTRO';
        $chaves = $this->pdo->query("SELECT chave, MAX(numero_nota) AS numero, MAX(local) AS local, MIN(data_emissao) AS emissao, MIN(data_importacao) AS importacao
            FROM compras
            WHERE chave IS NOT NULL AND length(chave) = 44
              AND chave NOT IN (SELECT chave FROM notas_fiscais WHERE chave IS NOT NULL)
            GROUP BY chave")->fetchAll();

        $stItens = $this->pdo->prepare('SELECT produto, preco, unidade, quantidade, codigo_barras FROM compras WHERE chave = ? ORDER BY id');
        $criadas = 0;
        foreach ($chaves as $c) {
            $stItens->execute([$c['chave']]);
            $itens = [];
            foreach ($stItens->fetchAll() as $r) {
                $qtd = (float) ($r['quantidade'] ?: 1);
                $itens[] = [
                    'descricao' => $r['produto'], 'unidade' => preg_replace('/VL$/i', '', (string) $r['unidade']) ?: 'UN', 'quantidade' => $qtd,
                    'valor_unitario' => (float) $r['preco'], 'valor_total' => round($qtd * (float) $r['preco'], 2),
                    'ean' => (string) $r['codigo_barras'],
                ];
            }
            try {
                $info = ChaveAcesso::valida($c['chave']) ? ChaveAcesso::decompor($c['chave']) : [];
            } catch (Throwable $e) {
                $info = [];
            }
            $emissao = $c['emissao'] ?: $c['importacao'];
            $this->salvar([
                'chave' => $c['chave'],
                'modelo' => $info['modelo'] ?? '65',
                'serie' => $info['serie'] ?? '',
                'numero' => $c['numero'] ?: ($info['numero'] ?? ''),
                'data_emissao' => $emissao ? date('Y-m-d H:i:s', strtotime($emissao)) : null,
                'emitente' => ['cnpj' => $info['emitente_doc'] ?? '', 'nome' => $c['local'], 'uf' => $info['uf'] ?? 'PA'],
                'destinatario' => ['doc' => ''],
                'itens' => $itens,
                'situacao' => 'completa',
            ], 'historico', $compradorTipo, null, null, false);
            $criadas++;
        }
        return $criadas;
    }

    // =====================================================================
    // DESPESAS / LIMITE MEI
    // =====================================================================

    /**
     * Receita do ano: valor informado manualmente; senão a soma dos Lançamentos MEI
     * (quando o ano tem lançamentos); senão a soma das vendas do PDV.
     */
    public function receitaAnual(int $ano): array
    {
        $manual = $this->config('mei_receita_' . $ano);
        if ($manual !== null && (float) $manual <= 0) {
            $manual = null; // "0" salvo pela tela significa "não informado"
        }
        $lanc = $this->lancamentosMei();
        $lancamentos = $lanc && $lanc->temLancamentosNoAno($ano) ? array_sum($lanc->receitaMensal($ano)) : null;
        $pdv = 0.0;
        try {
            $st = $this->pdo->prepare("SELECT COALESCE(SUM(valor_total), 0) FROM vendas WHERE strftime('%Y', data_venda) = ?");
            $st->execute([(string) $ano]);
            $pdv = (float) $st->fetchColumn();
        } catch (Throwable $e) {
            $pdv = 0.0;
        }
        return [
            'pdv' => $pdv,
            'lancamentos' => $lancamentos,
            'manual' => $manual !== null ? (float) $manual : null,
            'valor' => $manual !== null ? (float) $manual : ($lancamentos ?? $pdv),
            'fonte' => $manual !== null ? 'informada' : ($lancamentos !== null ? 'lancamentos' : 'pdv'),
        ];
    }

    private function lancamentosMei(): ?LancamentosMei
    {
        try {
            require_once __DIR__ . '/LancamentosMei.php';
            return new LancamentosMei($this->pdo);
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Receita por mês: dos Lançamentos MEI quando o ano tem lançamentos, senão das vendas do PDV. */
    public function receitaMensalPdv(int $ano): array
    {
        $lanc = $this->lancamentosMei();
        if ($lanc && $lanc->temLancamentosNoAno($ano)) {
            return $lanc->receitaMensal($ano);
        }
        $meses = array_fill(1, 12, 0.0);
        try {
            $st = $this->pdo->prepare("SELECT CAST(strftime('%m', data_venda) AS INTEGER) AS m, SUM(valor_total) AS v
                FROM vendas WHERE strftime('%Y', data_venda) = ? GROUP BY m");
            $st->execute([(string) $ano]);
            foreach ($st->fetchAll() as $r) {
                $meses[(int) $r['m']] = (float) $r['v'];
            }
        } catch (Throwable $e) {
        }
        return $meses;
    }

    /**
     * Limite proporcional: no ano de abertura o limite é R$ 6.750 por mês de atividade
     * (contando o mês de abertura). Nos demais anos, o limite anual cheio.
     */
    public function limiteDoAno(int $ano): array
    {
        $cfg = $this->configMei();
        $limite = $cfg['limite_anual'];
        $proporcional = false;
        $meses = 12;
        if ($cfg['inicio_atividade'] !== '' && (int) substr($cfg['inicio_atividade'], 0, 4) === $ano) {
            $meses = 12 - (int) substr($cfg['inicio_atividade'], 5, 2) + 1;
            $limite = round($cfg['limite_anual'] / 12 * $meses, 2);
            $proporcional = true;
        }
        return ['valor' => $limite, 'proporcional' => $proporcional, 'meses' => $meses,
            'ano_inicio' => $proporcional];
    }

    public function resumoAnual(int $ano): array
    {
        $p = [':ano' => (string) $ano];

        $totais = ['CNPJ' => 0.0, 'CPF' => 0.0, 'OUTRO' => 0.0];
        $qtd = ['CNPJ' => 0, 'CPF' => 0, 'OUTRO' => 0];
        $st = $this->pdo->prepare("SELECT comprador_tipo, SUM(valor_total) AS total, COUNT(*) AS qtd
            FROM notas_fiscais WHERE strftime('%Y', data_emissao) = :ano GROUP BY comprador_tipo");
        $st->execute($p);
        foreach ($st->fetchAll() as $r) {
            if (!isset($totais[$r['comprador_tipo']])) {
                continue;
            }
            $totais[$r['comprador_tipo']] = (float) $r['total'];
            $qtd[$r['comprador_tipo']] = (int) $r['qtd'];
        }

        $categorias = [];
        foreach (array_keys(self::TIPOS_COMPRADOR) as $tipo) {
            $categorias[$tipo] = [];
        }
        $st = $this->pdo->prepare("SELECT comprador_tipo, categoria, SUM(valor_total) AS total
            FROM notas_fiscais WHERE strftime('%Y', data_emissao) = :ano GROUP BY comprador_tipo, categoria");
        $st->execute($p);
        foreach ($st->fetchAll() as $r) {
            if (!isset($categorias[$r['comprador_tipo']])) {
                continue;
            }
            $categorias[$r['comprador_tipo']][$r['categoria']] = (float) $r['total'];
        }

        $mensal = [];
        for ($m = 1; $m <= 12; $m++) {
            $mensal[$m] = ['CNPJ' => 0.0, 'CPF' => 0.0, 'OUTRO' => 0.0, 'revenda' => 0.0];
        }
        $st = $this->pdo->prepare("SELECT CAST(strftime('%m', data_emissao) AS INTEGER) AS m, comprador_tipo, categoria, SUM(valor_total) AS total
            FROM notas_fiscais WHERE strftime('%Y', data_emissao) = :ano GROUP BY m, comprador_tipo, categoria");
        $st->execute($p);
        foreach ($st->fetchAll() as $r) {
            if (!isset($mensal[(int) $r['m']][$r['comprador_tipo']])) {
                continue;
            }
            $mensal[(int) $r['m']][$r['comprador_tipo']] += (float) $r['total'];
            if ($r['comprador_tipo'] === 'CNPJ' && $r['categoria'] === 'revenda') {
                $mensal[(int) $r['m']]['revenda'] += (float) $r['total'];
            }
        }

        $fornecedores = [];
        $st = $this->pdo->prepare("SELECT emitente_nome, emitente_cnpj, comprador_tipo, COUNT(*) AS qtd, SUM(valor_total) AS total
            FROM notas_fiscais WHERE strftime('%Y', data_emissao) = :ano
            GROUP BY emitente_cnpj, emitente_nome, comprador_tipo ORDER BY total DESC LIMIT 10");
        $st->execute($p);
        $fornecedores = $st->fetchAll();

        $semData = (int) $this->pdo->query('SELECT COUNT(*) FROM notas_fiscais WHERE data_emissao IS NULL')->fetchColumn();

        return [
            'totais' => $totais,
            'qtd' => $qtd,
            'categorias' => $categorias,
            'mensal' => $mensal,
            'fornecedores' => $fornecedores,
            'sem_data' => $semData,
        ];
    }

    public function controlePorDestinatario(int $ano): array
    {
        $st = $this->pdo->prepare("SELECT destinatario_doc, destinatario_nome, comprador_tipo, COUNT(*) AS qtd, SUM(valor_total) AS total
            FROM notas_fiscais WHERE strftime('%Y', data_emissao) = :ano
            GROUP BY destinatario_doc, destinatario_nome, comprador_tipo ORDER BY total DESC");
        $st->execute([':ano' => (string) $ano]);
        return $st->fetchAll();
    }

    public function anosDisponiveis(): array
    {
        $anos = $this->pdo->query("SELECT DISTINCT strftime('%Y', data_emissao) AS a FROM notas_fiscais WHERE data_emissao IS NOT NULL ORDER BY a DESC")
            ->fetchAll(PDO::FETCH_COLUMN);
        $atual = date('Y');
        if (!in_array($atual, $anos, true)) {
            array_unshift($anos, $atual);
        }
        return array_map('intval', $anos);
    }
}
