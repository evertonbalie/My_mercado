<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>API do My_mercado — Documentação</title>
    <style>
        :root { --borda: #d0d7de; --fundo-codigo: #f6f8fa; --texto: #1f2328; --link: #0969da; --suave: #59636e; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 16px/1.6 -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: var(--texto); background: #fff; }
        nav { position: sticky; top: 0; z-index: 10; display: flex; gap: 20px; align-items: center; padding: 12px 24px; background: #24292f; }
        nav strong { color: #fff; margin-right: auto; }
        nav a { color: #e6edf3; text-decoration: none; font-size: 14px; }
        nav a:hover { text-decoration: underline; }
        main { max-width: 980px; margin: 0 auto; padding: 24px 24px 80px; }
        h1, h2 { border-bottom: 1px solid var(--borda); padding-bottom: .3em; }
        h1, h2, h3, h4 { scroll-margin-top: 64px; line-height: 1.25; margin-top: 1.6em; }
        h4 { font-size: 1.1em; font-family: ui-monospace, Consolas, monospace; }
        a { color: var(--link); }
        code { font: 85%/1.45 ui-monospace, Consolas, "Liberation Mono", monospace; background: var(--fundo-codigo); padding: .2em .4em; border-radius: 6px; }
        pre { background: var(--fundo-codigo); border: 1px solid var(--borda); border-radius: 6px; padding: 14px 16px; overflow: auto; max-height: 520px; }
        pre code { background: none; padding: 0; font-size: 13px; }
        table { border-collapse: collapse; display: block; overflow: auto; margin: 1em 0; }
        th, td { border: 1px solid var(--borda); padding: 6px 13px; text-align: left; vertical-align: top; }
        th { background: var(--fundo-codigo); }
        tr:nth-child(2n) td { background: #fbfcfd; }
        blockquote { margin: 1em 0; padding: 0 1em; color: var(--suave); border-left: .25em solid var(--borda); }
        hr { border: 0; border-top: 1px solid var(--borda); margin: 2em 0; }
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
    <main>
        {!! $conteudo !!}
    </main>
</body>
</html>
