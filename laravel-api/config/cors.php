<?php

// Mesma política da API antiga: qualquer origem pode chamar /api/* (o app Android não usa CORS,
// mas o navegador sim). Em produção, troque '*' pelos domínios permitidos.
return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => ['*'],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Content-Type', 'X-API-Key', 'Authorization'],
    'exposed_headers' => [],
    'max_age' => 86400,
    'supports_credentials' => false,
];
