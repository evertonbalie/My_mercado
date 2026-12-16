# My_mercado — API REST (Laravel)

API JSON do My_mercado para o app Android: produtos e estoque por lote, compras, preços, vendas, caixa e fila de notas fiscais. Usa o mesmo banco das telas antigas (`../meus_precos.db`).

## Documentação

**No navegador** (Apache do Laragon; em outro aparelho, troque `localhost` pelo IP do PC):

- Documentação: http://localhost/My_mercado/laravel-api/public/docs
- Swagger interativo: http://localhost/My_mercado/laravel-api/public/docs/swagger

**Arquivos:**

- [docs/API.md](docs/API.md): todos os endpoints, com parâmetros, exemplos reais de requisição e resposta, testes que cobrem cada um e guia de integração Android
- [docs/openapi.yaml](docs/openapi.yaml): especificação OpenAPI (abra no [Swagger Editor](https://editor.swagger.io))
- [docs/requests.http](docs/requests.http): requisições prontas para a extensão REST Client do VS Code

## Início rápido

```bash
# 1. Crie o administrador do painel (pede a senha duas vezes)
php artisan admin:criar seu@email.com --nome="Seu Nome"

# 2. Entre no painel e crie um token para o app
#    http://localhost/My_mercado/laravel-api/public/admin

# 3. Teste
curl http://localhost/My_mercado/laravel-api/public/api/v1/health
curl -H "Authorization: Bearer SEU_TOKEN" http://localhost/My_mercado/laravel-api/public/api/v1/produtos

# ou servidor embutido
php artisan serve --host=0.0.0.0 --port=8000
```

O token aparece uma única vez no painel. No painel também dá para rotacionar e revogar tokens e ver a auditoria.

## Testes

```bash
# Painel e tokens (PHPUnit, bancos em memória), dentro de laravel-api/
php artisan test

# Endpoints, de ponta a ponta, da raiz do projeto (My_mercado/), sobre uma cópia do banco
API_ALVO=laravel php api/tests/api_test.php
```

## Atualizar a documentação

O `docs/API.md` é gerado. Edite o texto em `docs/gerador/modelo.md` e rode, dentro de `laravel-api/`:

```bash
php docs/gerador/gerar.php
```

O gerador chama cada endpoint sobre uma cópia do banco, insere as respostas reais e confere se todos os testes da suíte estão documentados.
