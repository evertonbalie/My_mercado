<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>API do My_mercado — Swagger</title>
    <link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5/swagger-ui.css">
    <style>
        body { margin: 0; font-family: -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
        nav { display: flex; gap: 20px; align-items: center; padding: 12px 24px; background: #24292f; }
        nav strong { color: #fff; margin-right: auto; }
        nav a { color: #e6edf3; text-decoration: none; font-size: 14px; }
        .aviso { margin: 16px auto 0; max-width: 1400px; padding: 10px 20px; background: #fff8c5; border: 1px solid #d4a72c; border-radius: 6px; font-size: 14px; }
    </style>
</head>
<body>
    <nav>
        <strong>API My_mercado</strong>
        <a href="{{ url('docs') }}">Documentação</a>
        <a href="{{ url('docs/swagger') }}">Swagger</a>
        <a href="{{ url('docs/openapi.yaml') }}">openapi.yaml</a>
        <a href="{{ url('docs/requests.http') }}">requests.http</a>
    </nav>
    <div class="aviso">
        Clique em <strong>Authorize</strong> e cole a chave (<code>API_KEYS</code> do <code>.env</code>) para usar o <strong>Try it out</strong>.
        As chamadas POST, PATCH e DELETE alteram o <strong>banco real</strong>.
    </div>
    <div id="swagger-ui"></div>
    <script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js" crossorigin></script>
    <script>
        window.ui = SwaggerUIBundle({
            url: @json($spec),
            dom_id: '#swagger-ui',
            deepLinking: true,
            persistAuthorization: true,
        });
    </script>
</body>
</html>
