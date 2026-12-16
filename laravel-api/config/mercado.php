<?php

// Configurações específicas da API do My_mercado.
return [
    // Chaves ESTÁTICAS com acesso total, separadas por vírgula (API_KEYS=chave1,chave2).
    // Use só em testes e automações locais. Para apps, crie tokens no painel /admin:
    // eles têm validade, permissões, registro de uso e podem ser revogados.
    'api_keys' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('API_KEYS', ''))
    ))),

    // Requisições por minuto, por token (ou por IP sem token).
    'rate_limit' => (int) env('API_RATE_LIMIT', 120),

    // true mostra a mensagem real nos erros 500. Mantenha false fora do ambiente local.
    'debug' => (bool) env('API_DEBUG', false),

    // Páginas /docs e /docs/swagger. false = respondem 404.
    'docs' => (bool) env('API_DOCS', true),
];
