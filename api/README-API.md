# API REST do My_mercado

API JSON para os dados do My_mercado: produtos e estoque por lote, histórico de compras (NFC-e), pesquisa de preços, vendas e caixa.

- Especificação completa: [openapi.yaml](openapi.yaml). Abra no [Swagger Editor](https://editor.swagger.io) ou na extensão OpenAPI do VS Code.
- Exemplos prontos para o VS Code (extensão REST Client): [tests/requests.http](tests/requests.http)

## Instalação

1. A API fica em `api/` e roda no próprio Apache do Laragon (o `mod_rewrite` e o `AllowOverride All` já vêm ativos).
2. Crie a configuração local, se ainda não existir:
   ```bash
   cp api/config.example.php api/config.php
   php -r "echo bin2hex(random_bytes(24));"   # gera uma chave
   ```
   Cole a chave em `api_keys` no `api/config.php`. Esse arquivo está no `.gitignore` e não deve ser versionado.
3. Teste:
   ```bash
   curl http://my_mercado.test/api/v1/health
   ```

URLs base: `http://my_mercado.test/api` ou `http://localhost/My_mercado/api`.

### Configuração (`api/config.php`)

| Chave | Para que serve |
|---|---|
| `db_path` | Caminho do `meus_precos.db`. A variável de ambiente `MERCADO_DB_PATH` tem prioridade. |
| `api_keys` | Lista de chaves aceitas. Pode haver mais de uma, uma por aplicação cliente. |
| `cors_origins` | Origens liberadas para chamadas do navegador. `['*']` libera todas. Em produção, liste os domínios. |
| `debug` | `true` mostra a mensagem real nos erros 500. Deixe `false` fora do ambiente local. |
| `log_dir` | Onde os erros 500 são registrados (`api/logs/api-AAAA-MM-DD.log`). |

## Padrões

**Autenticação:** use o header `X-API-Key: <chave>` ou `Authorization: Bearer <chave>`. Só `GET /v1/health` é público.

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
| 401 | `nao_autorizado` | Sem chave ou chave inválida |
| 404 | `nao_encontrado` | Recurso ou rota inexistente |
| 405 | `metodo_nao_permitido` | Método HTTP não suportado na rota |
| 409 | `conflito` | Código de barras de outro produto, estorno de caixa fechado |
| 422 | `validacao` | Campo inválido. O `details` traz a mensagem de cada campo. |
| 500 | `erro_interno` | Erro inesperado (registrado no log) |

- **Tipos:** preços e quantidades saem como número (`2.5`, `7.0`), nunca como texto.
- **Datas:** data e hora em ISO 8601 com fuso (`2026-09-09T19:01:10-03:00`). Datas simples (validade, filtros) em `AAAA-MM-DD`.
- **Paginação:** `?page=1&per_page=50`. O máximo é 200 por página (1000 no relatório).
- **Corpo:** POST aceita JSON (recomendado) ou formulário. PATCH aceita só JSON.

## Endpoints

| Método | Rota | Descrição |
|---|---|---|
| GET | `/v1/health` | Status da API (público) |
| GET | `/v1/produtos` | Lista (`busca`, `codigo_barras`, `com_estoque`, paginação) |
| GET | `/v1/produtos/{id}` | Detalhe com lotes e última compra |
| GET | `/v1/produtos/codigo/{ean}` | Busca pelo código de barras |
| PATCH | `/v1/produtos/{id}` | Altera `preco_venda` e/ou `codigo_barras` |
| GET | `/v1/produtos/{id}/lotes` | Lotes (`?todos=1` inclui os zerados) |
| POST | `/v1/produtos/{id}/movimentacoes` | `entrada`, `saida` (FIFO) ou `ajuste` |
| GET | `/v1/estoque/vencendo` | Lotes que vencem em até `dias` (padrão 30), incluindo os vencidos |
| GET | `/v1/compras` | Histórico (`produto`, `local`, `chave`, `codigo_barras`, `data_inicio`, `data_fim`, `order_by`, `order_dir`) |
| GET | `/v1/compras/{id}` | Item comprado |
| GET | `/v1/notas/{chave}` | NFC-e com itens, total e link da SEFA |
| POST | `/v1/notas` | Recebe a chave de NF-e/NFC-e enviada pelo app (fila) |
| GET | `/v1/notas/recebidas` | Fila de chaves recebidas (`status`, `tipo`, paginação) |
| GET | `/v1/notas/recebidas/{id}` | Detalhe de uma chave recebida |
| PATCH | `/v1/notas/recebidas/{id}` | Atualiza o status da fila (`pendente`, `processando`, `importada`, `erro`) |
| GET | `/v1/precos/estatisticas` | Mínimo, média e máximo (`produto`) |
| GET | `/v1/precos/historico` | Série de preços para gráfico (`produto`) |
| GET | `/v1/precos/melhores` | Menores preços (`produto`, `limit`) |
| GET | `/v1/vendas` | Vendas do dia (`data`, `fechado`) |
| POST | `/v1/vendas` | Registra a venda e baixa o estoque |
| GET | `/v1/vendas/{id}` | Detalhe da venda |
| DELETE | `/v1/vendas/{id}` | Estorno: devolve o estoque e apaga a venda |
| GET | `/v1/caixa/resumo` | Totais do dia e produtos agrupados |
| POST | `/v1/caixa/fechamento` | Fecha o caixa do dia |
| GET | `/v1/relatorios/produtos` | Venda x custo, margem, estoque e valor total do estoque |

**Não ficam expostos:** a tabela `configuracoes` (token do Telegram), a importação via Selenium (`importar.php`) e o scan remoto por arquivo.

## Receber chaves do app Android (NF-e/NFC-e)

O app envia somente a chave de acesso (44 dígitos) ou a URL do QR Code. A API grava na fila `notas_recebidas` (criada automaticamente no SQLite) e devolve o status. A importação dos itens continua no PC, pelo `importar.php`, porque a consulta à SEFA depende de captcha.

```bash
# Chave pura (também aceita chave formatada com espaços, pontos ou traços)
curl -X POST -H "X-API-Key: $K" -H "Content-Type: application/json" \
     -d '{"chave":"26260199999999000191650010000001231123456780","origem":"android"}' \
     "$B/notas"

# URL do QR Code: a chave é extraída do parâmetro p
curl -X POST -H "X-API-Key: $K" -H "Content-Type: application/json" \
     -d '{"url":"https://app.sefa.pa.gov.br/consulta-nfce/#/consulta?p=26260199999999000191650010000001231123456780|2|1|1|1"}' \
     "$B/notas"

# Fila de pendentes
curl -H "X-API-Key: $K" "$B/notas/recebidas?status=pendente"

# Marcar como importada (o importar.php faz isso sozinho ao terminar)
curl -X PATCH -H "X-API-Key: $K" -H "Content-Type: application/json" \
     -d '{"status":"importada","mensagem":"Importada pelo importar.php"}' \
     "$B/notas/recebidas/1"
```

Resposta (201 na primeira vez; 200 se a chave já estava na fila):

```json
{
  "data": {
    "id": 1,
    "chave": "26260199999999000191650010000001231123456780",
    "tipo": "nfce",
    "status": "pendente",
    "origem": "android",
    "mensagem": null,
    "recebida_em": "2026-11-20T14:30:00-03:00",
    "processada_em": null,
    "ja_recebida": false
  }
}
```

- **Status:** `pendente` → `processando` → `importada` (ou `erro`, com `mensagem`).
- **Tipo:** detectado pela chave (posições 21-22): modelo `55` = `nfe`, modelo `65` = `nfce`. Modelos desconhecidos entram como `desconhecido`.
- **Duplicidade:** a mesma chave não é gravada duas vezes; reenviar devolve `200` com `ja_recebida: true`.
- **Já importada:** se a chave já existe em `compras`, entra direto como `importada`.
- **Fluxo no PC:** rode `php importar.php`; ele lista as chaves pendentes, você consulta a nota na SEFA e, ao final, a chave é marcada como importada automaticamente.
- **NF-e (modelo 55):** a API registra a chave, mas o `importar.php` atual consulta NFC-e (modelo 65) no portal da SEFA-PA. Para importar NF-e é preciso um fluxo equivalente no portal de NF-e.

### Consulta e modificação pelo app

O app usa os mesmos endpoints autenticados para ler e alterar o sistema:

| Objetivo | Endpoint |
|---|---|
| Listar/buscar produtos e estoque | `GET /v1/produtos`, `GET /v1/produtos/codigo/{ean}`, `GET /v1/produtos/{id}` |
| Alterar preço/código de barras | `PATCH /v1/produtos/{id}` |
| Entrada, saída ou ajuste de estoque | `POST /v1/produtos/{id}/movimentacoes` |
| Histórico de compras e notas importadas | `GET /v1/compras`, `GET /v1/notas/{chave}` |
| Pesquisa de preços | `GET /v1/precos/estatisticas`, `/v1/precos/historico`, `/v1/precos/melhores` |
| Registrar/estornar venda e fechar caixa | `POST /v1/vendas`, `DELETE /v1/vendas/{id}`, `POST /v1/caixa/fechamento` |
| Relatório de margem e valor do estoque | `GET /v1/relatorios/produtos` |

> Use HTTPS no app. A chave vai no header `X-API-Key`; em rede pública, HTTP sem TLS expõe a chave e os dados.

## Exemplos com curl

```bash
K="sua-chave"
B="http://my_mercado.test/api/v1"

# Produtos com estoque que contêm "arroz"
curl -H "X-API-Key: $K" "$B/produtos?busca=arroz&com_estoque=1"

# Produto pelo código de barras
curl -H "X-API-Key: $K" "$B/produtos/codigo/7891234567895"

# Alterar preço de venda
curl -X PATCH -H "X-API-Key: $K" -H "Content-Type: application/json" \
     -d '{"preco_venda": 3.49}' "$B/produtos/4"

# Entrada de 12 unidades num lote com validade
curl -X POST -H "X-API-Key: $K" -H "Content-Type: application/json" \
     -d '{"operacao":"entrada","quantidade":12,"validade":"2027-03-31"}' "$B/produtos/4/movimentacoes"

# Compras de setembro, da mais barata para a mais cara
curl -H "X-API-Key: $K" "$B/compras?data_inicio=2026-09-01&data_fim=2026-09-30&order_by=preco&order_dir=asc"

# Registrar uma venda
curl -X POST -H "X-API-Key: $K" -H "Content-Type: application/json" \
     -d '{"itens":[{"produto_id":4,"quantidade":2}],"valor_recebido":10}' "$B/vendas"

# Estornar a venda 21
curl -X DELETE -H "X-API-Key: $K" "$B/vendas/21"

# Resumo e fechamento do caixa
curl -H "X-API-Key: $K" "$B/caixa/resumo?data=2026-10-20"
curl -X POST -H "X-API-Key: $K" -H "Content-Type: application/json" -d '{"data":"2026-10-20"}' "$B/caixa/fechamento"
```

> No PowerShell, use `curl.exe` (o `curl` do PowerShell é um alias de `Invoke-WebRequest`) ou `Invoke-RestMethod`.

## Exemplos com fetch() (JavaScript)

```js
const API = 'http://my_mercado.test/api/v1';
const KEY = 'sua-chave';

async function api(caminho, { method = 'GET', body } = {}) {
  const resp = await fetch(API + caminho, {
    method,
    headers: { 'X-API-Key': KEY, ...(body && { 'Content-Type': 'application/json' }) },
    body: body && JSON.stringify(body),
  });
  if (resp.status === 204) return null;
  const json = await resp.json();
  if (!resp.ok) {
    // json.error.details traz o erro de cada campo (422)
    throw Object.assign(new Error(json.error.message), json.error);
  }
  return json;
}

// Listar produtos
const { data: produtos, meta } = await api('/produtos?busca=arroz&per_page=20');

// Vender
try {
  const { data: venda } = await api('/vendas', {
    method: 'POST',
    body: { itens: [{ produto_id: 4, quantidade: 2 }], valor_recebido: 10 },
  });
  console.log(`Total ${venda.total} | Troco ${venda.troco}`);
} catch (e) {
  console.error(e.message, e.details);
}

// Lotes vencendo nos próximos 15 dias
const { data: vencendo } = await api('/estoque/vencendo?dias=15');
```

## Testes

Os dois scripts rodam sobre uma **cópia** do `meus_precos.db`. O banco real não é alterado.

```bash
# Testes de ponta a ponta da API (sucesso e erro de cada endpoint)
php api/tests/api_test.php

# Regressão das telas antigas (api_estoque.php, gestao_estoque.php, vendas.php):
# grava as respostas das ações AJAX e o estado final do banco. Compare antes e depois de mudanças.
php api/tests/legado_regressao.php antes.json
# ...alterações...
php api/tests/legado_regressao.php depois.json
diff antes.json depois.json
```

## Estrutura

```
api/
  index.php             front controller: rotas, CORS, autenticação, tratamento de erros
  bootstrap.php         autoloader + config (também usado pelas telas antigas)
  .htaccess             URLs limpas; bloqueia src/, logs/, tests/ e config
  config.example.php    modelo de configuração (config.php fica fora do git)
  openapi.yaml          documentação OpenAPI 3.1
  src/
    Database.php  Request.php  Response.php  Router.php  Auth.php
    Validator.php  Paginacao.php  Format.php  Logger.php  ApiException.php  Config.php
    Services/     regras de negócio (EstoqueService, ProdutoService, CompraService, VendaService)
    Controllers/  um por recurso
  tests/
    api_test.php  legado_regressao.php  requests.http  lib.php
```

As telas `gestao_estoque.php`, `vendas.php` e `api_estoque.php` usam os mesmos Services para movimentar estoque (FIFO), gravar código de barras, registrar e estornar vendas e fechar o caixa. Uma regra alterada no Service vale para as telas e para a API.

## Observações sobre os dados

- **Datas em UTC.** `vendas.data_venda` é gravada em UTC (`CURRENT_TIMESTAMP` do SQLite). A API converte para o fuso local na saída. O filtro `?data=` usa `date(data_venda)`, a mesma regra da tela de vendas, para os números baterem. Vendas feitas depois das 21h (horário de Brasília) aparecem no dia seguinte, tanto na tela quanto na API.
- **Datas de emissão inválidas.** 80 registros de `compras.data_emissao` têm valores numéricos (ex.: `1`, `5`) em vez de data. A API devolve `null` nesses casos.
- **Lote sem validade.** É gravado com validade vazia e aparece como `validade: null` e `situacao: "sem_validade"`. Na baixa FIFO ele é consumido primeiro, como no sistema original.
- **Validade `0001-01-01`.** Alguns lotes têm essa validade digitada e aparecem como `vencido` no endpoint de vencimentos, igual ao alerta do Telegram.
