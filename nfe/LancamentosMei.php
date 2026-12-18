<?php
/**
 * Livro caixa do MEI: entradas (receitas) e saídas, com categorias e regras editáveis,
 * formas de pagamento (cobrança) do PDV, importação do extrato CSV da InfinitePay
 * e dados do Relatório Mensal das Receitas Brutas.
 *
 * Regras de negócio:
 *  - Receita bruta = entradas cuja categoria "conta como receita", pelo valor BRUTO
 *    (antes da taxa da maquininha). A taxa é despesa, não reduz a receita.
 *  - Transferência entre contas próprias, aporte do dono, empréstimo e estorno NÃO são receita.
 *  - Cada lançamento importado tem um hash: reimportar o mesmo extrato não duplica nada.
 *  - Lançamento com categoria escolhida à mão (manual = 1) não é alterado pelo "reaplicar regras".
 */
class LancamentosMei
{
    public const FORMAS = [
        'dinheiro' => 'Dinheiro',
        'pix' => 'Pix',
        'cartao' => 'Cartão',
        'boleto' => 'Boleto',
        'transferencia' => 'Transferência',
        'outro' => 'Outro',
    ];

    public const ATIVIDADES = [
        'comercio' => 'Revenda de mercadorias (comércio)',
        'industria' => 'Produtos industrializados (indústria)',
        'servico' => 'Prestação de serviços',
    ];

    public const TIPOS_FORMA_PAGAMENTO = [
        'dinheiro' => 'Dinheiro',
        'pix' => 'Pix',
        'debito' => 'Cartão de débito',
        'credito' => 'Cartão de crédito',
        'outro' => 'Outro',
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? new PDO('sqlite:' . dirname(__DIR__) . DIRECTORY_SEPARATOR . 'meus_precos.db');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->criarTabelas();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    // =====================================================================
    // ESTRUTURA E DADOS PADRÃO
    // =====================================================================

    private function criarTabelas(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS configuracoes (chave TEXT PRIMARY KEY, valor TEXT)');

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS mei_categorias (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nome TEXT NOT NULL,
            tipo TEXT NOT NULL CHECK (tipo IN ('entrada','saida')),
            conta_receita INTEGER NOT NULL DEFAULT 0,
            atividade TEXT NOT NULL DEFAULT 'comercio',
            descricao TEXT,
            ativa INTEGER NOT NULL DEFAULT 1,
            ordem INTEGER NOT NULL DEFAULT 100,
            UNIQUE(nome, tipo)
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS mei_regras (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            texto TEXT NOT NULL,
            tipo TEXT NOT NULL DEFAULT '' CHECK (tipo IN ('','entrada','saida')),
            categoria_id INTEGER NOT NULL REFERENCES mei_categorias(id),
            prioridade INTEGER NOT NULL DEFAULT 100,
            ativa INTEGER NOT NULL DEFAULT 1
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS mei_lancamentos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            data TEXT NOT NULL,
            hora TEXT,
            tipo TEXT NOT NULL CHECK (tipo IN ('entrada','saida')),
            categoria_id INTEGER REFERENCES mei_categorias(id),
            forma TEXT NOT NULL DEFAULT 'outro',
            descricao TEXT,
            contraparte TEXT,
            valor REAL NOT NULL,
            valor_bruto REAL,
            taxa REAL NOT NULL DEFAULT 0,
            com_nf INTEGER NOT NULL DEFAULT 0,
            origem TEXT NOT NULL DEFAULT 'manual',
            manual INTEGER NOT NULL DEFAULT 0,
            hash TEXT UNIQUE,
            observacao TEXT,
            criado_em DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_mei_lanc_data ON mei_lancamentos(data)');

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS mei_formas_pagamento (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nome TEXT NOT NULL UNIQUE,
            tipo TEXT NOT NULL DEFAULT 'outro',
            taxa_percentual REAL NOT NULL DEFAULT 0,
            prazo_dias INTEGER NOT NULL DEFAULT 0,
            ativa INTEGER NOT NULL DEFAULT 1,
            ordem INTEGER NOT NULL DEFAULT 100
        )");

        // Forma de pagamento nas vendas do PDV
        try {
            $cols = $this->pdo->query('PRAGMA table_info(vendas)')->fetchAll(PDO::FETCH_COLUMN, 1);
            if ($cols && !in_array('forma_pagamento', $cols, true)) {
                $this->pdo->exec('ALTER TABLE vendas ADD COLUMN forma_pagamento TEXT');
            }
        } catch (Throwable $e) {
        }

        if ((int) $this->pdo->query('SELECT COUNT(*) FROM mei_categorias')->fetchColumn() === 0) {
            $this->criarPadroes();
        }
    }

    /** Plano de contas simples para MEI do comércio + regras iniciais + formas de pagamento. */
    private function criarPadroes(): void
    {
        $categorias = [
            // nome, tipo, conta_receita, atividade, ordem, descrição
            ['Venda – Pix', 'entrada', 1, 'comercio', 10, 'Pix recebido de cliente por venda'],
            ['Venda – Cartão (maquininha)', 'entrada', 1, 'comercio', 20, 'Depósitos das vendas no cartão'],
            ['Venda – Dinheiro', 'entrada', 1, 'comercio', 30, 'Fechamento diário do caixa em espécie'],
            ['Venda com nota fiscal', 'entrada', 1, 'comercio', 40, 'Venda com NF emitida (ex.: venda para empresa)'],
            ['Prestação de serviço', 'entrada', 1, 'servico', 50, 'Use só se prestar serviços'],
            ['Aporte / transferência própria', 'entrada', 0, 'comercio', 60, 'Dinheiro do dono ou de outra conta sua: não é receita'],
            ['Empréstimo recebido', 'entrada', 0, 'comercio', 70, 'Não é receita'],
            ['Estorno / devolução recebida', 'entrada', 0, 'comercio', 80, 'Não é receita'],
            ['Entrada a classificar', 'entrada', 0, 'comercio', 99, 'Conferir e reclassificar'],

            ['Compra de mercadorias (fornecedor)', 'saida', 0, 'comercio', 10, 'Mercadoria para revenda'],
            ['DAS-MEI (imposto)', 'saida', 0, 'comercio', 20, 'Guia mensal do MEI'],
            ['Taxas da maquininha / tarifas', 'saida', 0, 'comercio', 30, 'Taxas de cartão, tarifas bancárias'],
            ['Despesas do negócio', 'saida', 0, 'comercio', 40, 'Aluguel, energia, internet, embalagens, transporte'],
            ['Retirada do dono (pró-labore)', 'saida', 0, 'comercio', 50, 'Dinheiro que vai para uso pessoal'],
            ['Transferência entre contas próprias', 'saida', 0, 'comercio', 60, 'Não é despesa'],
            ['Saída a classificar', 'saida', 0, 'comercio', 99, 'Conferir e reclassificar'],
        ];
        $st = $this->pdo->prepare('INSERT OR IGNORE INTO mei_categorias (nome, tipo, conta_receita, atividade, ordem, descricao) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($categorias as [$nome, $tipo, $receita, $atividade, $ordem, $desc]) {
            $st->execute([$nome, $tipo, $receita, $atividade, $ordem, $desc]);
        }

        $cat = fn(string $nome, string $tipo) => $this->categoriaPorNome($nome, $tipo);
        $regras = [];

        // Contas do próprio MEI / titular, a partir das configurações
        $cnpj = preg_replace('/\D/', '', (string) $this->config('mei_cnpj', ''));
        if (strlen($cnpj) >= 8) {
            $raiz = substr($cnpj, 0, 2) . '.' . substr($cnpj, 2, 3) . '.' . substr($cnpj, 5, 3);
            $regras[] = [$raiz, 'saida', $cat('Transferência entre contas próprias', 'saida'), 10];
            $regras[] = [$raiz, 'entrada', $cat('Aporte / transferência própria', 'entrada'), 10];
        }
        $titular = trim((string) $this->config('mei_nome', ''));
        if ($titular !== '') {
            $regras[] = [$titular, 'saida', $cat('Retirada do dono (pró-labore)', 'saida'), 20];
            $regras[] = [$titular, 'entrada', $cat('Aporte / transferência própria', 'entrada'), 20];
        }

        $regras[] = ['RECEITA FEDERAL', 'saida', $cat('DAS-MEI (imposto)', 'saida'), 30];
        $regras[] = ['SIMPLES NACIONAL', 'saida', $cat('DAS-MEI (imposto)', 'saida'), 30];
        $regras[] = ['Depósito de vendas', 'entrada', $cat('Venda – Cartão (maquininha)', 'entrada'), 40];
        $regras[] = ['COMPAR', 'saida', $cat('Compra de mercadorias (fornecedor)', 'saida'), 50];
        $regras[] = ['GOPA', 'saida', $cat('Compra de mercadorias (fornecedor)', 'saida'), 50];
        $regras[] = ['Estorno', 'entrada', $cat('Estorno / devolução recebida', 'entrada'), 60];
        $regras[] = ['Tarifa', 'saida', $cat('Taxas da maquininha / tarifas', 'saida'), 60];
        // Padrões: Pix recebido = venda; saída sem regra = a classificar
        $regras[] = ['Pix', 'entrada', $cat('Venda – Pix', 'entrada'), 900];

        $st = $this->pdo->prepare('INSERT INTO mei_regras (texto, tipo, categoria_id, prioridade) VALUES (?, ?, ?, ?)');
        foreach ($regras as $r) {
            if ($r[2]) {
                $st->execute($r);
            }
        }

        $formas = [
            ['Dinheiro', 'dinheiro', 0, 0, 10],
            ['Pix', 'pix', 0, 0, 20],
            ['Cartão de débito', 'debito', 0, 1, 30],
            ['Cartão de crédito', 'credito', 0, 1, 40],
        ];
        $st = $this->pdo->prepare('INSERT OR IGNORE INTO mei_formas_pagamento (nome, tipo, taxa_percentual, prazo_dias, ordem) VALUES (?, ?, ?, ?, ?)');
        foreach ($formas as $f) {
            $st->execute($f);
        }
    }

    public function config(string $chave, $padrao = null)
    {
        $st = $this->pdo->prepare('SELECT valor FROM configuracoes WHERE chave = ?');
        $st->execute([$chave]);
        $v = $st->fetchColumn();
        return ($v === false || $v === null || $v === '') ? $padrao : $v;
    }

    public function salvarConfig(string $chave, $valor): void
    {
        $this->pdo->prepare('INSERT INTO configuracoes (chave, valor) VALUES (?, ?)
            ON CONFLICT(chave) DO UPDATE SET valor = excluded.valor')->execute([$chave, (string) $valor]);
    }

    // =====================================================================
    // CATEGORIAS, REGRAS E FORMAS DE PAGAMENTO
    // =====================================================================

    public function categorias(bool $somenteAtivas = false): array
    {
        return $this->pdo->query('SELECT * FROM mei_categorias' . ($somenteAtivas ? ' WHERE ativa = 1' : '')
            . " ORDER BY tipo, ordem, nome")->fetchAll();
    }

    public function categoriaPorNome(string $nome, string $tipo): ?int
    {
        $st = $this->pdo->prepare('SELECT id FROM mei_categorias WHERE nome = ? AND tipo = ?');
        $st->execute([$nome, $tipo]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function salvarCategoria(array $d): int
    {
        $nome = trim((string) ($d['nome'] ?? ''));
        $tipo = ($d['tipo'] ?? '') === 'saida' ? 'saida' : 'entrada';
        if ($nome === '') {
            throw new InvalidArgumentException('Informe o nome da categoria.');
        }
        $atividade = array_key_exists($d['atividade'] ?? '', self::ATIVIDADES) ? $d['atividade'] : 'comercio';
        $params = [
            $nome, $tipo,
            $tipo === 'entrada' && !empty($d['conta_receita']) ? 1 : 0,
            $atividade,
            trim((string) ($d['descricao'] ?? '')),
            isset($d['ativa']) ? (int) (bool) $d['ativa'] : 1,
            (int) ($d['ordem'] ?? 100),
        ];
        $id = (int) ($d['id'] ?? 0);
        if ($id > 0) {
            $params[] = $id;
            $this->pdo->prepare('UPDATE mei_categorias SET nome=?, tipo=?, conta_receita=?, atividade=?, descricao=?, ativa=?, ordem=? WHERE id=?')->execute($params);
            return $id;
        }
        $this->pdo->prepare('INSERT INTO mei_categorias (nome, tipo, conta_receita, atividade, descricao, ativa, ordem) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute($params);
        return (int) $this->pdo->lastInsertId();
    }

    public function regras(): array
    {
        return $this->pdo->query('SELECT r.*, c.nome AS categoria_nome, c.tipo AS categoria_tipo
            FROM mei_regras r JOIN mei_categorias c ON c.id = r.categoria_id ORDER BY r.prioridade, r.id')->fetchAll();
    }

    public function salvarRegra(array $d): int
    {
        $texto = trim((string) ($d['texto'] ?? ''));
        $categoria = (int) ($d['categoria_id'] ?? 0);
        if ($texto === '' || $categoria <= 0) {
            throw new InvalidArgumentException('Informe o texto e a categoria da regra.');
        }
        $st = $this->pdo->prepare('SELECT tipo FROM mei_categorias WHERE id = ?');
        $st->execute([$categoria]);
        $tipo = $st->fetchColumn();
        if ($tipo === false) {
            throw new InvalidArgumentException('Categoria não encontrada.');
        }
        $params = [$texto, $tipo, $categoria, (int) ($d['prioridade'] ?? 100), isset($d['ativa']) ? (int) (bool) $d['ativa'] : 1];
        $id = (int) ($d['id'] ?? 0);
        if ($id > 0) {
            $params[] = $id;
            $this->pdo->prepare('UPDATE mei_regras SET texto=?, tipo=?, categoria_id=?, prioridade=?, ativa=? WHERE id=?')->execute($params);
            return $id;
        }
        $this->pdo->prepare('INSERT INTO mei_regras (texto, tipo, categoria_id, prioridade, ativa) VALUES (?, ?, ?, ?, ?)')->execute($params);
        return (int) $this->pdo->lastInsertId();
    }

    public function excluirRegra(int $id): void
    {
        $this->pdo->prepare('DELETE FROM mei_regras WHERE id = ?')->execute([$id]);
    }

    public function formasPagamento(bool $somenteAtivas = false): array
    {
        return $this->pdo->query('SELECT * FROM mei_formas_pagamento' . ($somenteAtivas ? ' WHERE ativa = 1' : '')
            . ' ORDER BY ordem, nome')->fetchAll();
    }

    public function salvarFormaPagamento(array $d): int
    {
        $nome = trim((string) ($d['nome'] ?? ''));
        if ($nome === '') {
            throw new InvalidArgumentException('Informe o nome da forma de pagamento.');
        }
        $tipo = array_key_exists($d['tipo'] ?? '', self::TIPOS_FORMA_PAGAMENTO) ? $d['tipo'] : 'outro';
        $params = [
            $nome, $tipo,
            max(0, min(100, self::numero($d['taxa_percentual'] ?? 0))),
            max(0, (int) ($d['prazo_dias'] ?? 0)),
            isset($d['ativa']) ? (int) (bool) $d['ativa'] : 1,
            (int) ($d['ordem'] ?? 100),
        ];
        $id = (int) ($d['id'] ?? 0);
        if ($id > 0) {
            $params[] = $id;
            $this->pdo->prepare('UPDATE mei_formas_pagamento SET nome=?, tipo=?, taxa_percentual=?, prazo_dias=?, ativa=?, ordem=? WHERE id=?')->execute($params);
            return $id;
        }
        $this->pdo->prepare('INSERT INTO mei_formas_pagamento (nome, tipo, taxa_percentual, prazo_dias, ativa, ordem) VALUES (?, ?, ?, ?, ?, ?)')->execute($params);
        return (int) $this->pdo->lastInsertId();
    }

    /** Primeira regra ativa (menor prioridade) cujo texto aparece no texto do lançamento. */
    public function classificar(string $tipo, string $texto): ?int
    {
        static $cache = null;
        if ($cache === null) {
            $cache = $this->pdo->query('SELECT texto, tipo, categoria_id FROM mei_regras WHERE ativa = 1 ORDER BY prioridade, id')->fetchAll();
        }
        $alvo = self::normalizar($texto);
        foreach ($cache as $r) {
            if ($r['tipo'] !== '' && $r['tipo'] !== $tipo) {
                continue;
            }
            if (str_contains($alvo, self::normalizar($r['texto']))) {
                return (int) $r['categoria_id'];
            }
        }
        return $this->categoriaPorNome($tipo === 'entrada' ? 'Entrada a classificar' : 'Saída a classificar', $tipo);
    }

    /** Reaplica as regras nos lançamentos importados cuja categoria não foi escolhida à mão. */
    public function reaplicarRegras(): int
    {
        $rows = $this->pdo->query("SELECT id, tipo, categoria_id, descricao, contraparte FROM mei_lancamentos WHERE manual = 0")->fetchAll();
        $up = $this->pdo->prepare('UPDATE mei_lancamentos SET categoria_id = ? WHERE id = ?');
        $n = 0;
        $this->pdo->beginTransaction();
        foreach ($rows as $r) {
            $nova = $this->classificar($r['tipo'], $r['descricao'] . ' ' . $r['contraparte']);
            if ($nova !== null && $nova !== (int) $r['categoria_id']) {
                $up->execute([$nova, $r['id']]);
                $n++;
            }
        }
        $this->pdo->commit();
        return $n;
    }

    // =====================================================================
    // LANÇAMENTOS
    // =====================================================================

    public function salvarLancamento(array $d): int
    {
        $data = (string) ($d['data'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
            throw new InvalidArgumentException('Data inválida.');
        }
        $tipo = ($d['tipo'] ?? '') === 'saida' ? 'saida' : 'entrada';
        $valor = round(abs(self::numero($d['valor'] ?? 0)), 2);
        if ($valor <= 0) {
            throw new InvalidArgumentException('Informe um valor maior que zero.');
        }
        $categoria = (int) ($d['categoria_id'] ?? 0);
        $st = $this->pdo->prepare('SELECT tipo FROM mei_categorias WHERE id = ?');
        $st->execute([$categoria]);
        if ($st->fetchColumn() !== $tipo) {
            throw new InvalidArgumentException('Escolha uma categoria de ' . ($tipo === 'entrada' ? 'entrada' : 'saída') . '.');
        }
        $taxa = round(abs(self::numero($d['taxa'] ?? 0)), 2);
        $bruto = isset($d['valor_bruto']) && $d['valor_bruto'] !== '' ? round(abs(self::numero($d['valor_bruto'])), 2) : null;
        if ($bruto === null && $taxa > 0) {
            $bruto = round($valor + $taxa, 2);
        }
        $forma = array_key_exists($d['forma'] ?? '', self::FORMAS) ? $d['forma'] : 'outro';
        $hora = preg_match('/^\d{2}:\d{2}(:\d{2})?$/', (string) ($d['hora'] ?? '')) ? $d['hora'] : null;

        $params = [
            $data, $hora, $tipo, $categoria, $forma,
            trim((string) ($d['descricao'] ?? '')), trim((string) ($d['contraparte'] ?? '')),
            $valor, $bruto, $taxa, !empty($d['com_nf']) ? 1 : 0,
            trim((string) ($d['observacao'] ?? '')),
        ];
        $id = (int) ($d['id'] ?? 0);
        if ($id > 0) {
            $params[] = $id;
            $this->pdo->prepare('UPDATE mei_lancamentos SET data=?, hora=?, tipo=?, categoria_id=?, forma=?, descricao=?, contraparte=?,
                valor=?, valor_bruto=?, taxa=?, com_nf=?, observacao=?, manual=1 WHERE id=?')->execute($params);
            return $id;
        }
        $params[] = in_array($d['origem'] ?? '', ['manual', 'caixa'], true) ? $d['origem'] : 'manual';
        $this->pdo->prepare('INSERT INTO mei_lancamentos (data, hora, tipo, categoria_id, forma, descricao, contraparte,
            valor, valor_bruto, taxa, com_nf, observacao, origem, manual) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)')->execute($params);
        return (int) $this->pdo->lastInsertId();
    }

    public function excluirLancamento(int $id): void
    {
        $this->pdo->prepare('DELETE FROM mei_lancamentos WHERE id = ?')->execute([$id]);
    }

    public function lancamento(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM mei_lancamentos WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public function lancamentosDoMes(string $mes, array $filtro = []): array
    {
        $sql = "SELECT l.*, c.nome AS categoria_nome, c.conta_receita
            FROM mei_lancamentos l LEFT JOIN mei_categorias c ON c.id = l.categoria_id
            WHERE substr(l.data, 1, 7) = :mes";
        $p = [':mes' => $mes];
        if (!empty($filtro['tipo'])) {
            $sql .= ' AND l.tipo = :tipo';
            $p[':tipo'] = $filtro['tipo'];
        }
        if (!empty($filtro['categoria_id'])) {
            $sql .= ' AND l.categoria_id = :cat';
            $p[':cat'] = (int) $filtro['categoria_id'];
        }
        if (!empty($filtro['busca'])) {
            $sql .= ' AND (l.descricao LIKE :b OR l.contraparte LIKE :b)';
            $p[':b'] = '%' . $filtro['busca'] . '%';
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY l.data DESC, l.hora DESC, l.id DESC');
        $st->execute($p);
        return $st->fetchAll();
    }

    /** Totais do mês: receita bruta, por forma, por categoria, saldo e pendências. */
    public function resumoMes(string $mes): array
    {
        $st = $this->pdo->prepare("SELECT l.tipo, l.forma, l.categoria_id, c.nome AS categoria, c.conta_receita, c.atividade,
                l.com_nf, COUNT(*) AS qtd, SUM(l.valor) AS valor, SUM(COALESCE(l.valor_bruto, l.valor)) AS bruto, SUM(l.taxa) AS taxa
            FROM mei_lancamentos l LEFT JOIN mei_categorias c ON c.id = l.categoria_id
            WHERE substr(l.data, 1, 7) = ?
            GROUP BY l.tipo, l.forma, l.categoria_id, l.com_nf");
        $st->execute([$mes]);

        $r = [
            'receita_bruta' => 0.0, 'entradas' => 0.0, 'saidas' => 0.0, 'taxas' => 0.0, 'nao_receita' => 0.0,
            'por_forma' => [], 'categorias' => ['entrada' => [], 'saida' => []], 'a_classificar' => 0,
            'relatorio' => [],
        ];
        foreach (array_keys(self::ATIVIDADES) as $a) {
            $r['relatorio'][$a] = ['sem_nf' => 0.0, 'com_nf' => 0.0];
        }
        foreach ($st->fetchAll() as $l) {
            $valor = (float) $l['valor'];
            $bruto = (float) $l['bruto'];
            $cat = $l['categoria'] ?? 'Sem categoria';
            if (str_contains($cat, 'a classificar') || $l['categoria_id'] === null) {
                $r['a_classificar'] += (int) $l['qtd'];
            }
            $r['categorias'][$l['tipo']][$cat] = ($r['categorias'][$l['tipo']][$cat] ?? 0) + ($l['tipo'] === 'entrada' ? $bruto : $valor);
            $r['taxas'] += (float) $l['taxa'];
            if ($l['tipo'] === 'entrada') {
                $r['entradas'] += $valor;
                if ((int) $l['conta_receita'] === 1) {
                    $r['receita_bruta'] += $bruto;
                    $r['por_forma'][$l['forma']] = ($r['por_forma'][$l['forma']] ?? 0) + $bruto;
                    $ativ = $l['atividade'] ?: 'comercio';
                    $r['relatorio'][$ativ][(int) $l['com_nf'] ? 'com_nf' : 'sem_nf'] += $bruto;
                } else {
                    $r['nao_receita'] += $valor;
                }
            } else {
                $r['saidas'] += $valor;
            }
        }
        arsort($r['categorias']['entrada']);
        arsort($r['categorias']['saida']);
        arsort($r['por_forma']);
        $r['saldo'] = $r['entradas'] - $r['saidas'];
        return $r;
    }

    /** Receita bruta por mês do ano (1..12) e se o ano tem algum lançamento. */
    public function receitaMensal(int $ano): array
    {
        $meses = array_fill(1, 12, 0.0);
        $st = $this->pdo->prepare("SELECT CAST(substr(l.data, 6, 2) AS INTEGER) AS m, SUM(COALESCE(l.valor_bruto, l.valor)) AS v
            FROM mei_lancamentos l JOIN mei_categorias c ON c.id = l.categoria_id
            WHERE substr(l.data, 1, 4) = ? AND l.tipo = 'entrada' AND c.conta_receita = 1 GROUP BY m");
        $st->execute([(string) $ano]);
        foreach ($st->fetchAll() as $row) {
            $meses[(int) $row['m']] = round((float) $row['v'], 2);
        }
        return $meses;
    }

    public function temLancamentosNoAno(int $ano): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM mei_lancamentos WHERE substr(data, 1, 4) = ? LIMIT 1');
        $st->execute([(string) $ano]);
        return (bool) $st->fetchColumn();
    }

    public function mesesDisponiveis(): array
    {
        $meses = $this->pdo->query("SELECT DISTINCT substr(data, 1, 7) FROM mei_lancamentos ORDER BY 1 DESC")->fetchAll(PDO::FETCH_COLUMN);
        $atual = date('Y-m');
        if (!in_array($atual, $meses, true)) {
            array_unshift($meses, $atual);
        }
        return $meses;
    }

    /** Vendas do PDV no dia, por forma de pagamento (para conferir o fechamento de caixa). */
    public function vendasPdvDoDia(string $data): array
    {
        try {
            $st = $this->pdo->prepare("SELECT COALESCE(NULLIF(forma_pagamento, ''), 'Não informada') AS forma, SUM(valor_total) AS total
                FROM vendas WHERE date(data_venda, 'localtime') = ? GROUP BY 1 ORDER BY 2 DESC");
            $st->execute([$data]);
            return array_map(fn($r) => ['forma' => $r['forma'], 'total' => round((float) $r['total'], 2)], $st->fetchAll());
        } catch (Throwable $e) {
            return [];
        }
    }

    /** Lançamento de dinheiro já registrado para o dia (fechamento de caixa). */
    public function caixaDoDia(string $data): ?array
    {
        $st = $this->pdo->prepare("SELECT * FROM mei_lancamentos WHERE data = ? AND origem = 'caixa' ORDER BY id DESC LIMIT 1");
        $st->execute([$data]);
        return $st->fetch() ?: null;
    }

    // =====================================================================
    // IMPORTAÇÃO DO EXTRATO CSV (InfinitePay)
    // =====================================================================

    /**
     * Colunas esperadas: Data, Hora, Tipo de transação, Nome, Detalhe, Valor ("+R$ 23,97").
     * Taxa média do cartão (%) opcional: estima o valor bruto dos depósitos de vendas.
     */
    public function importarCsvInfinitePay(string $arquivo, float $taxaCartaoPct = 0.0): array
    {
        $conteudo = file_get_contents($arquivo);
        if ($conteudo === false || trim($conteudo) === '') {
            throw new RuntimeException('Arquivo vazio.');
        }
        $conteudo = preg_replace('/^\xEF\xBB\xBF/', '', $conteudo);
        if (!mb_check_encoding($conteudo, 'UTF-8')) {
            $conteudo = mb_convert_encoding($conteudo, 'UTF-8', 'Windows-1252');
        }
        $linhas = preg_split('/\r\n|\n|\r/', trim($conteudo));
        $sep = substr_count($linhas[0], ';') > substr_count($linhas[0], ',') ? ';' : ',';
        $cab = array_map(fn($c) => self::normalizar($c), str_getcsv(array_shift($linhas), $sep, '"', ''));

        $idx = fn(array $nomes) => array_values(array_filter(array_map(fn($n) => array_search($n, $cab, true), $nomes), fn($i) => $i !== false))[0] ?? null;
        $col = [
            'data' => $idx(['data']),
            'hora' => $idx(['hora']),
            'tipo' => $idx(['tipo de transacao', 'tipo']),
            'nome' => $idx(['nome', 'descricao']),
            'detalhe' => $idx(['detalhe', 'detalhes']),
            'valor' => $idx(['valor']),
        ];
        if ($col['data'] === null || $col['valor'] === null) {
            throw new RuntimeException('CSV não reconhecido: faltam as colunas "Data" e "Valor".');
        }

        $res = ['lidas' => 0, 'importadas' => 0, 'duplicadas' => 0, 'ignoradas' => 0, 'a_classificar' => 0, 'periodo' => [null, null]];
        $ocorrencias = [];
        $ins = $this->pdo->prepare('INSERT OR IGNORE INTO mei_lancamentos (data, hora, tipo, categoria_id, forma, descricao, contraparte,
            valor, valor_bruto, taxa, origem, hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'infinitepay\', ?)');
        $catClassificar = [
            'entrada' => $this->categoriaPorNome('Entrada a classificar', 'entrada'),
            'saida' => $this->categoriaPorNome('Saída a classificar', 'saida'),
        ];

        $this->pdo->beginTransaction();
        try {
            foreach ($linhas as $linha) {
                if (trim($linha) === '') {
                    continue;
                }
                $c = str_getcsv($linha, $sep, '"', '');
                $res['lidas']++;
                $data = self::data($c[$col['data']] ?? '');
                $valorTxt = (string) ($c[$col['valor']] ?? '');
                $valor = self::numero($valorTxt);
                if ($data === null || $valor == 0.0) {
                    $res['ignoradas']++;
                    continue;
                }
                $hora = $col['hora'] !== null ? trim((string) ($c[$col['hora']] ?? '')) : '';
                $tipoTx = $col['tipo'] !== null ? trim((string) ($c[$col['tipo']] ?? '')) : '';
                $nome = $col['nome'] !== null ? trim((string) ($c[$col['nome']] ?? '')) : '';
                $detalhe = $col['detalhe'] !== null ? trim((string) ($c[$col['detalhe']] ?? '')) : '';

                $tipo = (str_contains($valorTxt, '-') || $valor < 0) ? 'saida' : 'entrada';
                $valor = round(abs($valor), 2);

                // Linhas idênticas podem existir (ex.: dois depósitos iguais no mesmo segundo): conta a ocorrência
                $chave = implode('|', [$data, $hora, $tipoTx, $nome, $detalhe, $valor, $tipo]);
                $ocorrencias[$chave] = ($ocorrencias[$chave] ?? 0) + 1;
                $hash = sha1('infinitepay|' . $chave . '|' . $ocorrencias[$chave]);

                $contraparte = preg_replace('/^Pix\s+/iu', '', $nome);
                $descricao = trim($tipoTx . ' · ' . $detalhe, ' ·');
                $forma = self::formaDoTexto($tipoTx . ' ' . $detalhe . ' ' . $nome);

                $bruto = null;
                $taxa = 0.0;
                if ($tipo === 'entrada' && $forma === 'cartao' && $taxaCartaoPct > 0 && $taxaCartaoPct < 100) {
                    $bruto = round($valor / (1 - $taxaCartaoPct / 100), 2);
                    $taxa = round($bruto - $valor, 2);
                }

                $categoria = $this->classificar($tipo, $tipoTx . ' ' . $nome . ' ' . $detalhe);
                $ins->execute([$data, $hora ?: null, $tipo, $categoria, $forma, $descricao, $contraparte, $valor, $bruto, $taxa, $hash]);
                if ($ins->rowCount() > 0) {
                    $res['importadas']++;
                    if ($categoria === $catClassificar[$tipo]) {
                        $res['a_classificar']++;
                    }
                    $res['periodo'][0] = min($res['periodo'][0] ?? $data, $data);
                    $res['periodo'][1] = max($res['periodo'][1] ?? $data, $data);
                } else {
                    $res['duplicadas']++;
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $res;
    }

    // =====================================================================
    // AUXILIARES
    // =====================================================================

    /** "+R$ 1.031,47" -> 1031.47 ; "-R$ 87,05" -> -87.05 ; "12.5" -> 12.5 */
    public static function numero($v): float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        $s = trim((string) $v);
        $neg = str_contains($s, '-');
        $s = preg_replace('/[^\d.,]/', '', $s) ?? '';
        if (str_contains($s, ',')) {
            $s = str_replace(['.', ','], ['', '.'], $s);
        } elseif (substr_count($s, '.') > 1) {
            $s = str_replace('.', '', $s);
        }
        $n = (float) $s;
        return $neg ? -$n : $n;
    }

    private static function data(string $v): ?string
    {
        $v = trim($v);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m)) {
            return "$m[1]-$m[2]-$m[3]";
        }
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', $v, $m)) {
            return "$m[3]-$m[2]-$m[1]";
        }
        return null;
    }

    private static function formaDoTexto(string $t): string
    {
        $t = self::normalizar($t);
        return match (true) {
            str_contains($t, 'deposito de vendas'), str_contains($t, 'cartao'), str_contains($t, 'maquininha') => 'cartao',
            str_contains($t, 'pix') => 'pix',
            str_contains($t, 'boleto') => 'boleto',
            str_contains($t, 'ted'), str_contains($t, 'transferencia') => 'transferencia',
            default => 'outro',
        };
    }

    public static function normalizar(string $s): string
    {
        // Tabela fixa: o iconv//TRANSLIT do Windows gera "dep'osito" em vez de "deposito".
        $s = strtr(mb_strtolower(trim($s), 'UTF-8'), [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'ê' => 'e', 'è' => 'e', 'ë' => 'e',
            'í' => 'i', 'î' => 'i', 'ì' => 'i', 'ï' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ò' => 'o', 'ö' => 'o',
            'ú' => 'u', 'û' => 'u', 'ù' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
        ]);
        return preg_replace('/\s+/', ' ', $s);
    }
}
