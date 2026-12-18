<?php
/**
 * Cadastro de produtos (tabela estoque_produtos): ÚNICO lugar que decide se um produto
 * vindo de uma nota já existe ou precisa ser criado.
 *
 * Todo o sistema liga compras, estoque e vendas pelo NOME do produto. Por isso a regra é:
 * cada produto tem um nome oficial, e toda compra é gravada com esse nome.
 *
 * O código de barras (EAN/GTIN) é a identidade do produto: é ÚNICO no cadastro
 * (índice único idx_produtos_ean_unico) e é a primeira coisa comparada.
 *
 * Como um item da nota é reconhecido (nesta ordem):
 *   1. Mesmo código de barras válido.
 *   2. Nome exatamente igual a um produto cadastrado.
 *   3. Mesmo "nome normalizado": sem acentos, sem pontuação, sem o EAN colado no fim.
 *      Ex.: "REFRIG.MICOS COLA 2,5LT. 7896245705700" = "REFRIG.MICOS COLA 2 5LT".
 *      Não vale se os dois tiverem códigos de barras diferentes: aí são produtos diferentes.
 *   4. Nome antigo de um produto que foi juntado a outro (tabela produtos_nomes_alternativos).
 * Se nada bater, o produto é criado com o nome limpo (sem o EAN no fim) e o EAN no campo próprio.
 */
class CatalogoProdutos
{
    private PDO $pdo;
    private bool $preparado = false;
    private bool $eanUnico = false;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // =====================================================================
    // Regras de texto
    // =====================================================================

    /** GTIN-8/12/13/14 com dígito verificador correto. Códigos internos de balança (prefixo 2) não identificam produto. */
    public static function eanValido(?string $codigo): string
    {
        $c = preg_replace('/\D/', '', (string) $codigo) ?? '';
        if (!in_array(strlen($c), [8, 12, 13, 14], true)) {
            return '';
        }
        if (strlen($c) === 13 && $c[0] === '2') {
            return ''; // pesáveis / uso interno da loja: o código muda com o peso ou preço
        }
        $soma = 0;
        $digitos = strrev(substr($c, 0, -1));
        for ($i = 0, $n = strlen($digitos); $i < $n; $i++) {
            $soma += (int) $digitos[$i] * ($i % 2 === 0 ? 3 : 1);
        }
        return ((10 - $soma % 10) % 10) === (int) substr($c, -1) ? $c : '';
    }

    /** EAN informado ou, se não houver, o que vem colado no fim do nome ("... 1KG. 7898023760017"). */
    public static function eanDoItem(string $descricao, ?string $ean = null): string
    {
        $ean = self::eanValido($ean);
        if ($ean === '' && preg_match('/(\d{8,14})\s*$/', trim($descricao), $m)) {
            $ean = self::eanValido($m[1]);
        }
        return $ean;
    }

    /** Nome para exibir/cadastrar: sem o código numérico no fim e sem espaços sobrando. */
    public static function nomeLimpo(string $descricao): string
    {
        $nome = preg_replace('/[\s.]*\d{8,14}\s*$/', '', trim($descricao)) ?? $descricao;
        $nome = preg_replace('/\s+/', ' ', rtrim($nome, " .-")) ?? $nome;
        return mb_strtoupper(trim($nome) ?: trim($descricao), 'UTF-8');
    }

    /** Chave de comparação: maiúsculas, sem acento, sem pontuação, sem código no fim. */
    public static function normalizar(string $descricao): string
    {
        $s = mb_strtoupper(self::nomeLimpo($descricao), 'UTF-8');
        $s = strtr($s, [
            'Á' => 'A', 'À' => 'A', 'Ã' => 'A', 'Â' => 'A', 'Ä' => 'A', 'É' => 'E', 'Ê' => 'E', 'È' => 'E',
            'Í' => 'I', 'Ì' => 'I', 'Ó' => 'O', 'Õ' => 'O', 'Ô' => 'O', 'Ò' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ç' => 'C',
        ]);
        $s = preg_replace('/[^A-Z0-9]+/', ' ', $s) ?? $s;
        return trim($s);
    }

    // =====================================================================
    // Banco
    // =====================================================================

    /**
     * Garante a estrutura e completa dados antigos (roda rápido depois da primeira vez):
     *  - coluna nome_normalizado (+ índice) preenchida;
     *  - codigo_barras preenchido a partir do EAN colado no nome, quando nenhum outro produto já usa esse EAN.
     */
    public function preparar(): void
    {
        if ($this->preparado) {
            return;
        }
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS estoque_produtos (
            id INTEGER PRIMARY KEY AUTOINCREMENT, nome_produto TEXT NOT NULL UNIQUE,
            preco_venda REAL DEFAULT 0.00, quantidade INTEGER DEFAULT 0, validade TEXT, codigo_barras TEXT)');
        $colunas = array_column($this->pdo->query('PRAGMA table_info(estoque_produtos)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['codigo_barras', 'validade', 'nome_normalizado'] as $col) {
            if (!in_array($col, $colunas, true)) {
                $this->pdo->exec("ALTER TABLE estoque_produtos ADD COLUMN $col TEXT");
            }
        }
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_produtos_normalizado ON estoque_produtos(nome_normalizado)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_produtos_ean ON estoque_produtos(codigo_barras)');
        $this->pdo->exec("UPDATE estoque_produtos SET codigo_barras = NULL WHERE codigo_barras IS NOT NULL AND trim(codigo_barras) = ''");

        $pendentes = $this->pdo->query("SELECT id, nome_produto, codigo_barras FROM estoque_produtos WHERE nome_normalizado IS NULL OR nome_normalizado = ''")
            ->fetchAll(PDO::FETCH_ASSOC);
        if ($pendentes) {
            $usado = $this->pdo->prepare("SELECT 1 FROM estoque_produtos WHERE codigo_barras = ? AND id <> ? LIMIT 1");
            $upd = $this->pdo->prepare('UPDATE estoque_produtos SET nome_normalizado = ?, codigo_barras = ? WHERE id = ?');
            $propria = !$this->pdo->inTransaction(); // pode ser chamado dentro da transação de quem importa
            if ($propria) {
                $this->pdo->beginTransaction();
            }
            foreach ($pendentes as $p) {
                $ean = (string) $p['codigo_barras'];
                if ($ean === '' && ($achado = self::eanDoItem($p['nome_produto'])) !== '') {
                    $usado->execute([$achado, $p['id']]);
                    $ean = $usado->fetchColumn() ? '' : $achado;
                }
                $upd->execute([self::normalizar($p['nome_produto']), $ean !== '' ? $ean : null, $p['id']]);
            }
            if ($propria) {
                $this->pdo->commit();
            }
        }
        // Nomes antigos de produtos que foram juntados: a próxima nota com esse nome cai no produto certo.
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS produtos_nomes_alternativos (
            nome_normalizado TEXT PRIMARY KEY, produto_id INTEGER NOT NULL, criado_em TEXT DEFAULT CURRENT_TIMESTAMP)');
        $this->garantirEanUnico();
        $this->preparado = true;
    }

    /**
     * Cria o índice que impede dois produtos com o mesmo código de barras.
     * Enquanto houver códigos repetidos (ver tela Produtos duplicados) ele não pode ser criado.
     */
    public function garantirEanUnico(): bool
    {
        try {
            $this->pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_produtos_ean_unico ON estoque_produtos(codigo_barras) WHERE codigo_barras IS NOT NULL');
            $this->eanUnico = true;
        } catch (PDOException $e) {
            $this->eanUnico = false;
        }
        return $this->eanUnico;
    }

    public function eanUnicoAtivo(): bool
    {
        $this->preparar();
        return $this->eanUnico;
    }

    /**
     * Devolve o produto do cadastro para um item de nota, criando-o só se ainda não existir.
     * @return array{id:int, nome:string, novo:bool, como:string}  como: ean | nome | normalizado | nome_antigo | criado
     */
    public function garantir(string $descricao, ?string $ean = null): array
    {
        $this->preparar();
        $descricao = trim($descricao);
        $ean = self::eanDoItem($descricao, $ean);
        $norm = self::normalizar($descricao);

        $buscas = [
            'ean' => ['SELECT id, nome_produto, codigo_barras FROM estoque_produtos WHERE codigo_barras = ? ORDER BY id', $ean],
            'nome' => ['SELECT id, nome_produto, codigo_barras FROM estoque_produtos WHERE nome_produto = ?', $descricao],
            'normalizado' => ['SELECT id, nome_produto, codigo_barras FROM estoque_produtos WHERE nome_normalizado = ? ORDER BY id', $norm],
            'nome_antigo' => ['SELECT p.id, p.nome_produto, p.codigo_barras FROM produtos_nomes_alternativos a
                JOIN estoque_produtos p ON p.id = a.produto_id WHERE a.nome_normalizado = ?', $norm],
        ];
        foreach ($buscas as $como => [$sql, $valor]) {
            if ($valor === '') {
                continue;
            }
            $st = $this->pdo->prepare($sql);
            $st->execute([$valor]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $eanDele = self::eanValido($p['codigo_barras'] ?? '');
                if ($como !== 'ean' && $como !== 'nome' && $ean !== '' && $eanDele !== '' && $eanDele !== $ean) {
                    continue; // nome parecido, mas outro código de barras: é outro produto
                }
                // Já existe: no máximo completa o código de barras que faltava
                // (nenhum outro produto tem esse código, senão a 1ª busca já o teria achado).
                if ($ean !== '' && empty($p['codigo_barras'])) {
                    $this->pdo->prepare('UPDATE estoque_produtos SET codigo_barras = ? WHERE id = ?')->execute([$ean, $p['id']]);
                }
                return ['id' => (int) $p['id'], 'nome' => $p['nome_produto'], 'novo' => false, 'como' => $como];
            }
        }

        $nome = self::nomeLimpo($descricao);
        if ($this->idPorNome($nome) !== null) {
            $nome = $descricao; // o nome limpo já é de outro produto (com outro código de barras)
        }
        $st = $this->pdo->prepare('INSERT INTO estoque_produtos (nome_produto, codigo_barras, nome_normalizado) VALUES (?, ?, ?)');
        $st->execute([$nome, $ean !== '' ? $ean : null, $norm]);
        return ['id' => (int) $this->pdo->lastInsertId(), 'nome' => $nome, 'novo' => true, 'como' => 'criado'];
    }

    /**
     * Para compras gravadas por fora deste fluxo: cadastra os produtos que faltam e passa a
     * compra para o nome oficial do produto. Devolve quantos produtos foram criados.
     */
    public function sincronizarDeCompras(): int
    {
        $this->preparar();
        $soltos = $this->pdo->query("SELECT produto, MAX(codigo_barras) AS ean FROM compras
            WHERE produto IS NOT NULL AND produto <> '' AND produto NOT IN (SELECT nome_produto FROM estoque_produtos)
            GROUP BY produto")->fetchAll(PDO::FETCH_ASSOC);
        $criados = 0;
        $renomear = $this->pdo->prepare('UPDATE compras SET produto = ? WHERE produto = ?');
        foreach ($soltos as $s) {
            $p = $this->garantir($s['produto'], $s['ean']);
            $criados += $p['novo'] ? 1 : 0;
            if ($p['nome'] !== $s['produto']) {
                $renomear->execute([$p['nome'], $s['produto']]);
            }
        }
        return $criados;
    }

    // =====================================================================
    // Produtos duplicados
    // =====================================================================

    /**
     * Grupos de produtos que parecem ser o mesmo. Liga dois produtos quando:
     *  - têm o mesmo código de barras; ou
     *  - têm o mesmo nome normalizado; ou
     *  - têm nomes semelhantes (ver comparar()): mesma medida e as palavras casam, aceitando
     *    abreviações ("ACUC TRIT ESP ITAMARATI 1KG" ~ "ACUCAR TRIT.ITAMARATI 1KG").
     * Produtos com códigos de barras válidos e diferentes nunca são ligados.
     * Cada produto traz estoque, preço e compras/vendas; 'sugerir_juntar' diz se vem marcado na tela.
     */
    public function possiveisDuplicados(): array
    {
        $this->preparar();
        $produtos = $this->pdo->query("SELECT p.id, p.nome_produto, p.codigo_barras, p.preco_venda, p.nome_normalizado,
                COALESCE((SELECT SUM(quantidade) FROM estoque_lotes l WHERE l.nome_produto = p.nome_produto), 0) AS estoque,
                (SELECT COUNT(*) FROM compras c WHERE c.produto = p.nome_produto) AS compras,
                (SELECT COUNT(*) FROM vendas v WHERE v.nome_produto = p.nome_produto) AS vendas,
                (SELECT MAX(data_emissao) FROM compras c WHERE c.produto = p.nome_produto) AS ultima_compra
            FROM estoque_produtos p ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC);
        $porId = [];
        foreach ($produtos as $p) {
            $p['assinatura'] = self::assinatura($p['nome_produto']);
            $porId[(int) $p['id']] = $p;
        }

        // União de conjuntos: cada ligação junta dois grupos.
        $pai = array_combine(array_keys($porId), array_keys($porId));
        $achar = function (int $id) use (&$pai, &$achar): int {
            return $pai[$id] === $id ? $id : ($pai[$id] = $achar($pai[$id]));
        };
        $ligar = function (int $a, int $b) use (&$pai, $achar, $porId): void {
            $ea = self::eanValido($porId[$a]['codigo_barras'] ?? '');
            $eb = self::eanValido($porId[$b]['codigo_barras'] ?? '');
            if ($ea !== '' && $eb !== '' && $ea !== $eb) {
                return; // códigos de barras diferentes: produtos diferentes
            }
            $pai[$achar($a)] = $achar($b);
        };

        // 1) mesmo código de barras / mesmo nome normalizado
        $chaves = [];
        foreach ($porId as $id => $p) {
            foreach (['ean:' . $p['codigo_barras'] => !empty($p['codigo_barras']), 'nome:' . $p['nome_normalizado'] => $p['nome_normalizado'] !== ''] as $k => $vale) {
                if ($vale) {
                    $chaves[$k][] = $id;
                }
            }
        }
        foreach ($chaves as $k => $ids) {
            for ($i = 1, $n = count($ids); $i < $n; $i++) {
                if (str_starts_with($k, 'ean:')) {
                    $pai[$achar($ids[$i])] = $achar($ids[0]);
                } else {
                    $ligar($ids[$i], $ids[0]);
                }
            }
        }

        // 2) nomes semelhantes: só compara produtos com a mesma medida (rápido e evita 1KG x 5KG)
        $blocos = [];
        foreach ($porId as $id => $p) {
            if ($p['assinatura']['medida'] !== '' && count($p['assinatura']['palavras']) >= 2) {
                $blocos[$p['assinatura']['medida']][] = $id;
            }
        }
        foreach ($blocos as $ids) {
            for ($i = 0, $n = count($ids); $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    if (self::comparar($porId[$ids[$i]]['assinatura'], $porId[$ids[$j]]['assinatura']) !== null) {
                        $ligar($ids[$i], $ids[$j]);
                    }
                }
            }
        }

        $grupos = [];
        foreach ($porId as $id => $p) {
            $grupos[$achar($id)][] = $p;
        }

        $saida = [];
        foreach ($grupos as $lista) {
            if (count($lista) < 2) {
                continue;
            }
            usort($lista, fn($a, $b) => self::melhorParaManter($a, $b));
            $fica = $lista[0];
            $eans = array_values(array_unique(array_filter(array_column($lista, 'codigo_barras'))));
            $temEan = $temNome = false;
            foreach ($lista as $i => &$p) {
                $p['sugerir_juntar'] = false;
                $p['diferencas'] = [];
                if ($i === 0) {
                    continue;
                }
                if (!empty($p['codigo_barras']) && $p['codigo_barras'] === $fica['codigo_barras']) {
                    $p['sugerir_juntar'] = $temEan = true;
                } elseif ($p['nome_normalizado'] === $fica['nome_normalizado']) {
                    $p['sugerir_juntar'] = $temNome = true;
                } elseif ($c = self::comparar($p['assinatura'], $fica['assinatura'])) {
                    $p['diferencas'] = $c['extras'];
                    $p['sugerir_juntar'] = $c['forte'];
                }
                $conflita = !empty($fica['codigo_barras']) && !empty($p['codigo_barras']) && $p['codigo_barras'] !== $fica['codigo_barras'];
                $p['sugerir_juntar'] = $p['sugerir_juntar'] && !$conflita;
                unset($p['assinatura']);
            }
            unset($p, $lista[0]['assinatura']);
            $saida[] = [
                'chave' => implode('-', array_column($lista, 'id')),
                'motivo' => $temEan ? 'Mesmo código de barras ' . $fica['codigo_barras'] : ($temNome ? 'Nome igual' : 'Nome semelhante'),
                'eans_diferentes' => count($eans) > 1,
                'nome_sugerido' => self::nomeLimpo($fica['nome_produto']),
                'produtos' => $lista,
            ];
        }
        usort($saida, fn($a, $b) => strcmp($a['produtos'][0]['nome_produto'], $b['produtos'][0]['nome_produto']));
        return $saida;
    }

    // ---------------------------------------------------------------------
    // Semelhança de nomes
    // ---------------------------------------------------------------------

    /** Palavras que não ajudam a identificar o produto. */
    private const PALAVRAS_VAZIAS = ['DE', 'DA', 'DO', 'DAS', 'DOS', 'C', 'COM', 'E', 'EM', 'P', 'PARA', 'A', 'O'];
    /** Palavras a mais que não mudam o produto (se a diferença for só delas, já vem marcado para juntar). */
    private const PALAVRAS_NEUTRAS = ['ESP', 'ESPEC', 'ESPECIAL', 'TIPO', 'TP', 'T1', 'UN', 'UND', 'UNID', 'PCT', 'PC', 'PAC',
        'EMB', 'NOVO', 'NOVA', 'PROMO', 'PROMOCAO', 'TRAD', 'TRADICIONAL', 'ORIGINAL', 'ORIG', 'SC', 'PT', 'FD', 'CX', 'BAG', 'REF',
        'TP1', 'PET', 'LIQ', 'LIQUIDO', 'MINE', 'MINERAL'];

    /**
     * Medida + palavras do nome. A medida vira um texto padronizado: "1KG" e "1000G" = "G1000";
     * "2,5LT" e "2 5LT" = "ML2500"; quantidade de unidades ("C/12", "12UN") = "Q12".
     * @return array{medida:string, palavras:list<string>}
     */
    public static function assinatura(string $nome): array
    {
        $s = mb_strtoupper(self::nomeLimpo($nome), 'UTF-8');
        $medidas = [];
        $s = preg_replace_callback('/(?<![A-Z0-9])(\d+(?:[.,\s]\d{1,3})?)\s*(KGS?|GRS?|GRAMAS|G|MLS?|LTS?|LITROS?|L)(?![A-Z])/u', function ($m) use (&$medidas) {
            $v = (float) str_replace([',', ' '], '.', $m[1]);
            $u = $m[2];
            if ($u[0] === 'K') {
                $medidas[] = 'G' . round($v * 1000);
            } elseif ($u[0] === 'G') {
                $medidas[] = 'G' . round($v);
            } elseif ($u[0] === 'M') {
                $medidas[] = 'ML' . round($v);
            } else {
                $medidas[] = 'ML' . round($v * 1000);
            }
            return ' ';
        }, $s) ?? $s;
        $s = preg_replace_callback('/(?:\bC\/\s*(\d+)|(?<![A-Z0-9])(\d+)\s*(?:UN|UND|UNID|UNIDADES)\b|\b(\d+)\s*X(?=\s|\d|$))/u', function ($m) use (&$medidas) {
            $medidas[] = 'Q' . (int) ($m[1] ?: ($m[2] ?? '') ?: ($m[3] ?? ''));
            return ' ';
        }, $s) ?? $s;
        sort($medidas);
        $palavras = array_values(array_filter(
            explode(' ', self::normalizar($s)),
            fn($w) => $w !== '' && !in_array($w, self::PALAVRAS_VAZIAS, true)
        ));
        return ['medida' => implode('+', $medidas), 'palavras' => $palavras];
    }

    /**
     * Compara duas assinaturas. Devolve null se não forem o mesmo produto; senão
     * ['extras' => palavras que só um dos nomes tem, 'forte' => true se as extras forem neutras].
     * Regras: mesma medida; toda palavra do nome mais curto casa com uma do mais longo
     * (igual, abreviação no começo "ACUC"~"ACUCAR", ou abreviação por letras "LTE"~"LEITE");
     * no máximo 1 palavra a mais.
     */
    public static function comparar(array $a, array $b): ?array
    {
        if ($a['medida'] !== $b['medida']) {
            return null;
        }
        [$curto, $longo] = count($a['palavras']) <= count($b['palavras']) ? [$a['palavras'], $b['palavras']] : [$b['palavras'], $a['palavras']];
        if (count($curto) < 2 || count($longo) - count($curto) > 1) {
            return null;
        }
        $livres = $longo;
        foreach ([true, false] as $soExato) { // primeiro casa as palavras iguais, depois as abreviações
            foreach ($curto as $k => $w) {
                if ($w === null) {
                    continue;
                }
                foreach ($livres as $i => $l) {
                    if ($soExato ? $w === $l : self::palavraCasa($w, $l)) {
                        unset($livres[$i]);
                        $curto[$k] = null;
                        break;
                    }
                }
            }
        }
        if (array_filter($curto, fn($w) => $w !== null)) {
            return null; // sobrou palavra sem par: são produtos diferentes
        }
        $extras = array_values($livres);
        return ['extras' => $extras, 'forte' => !array_diff($extras, self::PALAVRAS_NEUTRAS)];
    }

    private static function palavraCasa(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        [$c, $l] = strlen($a) <= strlen($b) ? [$a, $b] : [$b, $a];
        if (strlen($c) < 3 || ctype_digit($c) || ctype_digit($l) || $c[0] !== $l[0]) {
            return false;
        }
        if (str_starts_with($l, $c)) {
            return true; // ACUC ~ ACUCAR, TRIT ~ TRITURADO
        }
        // Abreviação por letras na mesma ordem: LTE ~ LEITE, CHOC ~ CHOCOLATE, BSC ~ BISCOITO
        if (strlen($l) > strlen($c) * 3) {
            return false;
        }
        $pos = 0;
        foreach (str_split($c) as $ch) {
            $pos = strpos($l, $ch, $pos);
            if ($pos === false) {
                return false;
            }
            $pos++;
        }
        return true;
    }

    /** Ordem de sugestão: quem tem código de barras, mais compras/vendas, e o id mais antigo. */
    private static function melhorParaManter(array $a, array $b): int
    {
        return [empty($b['codigo_barras']) ? 0 : 1, $b['compras'] + $b['vendas'], -$b['id']]
            <=> [empty($a['codigo_barras']) ? 0 : 1, $a['compras'] + $a['vendas'], -$a['id']];
    }

    /**
     * Junta produtos duplicados em um só, numa transação:
     *  - soma o estoque dos outros no produto que fica;
     *  - passa compras e vendas dos outros para o nome que fica;
     *  - completa código de barras e preço de venda que faltarem;
     *  - apaga os outros do cadastro;
     *  - opcionalmente renomeia o que ficou (ex.: tirar o código de barras do nome).
     * @param int[] $juntarIds
     * @return array{nome:string, juntados:int, compras:int, vendas:int, estoque:float}
     */
    public function juntar(int $manterId, array $juntarIds, ?string $novoNome = null): array
    {
        $this->preparar();
        $manter = $this->porId($manterId);
        if (!$manter) {
            throw new InvalidArgumentException("Produto #$manterId não encontrado.");
        }
        $juntarIds = array_values(array_unique(array_filter(array_map('intval', $juntarIds), fn($id) => $id !== $manterId)));
        $outros = array_values(array_filter(array_map(fn($id) => $this->porId($id), $juntarIds)));
        $novoNome = $novoNome !== null ? mb_strtoupper(preg_replace('/\s+/', ' ', trim($novoNome)) ?? '', 'UTF-8') : '';

        $eanManter = $manter['codigo_barras'];
        $eans = array_unique(array_filter(array_column(array_merge([$manter], $outros), 'codigo_barras')));
        if (count($eans) > 1) {
            throw new InvalidArgumentException('Os produtos escolhidos têm códigos de barras diferentes (' . implode(', ', $eans) . '). Produtos com códigos diferentes não são o mesmo produto: desmarque os que não forem iguais.');
        }

        $propria = !$this->pdo->inTransaction();
        if ($propria) {
            $this->pdo->beginTransaction();
        }
        try {
            $total = ['compras' => 0, 'vendas' => 0];
            $ean = $eanManter;
            $preco = (float) $manter['preco_venda'];
            foreach ($outros as $o) {
                $movidos = $this->moverNome($o['nome_produto'], $manter['nome_produto']);
                $total['compras'] += $movidos['compras'];
                $total['vendas'] += $movidos['vendas'];
                $ean = $ean ?: $o['codigo_barras'];
                $preco = $preco > 0 ? $preco : (float) $o['preco_venda'];
                $this->lembrarNome($o['nome_produto'], $manterId);
                $this->pdo->prepare('UPDATE produtos_nomes_alternativos SET produto_id = ? WHERE produto_id = ?')->execute([$manterId, $o['id']]);
                $this->pdo->prepare('DELETE FROM estoque_produtos WHERE id = ?')->execute([$o['id']]);
            }
            $this->pdo->prepare('UPDATE estoque_produtos SET codigo_barras = ?, preco_venda = ? WHERE id = ?')
                ->execute([$ean ?: null, $preco, $manterId]);

            $nome = $manter['nome_produto'];
            if ($novoNome !== '' && $novoNome !== $nome) {
                if ($this->idPorNome($novoNome) !== null) {
                    throw new InvalidArgumentException("Já existe outro produto chamado \"$novoNome\".");
                }
                $this->pdo->prepare('UPDATE estoque_produtos SET nome_produto = ?, nome_normalizado = ? WHERE id = ?')
                    ->execute([$novoNome, self::normalizar($novoNome), $manterId]);
                $this->moverNome($nome, $novoNome);
                $this->lembrarNome($nome, $manterId);
                $nome = $novoNome;
            }
            if ($propria) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($propria) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $this->garantirEanUnico();

        $estoque = $this->pdo->prepare('SELECT COALESCE(SUM(quantidade), 0) FROM estoque_lotes WHERE nome_produto = ?');
        $estoque->execute([$nome]);
        return ['nome' => $nome, 'juntados' => count($outros), 'estoque' => (float) $estoque->fetchColumn()] + $total;
    }

    /**
     * Regra "um código de barras = um produto": junta todos os cadastros que têm o mesmo EAN,
     * seja na coluna codigo_barras ou escrito no nome (ex.: "AGUA X 1,5LT. 7898913408180").
     * Fica o cadastro com código de barras, mais compras/vendas e mais antigo; os outros são
     * apagados depois de passarem estoque, compras e vendas para ele. O nome perde o EAN colado.
     * Com $simular = true só devolve o que seria feito.
     * @return array<int, array{ean:string, manter:array, juntar:array, nome:string, erro?:string}>
     */
    public function juntarPorCodigoBarras(bool $simular = false): array
    {
        $this->preparar();
        $produtos = $this->pdo->query("SELECT p.id, p.nome_produto, p.codigo_barras,
                (SELECT COUNT(*) FROM compras c WHERE c.produto = p.nome_produto) AS compras,
                (SELECT COUNT(*) FROM vendas v WHERE v.nome_produto = p.nome_produto) AS vendas
            FROM estoque_produtos p ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC);

        $porEan = [];
        foreach ($produtos as $p) {
            $ean = self::eanValido($p['codigo_barras'] ?? '') ?: self::eanDoItem($p['nome_produto']);
            if ($ean === '' && !empty($p['codigo_barras'])) {
                $ean = trim((string) $p['codigo_barras']); // código interno (não EAN): também é único
            }
            if ($ean !== '') {
                $porEan[$ean][] = $p + ['compras' => 0, 'vendas' => 0];
            }
        }

        $resultado = [];
        foreach ($porEan as $ean => $grupo) {
            if (count($grupo) < 2) {
                continue;
            }
            usort($grupo, [self::class, 'melhorParaManter']);
            $manter = array_shift($grupo);
            $nome = self::nomeLimpo($manter['nome_produto']);
            $item = ['ean' => (string) $ean, 'manter' => $manter, 'juntar' => $grupo, 'nome' => $nome];
            if (!$simular) {
                $this->pdo->beginTransaction();
                try {
                    // EAN do grupo vai para a coluna de quem fica (juntar exige um só código)
                    $this->pdo->prepare('UPDATE estoque_produtos SET codigo_barras = NULL WHERE id IN ('
                        . implode(',', array_map('intval', array_column($grupo, 'id'))) . ')')->execute();
                    $this->pdo->prepare('UPDATE estoque_produtos SET codigo_barras = ? WHERE id = ?')->execute([(string) $ean, $manter['id']]);
                    $nomeFinal = $this->idPorNome($nome) !== null && $nome !== $manter['nome_produto'] ? null : $nome;
                    $r = $this->juntar((int) $manter['id'], array_column($grupo, 'id'), $nomeFinal);
                    $item['nome'] = $r['nome'];
                    $this->pdo->commit();
                } catch (Throwable $e) {
                    $this->pdo->rollBack();
                    $item['erro'] = $e->getMessage();
                }
            }
            $resultado[] = $item;
        }
        if (!$simular) {
            $this->garantirEanUnico();
        }
        return $resultado;
    }

    /** Passa estoque, compras e vendas de um nome para outro (o estoque é somado). */
    private function moverNome(string $de, string $para): array
    {
        $this->pdo->prepare("INSERT INTO estoque_lotes (nome_produto, validade, quantidade)
            SELECT ?, validade, quantidade FROM estoque_lotes WHERE nome_produto = ?
            ON CONFLICT(nome_produto, validade) DO UPDATE SET quantidade = quantidade + excluded.quantidade")->execute([$para, $de]);
        $this->pdo->prepare('DELETE FROM estoque_lotes WHERE nome_produto = ?')->execute([$de]);
        $c = $this->pdo->prepare('UPDATE compras SET produto = ? WHERE produto = ?');
        $c->execute([$para, $de]);
        $v = $this->pdo->prepare('UPDATE vendas SET nome_produto = ? WHERE nome_produto = ?');
        $v->execute([$para, $de]);
        return ['compras' => $c->rowCount(), 'vendas' => $v->rowCount()];
    }

    private function lembrarNome(string $nome, int $produtoId): void
    {
        $this->pdo->prepare('INSERT OR REPLACE INTO produtos_nomes_alternativos (nome_normalizado, produto_id) VALUES (?, ?)')
            ->execute([self::normalizar($nome), $produtoId]);
    }

    private function porId(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM estoque_produtos WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function idPorNome(string $nome): ?int
    {
        $st = $this->pdo->prepare('SELECT id FROM estoque_produtos WHERE nome_produto = ?');
        $st->execute([$nome]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    }
}
