<?php
// Copie para config.php e ajuste. O config.php fica fora do git (contém a API key).
return [
    // Caminho do banco SQLite. A variável de ambiente MERCADO_DB_PATH tem prioridade (usada nos testes).
    'db_path' => getenv('MERCADO_DB_PATH') ?: dirname(__DIR__) . '/meus_precos.db',

    // Chaves aceitas no header X-API-Key ou Authorization: Bearer <chave>.
    // Gere uma com: php -r "echo bin2hex(random_bytes(24));"
    'api_keys' => [],

    // Origens liberadas para CORS. ['*'] libera qualquer origem.
    'cors_origins' => ['*'],

    'timezone' => 'America/Sao_Paulo',

    // true mostra a mensagem da exceção nos erros 500. Mantenha false em produção.
    'debug' => false,

    'log_dir' => __DIR__ . '/logs',
];
