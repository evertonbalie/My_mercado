# API REST do My_mercado (Laravel)

API JSON para o app Android (e qualquer outro cliente) consultar e alterar os dados do My_mercado: produtos e estoque por lote, histórico de compras (NFC-e), pesquisa de preços, vendas, caixa e fila de notas enviadas pelo app.

Todos os exemplos deste documento são **respostas reais**, capturadas com a API rodando sobre uma cópia do `meus_precos.db`. As listas foram cortadas em 2 itens.

- Especificação OpenAPI (Swagger): [openapi.yaml](openapi.yaml)
- Requisições prontas para o VS Code (extensão REST Client): [requests.http](requests.http)

## Como acessar esta documentação

| Onde | Endereço |
|---|---|
| Navegador, no PC | `http://localhost/My_mercado/laravel-api/public/docs` |
| Swagger interativo (testa os endpoints no navegador) | `http://localhost/My_mercado/laravel-api/public/docs/swagger` |
| Outro computador ou celular na mesma rede | troque `localhost` pelo IP do PC (ex.: `http://192.168.0.10/...`) |
| VS Code | abra `laravel-api/docs/API.md` e tecle `Ctrl+Shift+V` |

As páginas `/docs` não pedem token. Para escondê-las, defina `API_DOCS=false` no `.env`. O Swagger carrega a interface pela internet (CDN unpkg).

> No Swagger, clique em **Authorize** e cole um token criado no painel `/admin` para usar o **Try it out**. As chamadas POST, PATCH e DELETE alteram o banco real.

Este arquivo é gerado. Para atualizá-lo depois de mudar a API, edite `docs/gerador/modelo.md` e rode, dentro de `laravel-api/`:

```bash
php docs/gerador/gerar.php
```

O gerador chama cada endpoint sobre uma cópia do banco, insere as respostas reais e confere se todos os testes da suíte estão documentados.

## Sumário

1. [Como acessar esta documentação](#como-acessar-esta-documentação)
1. [Como rodar](#como-rodar)
1. [Painel de administração e tokens](#painel-de-administração-e-tokens)
2. [Padrões da API](#padrões-da-api)
3. [Endpoints](#endpoints)
4. [Testes](#testes)
5. [Integração com Android](#integração-com-android)
6. [Observações sobre os dados](#observações-sobre-os-dados)

## Como rodar

A API fica em `laravel-api/` e usa o mesmo banco `meus_precos.db` das telas antigas (`../meus_precos.db`).

**Pelo Apache do Laragon** (o modo usado pelo app):

```
http://localhost/My_mercado/laravel-api/public/api/v1/health
```

**Pelo servidor embutido do Laravel** (para desenvolvimento):

```bash
cd laravel-api
php artisan serve --host=0.0.0.0 --port=8000
# http://localhost:8000/api/v1/health
```

### Configuração (`laravel-api/.env`)

| Variável | Para que serve |
|---|---|
| `MERCADO_DB_PATH` | Caminho do banco do mercado. Vazio = `../meus_precos.db`. |
| `MERCADO_DB_BUSY_TIMEOUT` | Milissegundos de espera quando o banco está bloqueado pelas telas antigas (padrão 5000). |
| `DB_DATABASE` | Banco do próprio Laravel (administradores, tokens, sessões, auditoria). Padrão `database/database.sqlite`. |
| `API_RATE_LIMIT` | Requisições por minuto permitidas a cada token (padrão 120). Acima disso a API responde 429. |
| `SANCTUM_TOKEN_PREFIX` | Prefixo dos tokens (`mmk_`). Ajuda scanners de segredo a achar um token vazado. |
| `API_KEYS` | Chaves fixas com acesso total, separadas por vírgula. Só para testes automatizados: deixe vazio em produção. |
| `API_DEBUG` | `true` mostra a mensagem real nos erros 500. Deixe `false` fora do ambiente local. |
| `APP_TIMEZONE` | Fuso das datas (padrão `America/Sao_Paulo`). |
| `API_DOCS` | `false` desativa as páginas `/docs` (padrão `true`). |

O `.env` não vai para o Git. Os tokens não ficam no `.env`: são criados no painel (veja a próxima seção).

> Depois de mudar o `.env`, rode `php artisan config:clear`.

## Painel de administração e tokens

**Endereço:** `http://localhost/My_mercado/laravel-api/public/admin`

O painel mostra o estado do banco, cria e revoga tokens e registra cada ação. Antes do primeiro acesso, crie um administrador dentro de `laravel-api/`:

```bash
php artisan admin:criar seu@email.com --nome="Seu Nome"
```

O comando pede a senha duas vezes (mínimo 10 caracteres, com letras e números). Rodar de novo com o mesmo e-mail redefine a senha.

**No painel você pode:**

- **Criar token:** dê um nome (ex.: "Celular do caixa"), escolha as permissões e a validade (30, 90, 180 dias, 1 ano ou sem expiração). O token aparece **uma única vez**: copie e guarde no app.
- **Rotacionar:** gera um token novo com o mesmo nome, permissões e duração, e invalida o antigo na hora.
- **Revogar:** o token para de funcionar imediatamente (ex.: celular perdido).
- **Remover expirados:** limpa da lista os tokens vencidos.
- **Auditoria:** login, falhas de login, criação, rotação e revogação, com data e IP.

**Permissões:**

| Permissão | Libera |
|---|---|
| `leitura` | `GET` (consultar) |
| `escrita` | `POST`, `PATCH`, `DELETE` (alterar) |

Um app que consulta e altera precisa das duas. Dê só `leitura` a quem apenas consulta.

**Segurança aplicada:**

- O banco guarda só o hash SHA-256 do token. Nem o painel consegue mostrá-lo de novo.
- Um token por aparelho ou integração, com validade. Assim dá para revogar um sem afetar os outros.
- Limite de requisições por minuto contado por token (`API_RATE_LIMIT`).
- Login do painel bloqueado por 60 segundos após 5 tentativas erradas; sessão criptografada e renovada no login; proteção CSRF nos formulários.
- O último uso de cada token aparece na lista, o que ajuda a achar tokens abandonados.

## Padrões da API

**URL base:** `http://<servidor>/My_mercado/laravel-api/public/api/v1`

**Autenticação:** header `Authorization: Bearer <token>`, com um token criado no painel. O header `X-API-Key: <token>` também é aceito. Só `GET /v1/health` é público.

- `GET` exige a permissão `leitura`; `POST`, `PATCH` e `DELETE` exigem `escrita`.
- Token expirado ou revogado responde 401.
- Cada token tem um limite de requisições por minuto (padrão 120). As respostas trazem `X-RateLimit-Limit` e `X-RateLimit-Remaining`.

**Sucesso:**

```json
{ "data": [ ... ], "meta": { "page": 1, "per_page": 50, "total": 815, "total_pages": 17 } }
```

**Erro:** sempre com o status HTTP correspondente.

```json
{ "error": { "code": "validacao", "message": "Dados inválidos.", "details": { "quantidade": "Deve ser maior que 0." } } }
```

| Status | `code` | Quando |
|---|---|---|
| 400 | `requisicao_invalida` | JSON malformado, id não numérico |
| 401 | `nao_autorizado` | Sem token, token inválido, revogado ou expirado |
| 403 | `sem_permissao` | Token sem a permissão exigida (ex.: só `leitura` tentando alterar) |
| 404 | `nao_encontrado` | Recurso ou rota inexistente |
| 405 | `metodo_nao_permitido` | Método HTTP não suportado na rota |
| 409 | `conflito` | Código de barras de outro produto, estorno de caixa fechado |
| 422 | `validacao` | Campo inválido. O `details` traz a mensagem de cada campo. |
| 429 | `muitas_requisicoes` | Limite por minuto do token excedido. O header `Retry-After` diz quantos segundos esperar. |
| 500 | `erro_interno` | Erro inesperado (registrado em `storage/logs/laravel.log`) |

- **Tipos:** preços e quantidades saem como número (`2.5`, `7.0`), nunca como texto.
- **Datas:** data e hora em ISO 8601 com fuso (`2026-09-09T19:01:10-03:00`). Datas simples (validade, filtros) em `AAAA-MM-DD`.
- **Paginação:** `?page=1&per_page=50`. Máximo de 200 por página (1000 no relatório).
- **Corpo:** POST e PATCH aceitam JSON (recomendado) ou formulário `x-www-form-urlencoded`.
- **Booleanos na query:** `1`/`0`, `true`/`false` ou `sim`/`nao`.
- **CORS:** liberado para qualquer origem em `/api/*` (só importa para clientes de navegador; o app Android não usa CORS).

**Testes:** `rota inexistente → 404` · `método errado → 405` · `OPTIONS (preflight CORS) → 204 com headers` · `configurações (token Telegram) não expostas`

### Exemplos de erro

#### 401 — sem token

**Requisição**

```http
GET /api/v1/produtos
```

```bash
curl "$B/produtos"
```

**Resposta `401 Unauthorized`**

```json
{
    "error": {
        "code": "nao_autorizado",
        "message": "Token ausente, inválido, revogado ou expirado."
    }
}
```

#### 403 — token sem permissão

**Requisição**

```http
PATCH /api/v1/produtos/4
Authorization: Bearer <token-só-de-leitura>
Content-Type: application/json

{
    "preco_venda": 3.99
}
```

```bash
curl -X PATCH -H "Authorization: Bearer $T_LEITURA" -H "Content-Type: application/json" \
     -d '{"preco_venda":3.99}' "$B/produtos/4"
```

**Resposta `403 `**

```json
{
    "error": {
        "code": "sem_permissao",
        "message": "Este token não tem a permissão 'escrita'."
    }
}
```

#### 400 — id não numérico

**Requisição**

```http
GET /api/v1/produtos/abc
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/produtos/abc"
```

**Resposta `400 Bad Request`**

```json
{
    "error": {
        "code": "requisicao_invalida",
        "message": "Parâmetro 'id' deve ser um inteiro positivo."
    }
}
```

#### 404 — recurso inexistente

**Requisição**

```http
GET /api/v1/produtos/999999
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/produtos/999999"
```

**Resposta `404 Not Found`**

```json
{
    "error": {
        "code": "nao_encontrado",
        "message": "Produto #999999 não encontrado."
    }
}
```

#### 405 — método não suportado

**Requisição**

```http
PUT /api/v1/produtos
Authorization: Bearer <seu-token>
Content-Type: application/json

{
    "x": 1
}
```

```bash
curl -X PUT -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     -d '{"x":1}' "$B/produtos"
```

**Resposta `405 Method Not Allowed`**

```json
{
    "error": {
        "code": "metodo_nao_permitido",
        "message": "Método não permitido. Use: GET, HEAD."
    }
}
```

#### 409 — conflito

**Requisição**

```http
PATCH /api/v1/produtos/9
Authorization: Bearer <seu-token>
Content-Type: application/json

{
    "codigo_barras": "7896007540600"
}
```

```bash
curl -X PATCH -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     -d '{"codigo_barras":"7896007540600"}' "$B/produtos/9"
```

**Resposta `409 Conflict`**

```json
{
    "error": {
        "code": "conflito",
        "message": "Código de barras 7896007540600 já pertence ao produto #69 (ABS INTIMUS TRIP PROT 8X1 SECA CA)."
    }
}
```

#### 422 — validação com detalhe por campo

**Requisição**

```http
POST /api/v1/vendas
Authorization: Bearer <seu-token>
Content-Type: application/json

{
    "itens": [
        {
            "produto_id": 999999,
            "quantidade": 1
        },
        {
            "produto_id": 4,
            "quantidade": 0
        }
    ]
}
```

```bash
curl -X POST -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     -d '{"itens":[{"produto_id":999999,"quantidade":1},{"produto_id":4,"quantidade":0}]}' "$B/vendas"
```

**Resposta `422 Unprocessable Entity`**

```json
{
    "error": {
        "code": "validacao",
        "message": "Dados inválidos.",
        "details": {
            "itens[0].produto_id": "Produto não encontrado.",
            "itens[1].quantidade": "Deve ser maior que 0."
        }
    }
}
```

#### 429 — limite por minuto excedido

```http
HTTP/1.1 429 Too Many Requests
Retry-After: 37
X-RateLimit-Limit: 120
X-RateLimit-Remaining: 0
```

```json
{ "error": { "code": "muitas_requisicoes", "message": "Limite de requisições excedido. Tente novamente em 37 segundos." } }
```

## Endpoints

Nos comandos `curl`, defina antes:

```bash
T="seu-token"          # criado no painel /admin
T_LEITURA="token-so-leitura"   # usado só no exemplo de 403
B="http://localhost/My_mercado/laravel-api/public/api/v1"
```

> No PowerShell, use `curl.exe` (o `curl` do PowerShell é um alias de `Invoke-WebRequest`).

| Método | Rota | Descrição |
|---|---|---|
| GET | [`/v1/health`](#get-v1health) | Status da API e do banco (público) |
| GET | [`/v1/produtos`](#get-v1produtos) | Lista e busca produtos |
| GET | [`/v1/produtos/{id}`](#get-v1produtosid) | Detalhe com lotes e última compra |
| GET | [`/v1/produtos/codigo/{ean}`](#get-v1produtoscodigoean) | Busca pelo código de barras |
| PATCH | [`/v1/produtos/{id}`](#patch-v1produtosid) | Altera preço de venda e/ou código de barras |
| GET | [`/v1/produtos/{id}/lotes`](#get-v1produtosidlotes) | Lotes do produto |
| POST | [`/v1/produtos/{id}/movimentacoes`](#post-v1produtosidmovimentacoes) | Entrada, saída (FIFO) ou ajuste de estoque |
| GET | [`/v1/estoque/vencendo`](#get-v1estoquevencendo) | Lotes vencidos ou que vencem em até N dias |
| GET | [`/v1/compras`](#get-v1compras) | Histórico de compras com filtros |
| GET | [`/v1/compras/{id}`](#get-v1comprasid) | Item comprado |
| GET | [`/v1/notas/{chave}`](#get-v1notaschave) | NFC-e importada, com itens e total |
| POST | [`/v1/notas`](#post-v1notas) | Recebe chave/QR Code de nota enviada pelo app |
| GET | [`/v1/notas/recebidas`](#get-v1notasrecebidas) | Fila de chaves recebidas |
| GET | [`/v1/notas/recebidas/{id}`](#get-v1notasrecebidasid) | Detalhe de uma chave recebida |
| PATCH | [`/v1/notas/recebidas/{id}`](#patch-v1notasrecebidasid) | Atualiza o status da fila |
| GET | [`/v1/precos/estatisticas`](#get-v1precosestatisticas) | Preço mínimo, médio e máximo |
| GET | [`/v1/precos/historico`](#get-v1precoshistorico) | Série de preços para gráfico |
| GET | [`/v1/precos/melhores`](#get-v1precosmelhores) | Menores preços pagos |
| GET | [`/v1/vendas`](#get-v1vendas) | Vendas do dia |
| POST | [`/v1/vendas`](#post-v1vendas) | Registra venda e baixa o estoque |
| GET | [`/v1/vendas/{id}`](#get-v1vendasid) | Detalhe da venda |
| DELETE | [`/v1/vendas/{id}`](#delete-v1vendasid) | Estorno da venda |
| GET | [`/v1/caixa/resumo`](#get-v1caixaresumo) | Totais do dia agrupados por produto |
| POST | [`/v1/caixa/fechamento`](#post-v1caixafechamento) | Fecha o caixa do dia |
| GET | [`/v1/relatorios/produtos`](#get-v1relatoriosprodutos) | Venda x custo, margem e valor do estoque |

---

### Sistema

#### GET /v1/health

Verifica se a API e o banco estão no ar. **Não exige token.** Use no app para testar a conexão antes de pedir o token ao usuário.

**Testes:** `GET /health é público e responde 200` · `Content-Type JSON UTF-8` · `horário no fuso de Brasília (-03:00)`

**Requisição**

```http
GET /api/v1/health
```

```bash
curl "$B/health"
```

**Resposta `200 OK`**

```json
{
    "data": {
        "status": "ok",
        "versao": "v1",
        "banco": "ok",
        "hora_servidor": "2026-12-03T12:17:47-03:00"
    }
}
```

---

### Produtos

#### GET /v1/produtos

Lista produtos com o estoque total somado dos lotes, em ordem alfabética.

| Parâmetro | Tipo | Descrição |
|---|---|---|
| `busca` | texto (até 100) | Trecho do nome ou código de barras exato |
| `codigo_barras` | 8 a 14 dígitos | Filtra pelo código de barras |
| `com_estoque` | booleano | `1` = só produtos com estoque > 0 |
| `page`, `per_page` | inteiro | Paginação (máx. 200) |

**Testes:** `lista paginada com meta` · `tipos: id int, preço e estoque float` · `filtro busca + com_estoque` · `per_page acima do máximo → 422` · `booleano inválido → 422` · `injeção SQL na busca não retorna nada` · `sem API key → 401` · `API key errada → 401` · `Authorization: Bearer aceito`

**Requisição**

```http
GET /api/v1/produtos?busca=arroz&com_estoque=1&per_page=2
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/produtos?busca=arroz&com_estoque=1&per_page=2"
```

**Resposta `200 OK`**

```json
{
    "data": [
        {
            "id": 279,
            "nome_produto": "ARROZ BCO ACOSTUMADO T1 1KG",
            "codigo_barras": null,
            "preco_venda": 5.0,
            "estoque_total": 2.0
        },
        {
            "id": 79,
            "nome_produto": "ARROZ BCO BENTO T1 1KG",
            "codigo_barras": null,
            "preco_venda": 4.0,
            "estoque_total": 1.0
        }
    ],
    "meta": {
        "page": 1,
        "per_page": 2,
        "total": 6,
        "total_pages": 3
    }
}
```

#### GET /v1/produtos/{id}

Detalhe do produto com os lotes que têm saldo e a última compra registrada.

**Testes:** `detalhe com lotes e última compra` · `produto inexistente → 404` · `id não numérico → 400`

**Requisição**

```http
GET /api/v1/produtos/4
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/produtos/4"
```

**Resposta `200 OK`**

```json
{
    "data": {
        "id": 4,
        "nome_produto": "VINAGRE ALCOOL FIGUEIRA PET 500ML",
        "codigo_barras": null,
        "preco_venda": 2.5,
        "estoque_total": 7.0,
        "lotes": [
            {
                "id": 66,
                "validade": "2030-12-31",
                "quantidade": 7.0,
                "dias_para_vencer": 1489,
                "situacao": "ok"
            }
        ],
        "ultima_compra": {
            "preco": 1.19,
            "local": "MATEUS SUPERMERCADOS SA",
            "data_emissao": "2026-01-01T00:00:00-03:00"
        }
    }
}
```

#### GET /v1/produtos/codigo/{ean}

Busca pelo código de barras. É o endpoint usado pelo leitor do app. Aceita 8 a 14 dígitos (EAN-8, EAN-13, GTIN-14).

**Testes:** `GET /produtos/codigo/{ean} encontra` · `código desconhecido → 404` · `código curto → 422`

**Requisição**

```http
GET /api/v1/produtos/codigo/7896007540600
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/produtos/codigo/7896007540600"
```

**Resposta `200 OK`**

```json
{
    "data": {
        "id": 69,
        "nome_produto": "ABS INTIMUS TRIP PROT 8X1 SECA CA",
        "codigo_barras": "7896007540600",
        "preco_venda": 8.0,
        "estoque_total": 1.0,
        "lotes": [
            {
                "id": 15,
                "validade": "0001-01-01",
                "quantidade": 1.0,
                "dias_para_vencer": -739952,
                "situacao": "vencido"
            }
        ],
        "ultima_compra": {
            "preco": 3.95,
            "local": "MATEUS SUPERMERCADOS SA",
            "data_emissao": "2026-01-01T00:00:00-03:00"
        }
    }
}
```

#### PATCH /v1/produtos/{id}

Altera o preço de venda e/ou o código de barras. Envie pelo menos um dos campos.

| Campo | Tipo | Regra |
|---|---|---|
| `preco_venda` | número | 0 a 1.000.000 |
| `codigo_barras` | texto | 8 a 14 dígitos. `""` ou `null` limpa o código. |

O código de barras também é gravado no histórico de compras do produto. Se o código já pertence a outro produto, a resposta é `409`.

**Testes:** `PATCH preço e código → 200` · `código propagado para compras` · `código já usado por outro produto → 409` · `preço negativo → 422` · `PATCH sem campos → 422`

**Requisição**

```http
PATCH /api/v1/produtos/4
Authorization: Bearer <seu-token>
Content-Type: application/json

{
    "preco_venda": 3.49
}
```

```bash
curl -X PATCH -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     -d '{"preco_venda":3.49}' "$B/produtos/4"
```

**Resposta `200 OK`**

```json
{
    "data": {
        "id": 4,
        "nome_produto": "VINAGRE ALCOOL FIGUEIRA PET 500ML",
        "codigo_barras": null,
        "preco_venda": 3.49,
        "estoque_total": 7.0,
        "lotes": [
            {
                "id": 66,
                "validade": "2030-12-31",
                "quantidade": 7.0,
                "dias_para_vencer": 1489,
                "situacao": "ok"
            }
        ],
        "ultima_compra": {
            "preco": 1.19,
            "local": "MATEUS SUPERMERCADOS SA",
            "data_emissao": "2026-01-01T00:00:00-03:00"
        }
    }
}
```

#### GET /v1/produtos/{id}/lotes

Lotes do produto, ordenados por validade. Por padrão só os que têm saldo; `?todos=1` inclui os zerados.

Cada lote traz `dias_para_vencer` e `situacao`: `vencido`, `vence_em_30_dias`, `vence_em_60_dias`, `vence_em_90_dias`, `ok` ou `sem_validade`.

**Testes:** `lotes com saldo` · `lotes ?todos=1 inclui zerados`

**Requisição**

```http
GET /api/v1/produtos/4/lotes?todos=1
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/produtos/4/lotes?todos=1"
```

**Resposta `200 OK`**

```json
{
    "data": [
        {
            "id": 91,
            "validade": "2027-03-31",
            "quantidade": 10.0,
            "dias_para_vencer": 118,
            "situacao": "ok"
        },
        {
            "id": 66,
            "validade": "2030-12-31",
            "quantidade": 7.0,
            "dias_para_vencer": 1489,
            "situacao": "ok"
        }
    ]
}
```

#### POST /v1/produtos/{id}/movimentacoes

Movimenta o estoque do produto.

| Campo | Tipo | Regra |
|---|---|---|
| `operacao` | texto | `entrada`, `saida` ou `ajuste` (obrigatório) |
| `quantidade` | número | Obrigatório. Maior que 0 (no `ajuste`, pode ser 0) |
| `validade` | `AAAA-MM-DD` | Lote a movimentar. Sem validade = lote "sem validade". Não use na `saida`. |

- **entrada:** soma a quantidade no lote da validade informada (cria o lote se não existir).
- **ajuste:** define a quantidade exata do lote (inventário).
- **saida:** baixa em FIFO, começando pelo lote que vence primeiro. Se faltar estoque, zera o que houver e informa o restante em `quantidade_nao_baixada`.

Responde `201` com o produto atualizado.

**Testes:** `entrada → 201 e soma no estoque` · `ajuste define a quantidade do lote` · `saída FIFO baixa 1` · `saída maior que o estoque zera e informa o que faltou` · `aceita formulário (x-www-form-urlencoded)` · `operação/quantidade/data inválidas → 422 com detalhes`

Entrada de 12 unidades num lote com validade:

**Requisição**

```http
POST /api/v1/produtos/4/movimentacoes
Authorization: Bearer <seu-token>
Content-Type: application/json

{
    "operacao": "entrada",
    "quantidade": 12,
    "validade": "2027-03-31"
}
```

```bash
curl -X POST -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     -d '{"operacao":"entrada","quantidade":12,"validade":"2027-03-31"}' "$B/produtos/4/movimentacoes"
```

**Resposta `201 Created`**

```json
{
    "data": {
        "operacao": "entrada",
        "quantidade": 12.0,
        "validade": "2027-03-31",
        "quantidade_nao_baixada": 0.0,
        "produto": {
            "id": 4,
            "nome_produto": "VINAGRE ALCOOL FIGUEIRA PET 500ML",
            "codigo_barras": null,
            "preco_venda": 3.49,
            "estoque_total": 19.0,
            "lotes": [
                {
                    "id": 91,
                    "validade": "2027-03-31",
                    "quantidade": 12.0,
                    "dias_para_vencer": 118,
                    "situacao": "ok"
                },
                {
                    "id": 66,
                    "validade": "2030-12-31",
                    "quantidade": 7.0,
                    "dias_para_vencer": 1489,
                    "situacao": "ok"
                }
            ],
            "ultima_compra": {
                "preco": 1.19,
                "local": "MATEUS SUPERMERCADOS SA",
                "data_emissao": "2026-01-01T00:00:00-03:00"
            }
        }
    }
}
```

Saída de 2 unidades (FIFO: saiu do lote de 2027-03-31, que vence primeiro):

**Requisição**

```http
POST /api/v1/produtos/4/movimentacoes
Authorization: Bearer <seu-token>
Content-Type: application/json

{
    "operacao": "saida",
    "quantidade": 2
}
```

```bash
curl -X POST -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     -d '{"operacao":"saida","quantidade":2}' "$B/produtos/4/movimentacoes"
```

**Resposta `201 Created`**

```json
{
    "data": {
        "operacao": "saida",
        "quantidade": 2.0,
        "validade": null,
        "quantidade_nao_baixada": 0.0,
        "produto": {
            "id": 4,
            "nome_produto": "VINAGRE ALCOOL FIGUEIRA PET 500ML",
            "codigo_barras": null,
            "preco_venda": 3.49,
            "estoque_total": 17.0,
            "lotes": [
                {
                    "id": 91,
                    "validade": "2027-03-31",
                    "quantidade": 10.0,
                    "dias_para_vencer": 118,
                    "situacao": "ok"
                },
                {
                    "id": 66,
                    "validade": "2030-12-31",
                    "quantidade": 7.0,
                    "dias_para_vencer": 1489,
                    "situacao": "ok"
                }
            ],
            "ultima_compra": {
                "preco": 1.19,
                "local": "MATEUS SUPERMERCADOS SA",
                "data_emissao": "2026-01-01T00:00:00-03:00"
            }
        }
    }
}
```

---

### Estoque

#### GET /v1/estoque/vencendo

Lotes com saldo que vencem em até `dias` dias (padrão 30, máximo 3650), **incluindo os já vencidos**. Ordenados pela validade.

**Testes:** `estoque vencendo` · `dias inválido → 422`

**Requisição**

```http
GET /api/v1/estoque/vencendo?dias=30
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/estoque/vencendo?dias=30"
```

**Resposta `200 OK`**

```json
{
    "data": [
        {
            "produto_id": 69,
            "nome_produto": "ABS INTIMUS TRIP PROT 8X1 SECA CA",
            "lote_id": 15,
            "validade": "0001-01-01",
            "quantidade": 1.0,
            "dias_para_vencer": -739952,
            "situacao": "vencido"
        },
        {
            "produto_id": 337,
            "nome_produto": "ABS LADYSOFT NOT SUAVE CAB 28X1",
            "lote_id": 18,
            "validade": "0001-01-01",
            "quantidade": 1.0,
            "dias_para_vencer": -739952,
            "situacao": "vencido"
        }
    ],
    "meta": {
        "dias": 30,
        "total": 6
    }
}
```

---

### Compras e notas

#### GET /v1/compras

Histórico de itens comprados (notas importadas).

| Parâmetro | Tipo | Descrição |
|---|---|---|
| `produto` | texto | Trecho do nome |
| `local` | texto | Trecho do nome do estabelecimento |
| `chave` | texto | Chave exata da nota |
| `codigo_barras` | 8 a 14 dígitos | Código de barras |
| `data_inicio`, `data_fim` | `AAAA-MM-DD` | Período de emissão |
| `order_by` | texto | `data_emissao` (padrão), `data_importacao`, `produto`, `preco`, `local`, `id` |
| `order_dir` | texto | `desc` (padrão) ou `asc` |
| `page`, `per_page` | inteiro | Paginação |

**Testes:** `lista ordenada por preço asc` · `filtro por período de emissão` · `order_by fora da whitelist → 422` · `data_fim antes de data_inicio → 422`

**Requisição**

```http
GET /api/v1/compras?produto=arroz&order_by=preco&order_dir=asc&per_page=2
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/compras?produto=arroz&order_by=preco&order_dir=asc&per_page=2"
```

**Resposta `200 OK`**

```json
{
    "data": [
        {
            "id": 79,
            "produto": "ARROZ BCO BENTO T1 1KG",
            "produto_id": 79,
            "codigo_barras": null,
            "preco": 2.69,
            "quantidade": null,
            "unidade": "UNVl",
            "valor_total": null,
            "preco_venda_atual": 4.0,
            "local": "Estabelecimento Desconhecido",
            "chave": null,
            "numero_nota": "000",
            "data_emissao": "2026-01-01T00:00:00-03:00",
            "data_importacao": "2026-01-25T00:15:03-03:00",
            "status": null
        },
        {
            "id": 431,
            "produto": "ARROZ BCO BENTO T1 1KG",
            "produto_id": 79,
            "codigo_barras": null,
            "preco": 2.69,
            "quantidade": null,
            "unidade": "UNVl",
            "valor_total": null,
            "preco_venda_atual": 4.0,
            "local": "MATEUS SUPERMERCADOS SA",
            "chave": "15251103995515033332650130000262411005516884",
            "numero_nota": "26241",
            "data_emissao": "2026-01-01T00:00:00-03:00",
            "data_importacao": "2026-02-01T06:29:17-03:00",
            "status": null
        }
    ],
    "meta": {
        "page": 1,
        "per_page": 2,
        "total": 18,
        "total_pages": 9
    }
}
```

#### GET /v1/compras/{id}

**Testes:** `detalhe de compra` · `compra inexistente → 404`

**Requisição**

```http
GET /api/v1/compras/1402
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/compras/1402"
```

**Resposta `200 OK`**

```json
{
    "data": {
        "id": 1402,
        "produto": "AZEITE OLIV ANDORINHA EX VIR VD 500ML",
        "produto_id": 808,
        "codigo_barras": null,
        "preco": 25.99,
        "quantidade": 1.0,
        "unidade": "UNVl",
        "valor_total": 25.99,
        "preco_venda_atual": 0.0,
        "local": "MATEUS SUPERMERCADOS S.A",
        "chave": "15260903995515014893650120002131771008230949",
        "numero_nota": "213177",
        "data_emissao": "2026-09-09T19:01:10-03:00",
        "data_importacao": "2026-09-12T18:12:27-03:00",
        "status": null
    }
}
```

#### GET /v1/notas/{chave}

Nota fiscal importada (chave de 44 dígitos) com todos os itens, o total e o link de consulta na SEFA.

**Testes:** `nota agrupada com itens e total` · `chave curta → 422` · `nota inexistente → 404`

**Requisição**

```http
GET /api/v1/notas/15260903995515014893650120002131771008230949
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/notas/15260903995515014893650120002131771008230949"
```

**Resposta `200 OK`**

```json
{
    "data": {
        "chave": "15260903995515014893650120002131771008230949",
        "numero_nota": "213177",
        "local": "MATEUS SUPERMERCADOS S.A",
        "data_emissao": "2026-09-09T19:01:10-03:00",
        "data_importacao": "2026-09-12T18:12:26-03:00",
        "quantidade_itens": 10,
        "valor_total": 109.66,
        "url_consulta": "https://app.sefa.pa.gov.br/consulta-nfce/#/consulta?chave=15260903995515014893650120002131771008230949",
        "itens": [
            {
                "id": 1393,
                "produto": "F ABACATE KG",
                "produto_id": 322,
                "codigo_barras": null,
                "preco": 5.99,
                "quantidade": 1.11,
                "unidade": "KGVl",
                "valor_total": 6.65,
                "preco_venda_atual": 0.0,
                "local": "MATEUS SUPERMERCADOS S.A",
                "chave": "15260903995515014893650120002131771008230949",
                "numero_nota": "213177",
                "data_emissao": "2026-09-09T19:01:10-03:00",
                "data_importacao": "2026-09-12T18:12:26-03:00",
                "status": null
            },
            {
                "id": 1394,
                "produto": "SAB PALM TOQ FRAMBOESA E AMORA 150G",
                "produto_id": 334,
                "codigo_barras": null,
                "preco": 3.09,
                "quantidade": 2.0,
                "unidade": "UNVl",
                "valor_total": 6.18,
                "preco_venda_atual": 0.0,
                "local": "MATEUS SUPERMERCADOS S.A",
                "chave": "15260903995515014893650120002131771008230949",
                "numero_nota": "213177",
                "data_emissao": "2026-09-09T19:01:10-03:00",
                "data_importacao": "2026-09-12T18:12:26-03:00",
                "status": null
            }
        ]
    }
}
```

---

### Notas enviadas pelo app

O app envia a chave de acesso (44 dígitos) ou a URL do QR Code da nota. A API grava numa fila (`notas_recebidas`) e a importação dos itens continua no PC, pelo `importar.php`, porque a consulta à SEFA depende de captcha.

Fluxo de status: `pendente` → `processando` → `importada` (ou `erro`, com `mensagem`).

#### POST /v1/notas

| Campo | Tipo | Descrição |
|---|---|---|
| `chave` | texto | 44 dígitos (aceita espaços, pontos e traços) |
| `url` / `qrcode` | texto | URL do QR Code; a chave é extraída do parâmetro `p` |
| `origem` | texto | Identificação do cliente (padrão `app`) |

- O tipo é detectado pela chave: modelo `65` = `nfce`, modelo `55` = `nfe`.
- **Idempotente:** reenviar a mesma chave devolve `200` com `ja_recebida: true`, sem duplicar.
- Se a nota já existe em compras, entra direto como `importada`.

**Testes:** `POST /notas recebe NFC-e → 201 pendente` · `reenvio da mesma chave → 200 e ja_recebida` · `aceita URL do QR Code e formulário → detecta NF-e` · `chave fora de 44 dígitos → 422` · `POST /notas sem chave → 422` · `45 dígitos → 422` · `chave já existente em compras entra como importada`

Primeiro envio (`201`):

**Requisição**

```http
POST /api/v1/notas
Authorization: Bearer <seu-token>
Content-Type: application/json

{
    "chave": "26260199999999000191650010000001231123456780",
    "origem": "android"
}
```

```bash
curl -X POST -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     -d '{"chave":"26260199999999000191650010000001231123456780","origem":"android"}' "$B/notas"
```

**Resposta `201 Created`**

```json
{
    "data": {
        "id": 1,
        "chave": "26260199999999000191650010000001231123456780",
        "tipo": "nfce",
        "status": "pendente",
        "origem": "android",
        "mensagem": null,
        "recebida_em": "2026-12-03T12:17:56-03:00",
        "processada_em": null,
        "ja_recebida": false
    }
}
```

Reenvio da mesma chave (`200`, `ja_recebida: true`):

**Requisição**

```http
POST /api/v1/notas
Authorization: Bearer <seu-token>
Content-Type: application/json

{
    "chave": "26260199999999000191650010000001231123456780"
}
```

```bash
curl -X POST -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     -d '{"chave":"26260199999999000191650010000001231123456780"}' "$B/notas"
```

**Resposta `200 OK`**

```json
{
    "data": {
        "id": 1,
        "chave": "26260199999999000191650010000001231123456780",
        "tipo": "nfce",
        "status": "pendente",
        "origem": "android",
        "mensagem": null,
        "recebida_em": "2026-12-03T12:17:56-03:00",
        "processada_em": null,
        "ja_recebida": true
    }
}
```

#### GET /v1/notas/recebidas

Fila de chaves recebidas, mais recentes primeiro. Filtros: `status` (`pendente`, `processando`, `importada`, `erro`) e `tipo` (`nfe`, `nfce`, `desconhecido`). O `meta.pendentes` traz o total de pendentes.

**Testes:** `lista fila pendente com meta` · `filtro por tipo` · `status inválido na listagem → 422` · `fila importada`

**Requisição**

```http
GET /api/v1/notas/recebidas?status=pendente&per_page=2
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/notas/recebidas?status=pendente&per_page=2"
```

**Resposta `200 OK`**

```json
{
    "data": [
        {
            "id": 1,
            "chave": "26260199999999000191650010000001231123456780",
            "tipo": "nfce",
            "status": "pendente",
            "origem": "android",
            "mensagem": null,
            "recebida_em": "2026-12-03T12:17:56-03:00",
            "processada_em": null
        }
    ],
    "meta": {
        "page": 1,
        "per_page": 2,
        "total": 1,
        "total_pages": 1,
        "pendentes": 1
    }
}
```

#### GET /v1/notas/recebidas/{id}

**Testes:** `detalhe da chave recebida` · `chave recebida inexistente → 404` · `id inválido → 400`

**Requisição**

```http
GET /api/v1/notas/recebidas/1
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/notas/recebidas/1"
```

**Resposta `200 OK`**

```json
{
    "data": {
        "id": 1,
        "chave": "26260199999999000191650010000001231123456780",
        "tipo": "nfce",
        "status": "pendente",
        "origem": "android",
        "mensagem": null,
        "recebida_em": "2026-12-03T12:17:56-03:00",
        "processada_em": null
    }
}
```

#### PATCH /v1/notas/recebidas/{id}

| Campo | Tipo | Regra |
|---|---|---|
| `status` | texto | `pendente`, `processando`, `importada` ou `erro` (obrigatório) |
| `mensagem` | texto | Até 500 caracteres (ex.: motivo do erro) |

`importada` e `erro` preenchem `processada_em`.

**Testes:** `PATCH processando → 200` · `PATCH importada preenche processada_em` · `PATCH com status inválido → 422` · `PATCH de chave inexistente → 404`

**Requisição**

```http
PATCH /api/v1/notas/recebidas/1
Authorization: Bearer <seu-token>
Content-Type: application/json

{
    "status": "importada",
    "mensagem": "Importada pelo importar.php"
}
```

```bash
curl -X PATCH -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     -d '{"status":"importada","mensagem":"Importada pelo importar.php"}' "$B/notas/recebidas/1"
```

**Resposta `200 OK`**

```json
{
    "data": {
        "id": 1,
        "chave": "26260199999999000191650010000001231123456780",
        "tipo": "nfce",
        "status": "importada",
        "origem": "android",
        "mensagem": "Importada pelo importar.php",
        "recebida_em": "2026-12-03T12:17:56-03:00",
        "processada_em": "2026-12-03T09:18:01-03:00"
    }
}
```

---

### Preços

Pesquisa de preços de custo pagos nas compras, por trecho do nome (`produto`, mínimo 2 caracteres).

#### GET /v1/precos/estatisticas

**Testes:** `estatísticas de preço` · `termo curto → 422`

**Requisição**

```http
GET /api/v1/precos/estatisticas?produto=arroz
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/precos/estatisticas?produto=arroz"
```

**Resposta `200 OK`**

```json
{
    "data": {
        "produto": "arroz",
        "minimo": 2.69,
        "media": 3.43,
        "maximo": 4.49,
        "quantidade_registros": 18
    }
}
```

#### GET /v1/precos/historico

Série de preços em ordem de importação, para montar gráfico.

**Testes:** `histórico de preço`

**Requisição**

```http
GET /api/v1/precos/historico?produto=arroz
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/precos/historico?produto=arroz"
```

**Resposta `200 OK`**

```json
{
    "data": [
        {
            "compra_id": 79,
            "produto": "ARROZ BCO BENTO T1 1KG",
            "preco": 2.69,
            "local": "Estabelecimento Desconhecido",
            "data_emissao": "2026-01-01T00:00:00-03:00",
            "data_importacao": "2026-01-25T00:15:03-03:00"
        },
        {
            "compra_id": 169,
            "produto": "ARROZ PARB FAZENDA T1 1KG",
            "preco": 3.49,
            "local": "Estabelecimento Desconhecido",
            "data_emissao": "2026-01-01T00:00:00-03:00",
            "data_importacao": "2026-01-26T00:38:08-03:00"
        }
    ],
    "meta": {
        "produto": "arroz",
        "total": 18
    }
}
```

#### GET /v1/precos/melhores

Menores preços pagos. `limit` de 1 a 50 (padrão 10).

**Testes:** `melhores preços (limit + ordem)` · `termo curto → 422`

**Requisição**

```http
GET /api/v1/precos/melhores?produto=arroz&limit=2
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/precos/melhores?produto=arroz&limit=2"
```

**Resposta `200 OK`**

```json
{
    "data": [
        {
            "id": 79,
            "produto": "ARROZ BCO BENTO T1 1KG",
            "produto_id": 79,
            "codigo_barras": null,
            "preco": 2.69,
            "quantidade": null,
            "unidade": "UNVl",
            "valor_total": null,
            "preco_venda_atual": 4.0,
            "local": "Estabelecimento Desconhecido",
            "chave": null,
            "numero_nota": "000",
            "data_emissao": "2026-01-01T00:00:00-03:00",
            "data_importacao": "2026-01-25T00:15:03-03:00",
            "status": null
        },
        {
            "id": 431,
            "produto": "ARROZ BCO BENTO T1 1KG",
            "produto_id": 79,
            "codigo_barras": null,
            "preco": 2.69,
            "quantidade": null,
            "unidade": "UNVl",
            "valor_total": null,
            "preco_venda_atual": 4.0,
            "local": "MATEUS SUPERMERCADOS SA",
            "chave": "15251103995515033332650130000262411005516884",
            "numero_nota": "26241",
            "data_emissao": "2026-01-01T00:00:00-03:00",
            "data_importacao": "2026-02-01T06:29:17-03:00",
            "status": null
        }
    ],
    "meta": {
        "produto": "arroz",
        "limit": 2
    }
}
```

---

### Vendas

#### POST /v1/vendas

Registra a venda (uma linha por item) e baixa o estoque em FIFO, tudo numa transação: se um item falhar, nada é gravado.

| Campo | Tipo | Regra |
|---|---|---|
| `itens` | lista | 1 a 200 itens (obrigatório) |
| `itens[].produto_id` | inteiro | Produto; ou use `nome_produto` |
| `itens[].nome_produto` | texto | Alternativa ao `produto_id` |
| `itens[].quantidade` | número | Maior que 0 |
| `itens[].preco_unitario` | número | Opcional. Sem ele, usa o preço de venda cadastrado. |
| `valor_recebido` | número | Opcional. Se informado, deve cobrir o total; o troco é calculado. |

Como no PDV, o estoque pode ficar negativo se a venda for maior que o saldo.

**Testes:** `venda → 201 com preço cadastrado, total e troco` · `venda baixou o estoque` · `venda por nome com preço informado` · `valor recebido insuficiente → 422` · `venda sem itens → 422` · `itens inválidos → 422 com detalhe por item` · `produto sem preço de venda → 422` · `venda rejeitada não grava nada` · `JSON malformado → 400`

**Requisição**

```http
POST /api/v1/vendas
Authorization: Bearer <seu-token>
Content-Type: application/json

{
    "itens": [
        {
            "produto_id": 4,
            "quantidade": 2
        }
    ],
    "valor_recebido": 10
}
```

```bash
curl -X POST -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     -d '{"itens":[{"produto_id":4,"quantidade":2}],"valor_recebido":10}' "$B/vendas"
```

**Resposta `201 Created`**

```json
{
    "data": {
        "total": 6.98,
        "valor_recebido": 10.0,
        "troco": 3.02,
        "itens": [
            {
                "id": 22,
                "nome_produto": "VINAGRE ALCOOL FIGUEIRA PET 500ML",
                "quantidade": 2.0,
                "preco_unitario": 3.49,
                "valor_total": 6.98,
                "valor_recebido": 10.0,
                "troco": 3.02,
                "data_venda": "2026-12-03T12:18:09-03:00",
                "fechado": false
            }
        ]
    }
}
```

#### GET /v1/vendas

Vendas de um dia, mais recentes primeiro. `data` (padrão: hoje) e `fechado` (`0` abertas, `1` fechadas).

**Testes:** `lista vendas do dia`

**Requisição**

```http
GET /api/v1/vendas?data=2026-12-03&per_page=2
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/vendas?data=2026-12-03&per_page=2"
```

**Resposta `200 OK`**

```json
{
    "data": [
        {
            "id": 22,
            "nome_produto": "VINAGRE ALCOOL FIGUEIRA PET 500ML",
            "quantidade": 2.0,
            "preco_unitario": 3.49,
            "valor_total": 6.98,
            "valor_recebido": 10.0,
            "troco": 3.02,
            "data_venda": "2026-12-03T12:18:09-03:00",
            "fechado": false
        }
    ],
    "meta": {
        "page": 1,
        "per_page": 2,
        "total": 1,
        "total_pages": 1,
        "data": "2026-12-03"
    }
}
```

#### GET /v1/vendas/{id}

**Testes:** `detalhe da venda com data ISO 8601`

**Requisição**

```http
GET /api/v1/vendas/22
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/vendas/22"
```

**Resposta `200 OK`**

```json
{
    "data": {
        "id": 22,
        "nome_produto": "VINAGRE ALCOOL FIGUEIRA PET 500ML",
        "quantidade": 2.0,
        "preco_unitario": 3.49,
        "valor_total": 6.98,
        "valor_recebido": 10.0,
        "troco": 3.02,
        "data_venda": "2026-12-03T12:18:09-03:00",
        "fechado": false
    }
}
```

#### DELETE /v1/vendas/{id}

Estorno: devolve a quantidade ao estoque e apaga a venda. Venda de caixa já fechado não pode ser estornada (`409`).

**Testes:** `estorno → 204 e devolve estoque` · `estornar de novo → 404` · `estornar venda de caixa fechado → 409`

**Requisição**

```http
DELETE /api/v1/vendas/22
Authorization: Bearer <seu-token>
```

```bash
curl -X DELETE -H "Authorization: Bearer $T" "$B/vendas/22"
```

**Resposta `204 No Content`**

```text
(sem corpo)
```

---

### Caixa

#### GET /v1/caixa/resumo

Totais do dia e produtos vendidos agrupados por produto e preço. `data` (padrão: hoje) e `fechado` opcional.

**Testes:** `resumo do caixa`

**Requisição**

```http
GET /api/v1/caixa/resumo?data=2026-12-03
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/caixa/resumo?data=2026-12-03"
```

**Resposta `200 OK`**

```json
{
    "data": {
        "data": "2026-12-03",
        "fechado": null,
        "total_valor": 6.98,
        "total_itens": 2.0,
        "total_vendas": 1,
        "por_produto": [
            {
                "nome_produto": "VINAGRE ALCOOL FIGUEIRA PET 500ML",
                "preco_unitario": 3.49,
                "total_qtd": 2.0,
                "total_valor": 6.98
            }
        ]
    }
}
```

#### POST /v1/caixa/fechamento

Marca como fechadas as vendas abertas do dia (`data`, padrão hoje) e devolve todas as vendas fechadas desse dia.

**Testes:** `fechamento de caixa` · `data em formato errado → 422`

**Requisição**

```http
POST /api/v1/caixa/fechamento
Authorization: Bearer <seu-token>
Content-Type: application/json

{
    "data": "2026-12-03"
}
```

```bash
curl -X POST -H "Authorization: Bearer $T" -H "Content-Type: application/json" \
     -d '{"data":"2026-12-03"}' "$B/caixa/fechamento"
```

**Resposta `200 OK`**

```json
{
    "data": {
        "data": "2026-12-03",
        "vendas_fechadas_agora": 1,
        "total_valor": 3.49,
        "vendas": [
            {
                "id": 23,
                "nome_produto": "VINAGRE ALCOOL FIGUEIRA PET 500ML",
                "quantidade": 1.0,
                "preco_unitario": 3.49,
                "valor_total": 3.49,
                "valor_recebido": 5.0,
                "troco": 1.51,
                "data_venda": "2026-12-03T12:18:17-03:00",
                "fechado": true
            }
        ]
    }
}
```

---

### Relatórios

#### GET /v1/relatorios/produtos

Preço de venda x último preço de compra, com lucro, margem e valor total do estoque (`meta.resumo`). Filtros: `busca`, `com_estoque`; `per_page` até 1000.

`lucro_unitario` e `margem_percentual` são `null` quando não há compra registrada ou o produto está sem preço de venda.

**Testes:** `relatório de produtos com resumo`

**Requisição**

```http
GET /api/v1/relatorios/produtos?com_estoque=1&per_page=2
Authorization: Bearer <seu-token>
```

```bash
curl -H "Authorization: Bearer $T" "$B/relatorios/produtos?com_estoque=1&per_page=2"
```

**Resposta `200 OK`**

```json
{
    "data": [
        {
            "id": 507,
            "nome_produto": "ABS ALWAYS SUP PROT SECA C/A C/3",
            "codigo_barras": "7500435127226",
            "preco_venda": 7.0,
            "valor_compra": 10.0,
            "lucro_unitario": -3.0,
            "margem_percentual": -30.0,
            "estoque_total": 3.0
        },
        {
            "id": 122,
            "nome_produto": "ABS ALWAYS SUPER PROT SECA P CA 8X1",
            "codigo_barras": "123",
            "preco_venda": 4.0,
            "valor_compra": 4.35,
            "lucro_unitario": -0.35,
            "margem_percentual": -8.05,
            "estoque_total": 1.0
        }
    ],
    "meta": {
        "page": 1,
        "per_page": 2,
        "total": 65,
        "total_pages": 33,
        "resumo": {
            "valor_estoque_venda": 694.3,
            "valor_estoque_custo": 550.34
        }
    }
}
```

---

## Testes

A suíte é de ponta a ponta: sobe a API num servidor PHP embutido, apontando para uma **cópia temporária** do `meus_precos.db`, e faz requisições HTTP reais. **O banco real não é alterado.** A mesma suíte roda contra as duas implementações, para garantir que respondem igual.

Rode a partir da raiz do projeto (`My_mercado/`):

```bash
# API Laravel (laravel-api/)
API_ALVO=laravel php api/tests/api_test.php

# API antiga (api/)
php api/tests/api_test.php
```

No PowerShell:

```powershell
$env:API_ALVO = 'laravel'; php api\tests\api_test.php; Remove-Item Env:\API_ALVO
```

Resultado atual: **86/86** nas duas implementações. A suíte usa uma chave fixa temporária (`API_KEYS`) só durante a execução.

### Testes do painel e dos tokens

Testes do Laravel (PHPUnit), com bancos em memória. Rode dentro de `laravel-api/`:

```bash
php artisan test
```

Resultado atual: **32/32**. Cobrem login do painel e bloqueio após 5 tentativas, criação de token mostrada uma única vez e guardada só como hash, rotação, revogação, remoção de expirados, comando `admin:criar`, auditoria sem o valor do token, permissões `leitura`/`escrita` (403), token expirado e revogado (401) e limite por minuto (429) contado por token.

### Cobertura por área

| Área | Testes | O que é verificado |
|---|---|---|
| Infraestrutura | 10 | Health público, `Content-Type`, fuso de Brasília, chave ausente/errada, Bearer, 404, 405, preflight CORS, JSON malformado |
| Produtos | 8 | Paginação, tipos numéricos, filtros, limites, 404, id inválido |
| Código de barras / PATCH | 8 | Alteração de preço e código, propagação para compras, busca por EAN, conflito 409, validações |
| Movimentações de estoque | 10 | Entrada, ajuste, saída FIFO, saída maior que o saldo, formulário, lotes, vencimentos |
| Compras / notas / preços | 9 | Ordenação, período, whitelist do `order_by`, detalhe, nota agrupada |
| Notas recebidas do app | 22 | Recebimento por chave e QR Code, idempotência, fila, status, estatísticas, histórico e melhores preços |
| Vendas / caixa | 16 | Venda, troco, baixa de estoque, validações por item, atomicidade, estorno, resumo, fechamento |
| Relatórios / segurança | 3 | Relatório com resumo, injeção SQL, tabela de configurações não exposta |

Os nomes dos testes de cada endpoint estão na seção [Endpoints](#endpoints), na linha **Testes**. São os mesmos textos impressos pela suíte.

### Testar manualmente

- **Swagger no navegador:** `http://localhost/My_mercado/laravel-api/public/docs/swagger` → **Authorize** → **Try it out**.
- **VS Code:** abra [requests.http](requests.http) com a extensão REST Client e clique em *Send Request*.
- **curl:** use os comandos de cada endpoint acima.

> Essas três formas usam o **banco real**. As chamadas POST, PATCH e DELETE alteram os dados.

## Integração com Android

### Rede

- No celular, `localhost` é o próprio aparelho. Use o IP do PC na rede local: `http://192.168.x.x/My_mercado/laravel-api/public/api/v1/`.
- O PC e o celular precisam estar na mesma rede, e o firewall do Windows precisa liberar o Apache (porta 80).
- O Android bloqueia HTTP sem TLS por padrão. Para testes na rede local, libere com `android:usesCleartextTraffic="true"` no `AndroidManifest.xml` ou com um `network_security_config` restrito ao IP do PC. Em produção, use HTTPS: o token vai no header e, sem TLS, fica exposto.
- Guarde o token no aparelho com `EncryptedSharedPreferences` (ou DataStore + Android Keystore), não no código nem no `BuildConfig` de um APK distribuído. Crie um token por aparelho para poder revogar só o que se perdeu.

### Exemplo com Retrofit (Kotlin)

```kotlin
// build.gradle: com.squareup.retrofit2:retrofit e com.squareup.retrofit2:converter-gson

data class Lista<T>(val data: List<T>, val meta: Map<String, Any>?)
data class Item<T>(val data: T)
data class Produto(
    val id: Int,
    val nome_produto: String,
    val codigo_barras: String?,
    val preco_venda: Double,
    val estoque_total: Double,
)
data class ItemVenda(val produto_id: Int, val quantidade: Double, val preco_unitario: Double? = null)
data class NovaVenda(val itens: List<ItemVenda>, val valor_recebido: Double? = null)
data class Movimentacao(val operacao: String, val quantidade: Double, val validade: String? = null)

interface MercadoApi {
    @GET("produtos")
    suspend fun produtos(
        @Query("busca") busca: String? = null,
        @Query("com_estoque") comEstoque: Int? = null,
        @Query("page") page: Int = 1,
        @Query("per_page") perPage: Int = 50,
    ): Lista<Produto>

    @GET("produtos/codigo/{ean}")
    suspend fun porCodigo(@Path("ean") ean: String): Item<Produto>

    @PATCH("produtos/{id}")
    suspend fun alterarPreco(@Path("id") id: Int, @Body corpo: Map<String, Double>): Item<Produto>

    @POST("produtos/{id}/movimentacoes")
    suspend fun movimentar(@Path("id") id: Int, @Body mov: Movimentacao): Item<Map<String, Any>>

    @POST("vendas")
    suspend fun vender(@Body venda: NovaVenda): Item<Map<String, Any>>

    @POST("notas")
    suspend fun enviarNota(@Body corpo: Map<String, String>): Item<Map<String, Any>>
}

// token: lido do armazenamento seguro, digitado pelo usuário na configuração do app
val cliente = OkHttpClient.Builder()
    .addInterceptor { chain ->
        chain.proceed(
            chain.request().newBuilder()
                .header("Authorization", "Bearer $token")
                .header("Accept", "application/json")
                .build()
        )
    }
    .build()

val api = Retrofit.Builder()
    .baseUrl("http://192.168.0.10/My_mercado/laravel-api/public/api/v1/") // termina com "/"
    .client(cliente)
    .addConverterFactory(GsonConverterFactory.create())
    .build()
    .create(MercadoApi::class.java)
```

Os campos extras do JSON (`lotes`, `ultima_compra` etc.) são ignorados pelo Gson quando não estão na data class. Acrescente-os conforme a tela precisar.

### Tratamento de erros no app

Em respostas 4xx, leia `error.code` para decidir o fluxo e `error.details` para mostrar a mensagem ao lado de cada campo:

| `code` | O que o app deve fazer |
|---|---|
| `nao_autorizado` | Token revogado ou expirado: pedir um novo (gerado no painel `/admin`) |
| `sem_permissao` | O token não tem `escrita`: avisar que o aparelho só pode consultar |
| `muitas_requisicoes` | Esperar os segundos do header `Retry-After` e tentar de novo |
| `nao_encontrado` | Ex.: código de barras não cadastrado; oferecer cadastro |
| `validacao` | Mostrar `details[campo]` no formulário |
| `conflito` | Mostrar a `message` (ex.: código de barras já usado) |
| `erro_interno` | Mensagem genérica e tentar de novo |

## Observações sobre os dados

- **Validade `0001-01-01`.** 5 lotes do banco atual têm essa validade e aparecem como `vencido` em `/estoque/vencendo`, com `dias_para_vencer` muito negativo. É dado digitado, não erro da API.
- **Datas de vendas em UTC.** `vendas.data_venda` é gravada em UTC pelo SQLite; a API converte para o horário de Brasília na saída. O filtro `?data=` usa `date(data_venda)`, a mesma regra da tela de vendas: vendas feitas depois das 21h aparecem no dia seguinte, na tela e na API.
- **Datas de emissão inválidas.** Alguns registros de `compras.data_emissao` têm números (ex.: `1`, `5`) em vez de data; a API devolve `null`.
- **Lote sem validade.** É gravado com validade vazia e sai como `validade: null` e `situacao: "sem_validade"`. Na saída FIFO, é consumido primeiro.
- **Não expostos:** a tabela `configuracoes` (token do Telegram) e a importação via Selenium (`importar.php`).

## Estrutura do código

```
laravel-api/
  routes/api.php                        rotas /api/v1/*
  routes/web.php                        painel /admin e páginas /docs
  bootstrap/app.php                     middleware api.key e formato de erro JSON
  config/mercado.php                    limite por minuto, docs, debug, chaves fixas de teste
  config/database.php                   conexões sqlite (Laravel) e mercado (meus_precos.db)
  config/cors.php                       CORS
  app/Http/Middleware/ExigirApiKey.php  autenticação por token Sanctum e permissões
  app/Http/Controllers/Api/V1/          um controller por recurso
  app/Http/Controllers/Admin/           login, painel e tokens
  app/Models/Auditoria.php              registro das ações do painel
  app/Console/Commands/CriarAdmin.php   php artisan admin:criar
  resources/views/admin/                HTML do painel
  tests/Feature/                        testes PHPUnit do painel e dos tokens
  app/Services/                         regras de negócio (estoque FIFO, vendas, notas...)
  app/Support/                          Validator, Format, Paginacao, ApiResponse, ApiErrorRenderer
  app/Exceptions/ApiException.php       erros 4xx com código e detalhes
  app/Http/Controllers/DocsController.php  páginas /docs e /docs/swagger
  resources/views/docs/                 HTML das páginas de documentação
  docs/                                 API.md (gerado), openapi.yaml e requests.http
  docs/gerador/                         modelo.md (texto) e gerar.php (gera o API.md)
```
