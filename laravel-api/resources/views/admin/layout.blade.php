<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('titulo', 'Painel') — API My_mercado</title>
    <style>
        :root { --borda: #d0d7de; --fundo: #f6f8fa; --texto: #1f2328; --suave: #59636e; --azul: #0969da; --verde: #1a7f37; --vermelho: #cf222e; --amarelo: #9a6700; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 15px/1.5 -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: var(--texto); background: var(--fundo); }
        nav { display: flex; gap: 20px; align-items: center; padding: 12px 24px; background: #24292f; }
        nav strong { color: #fff; margin-right: auto; }
        nav a, nav button { color: #e6edf3; text-decoration: none; font-size: 14px; background: none; border: 0; cursor: pointer; padding: 0; font-family: inherit; }
        nav a:hover, nav button:hover { text-decoration: underline; }
        main { max-width: 1180px; margin: 0 auto; padding: 24px; }
        h1 { font-size: 24px; margin: 0 0 16px; }
        h2 { font-size: 18px; margin: 0 0 12px; }
        section { background: #fff; border: 1px solid var(--borda); border-radius: 8px; padding: 20px; margin-bottom: 20px; }
        .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; margin-bottom: 20px; }
        .card { background: #fff; border: 1px solid var(--borda); border-radius: 8px; padding: 14px 16px; }
        .card span { display: block; color: var(--suave); font-size: 13px; }
        .card b { font-size: 22px; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th, td { text-align: left; padding: 8px 10px; border-bottom: 1px solid var(--borda); vertical-align: middle; }
        th { color: var(--suave); font-weight: 600; background: var(--fundo); }
        code, .mono { font-family: ui-monospace, Consolas, monospace; font-size: 13px; }
        code { background: var(--fundo); padding: 2px 5px; border-radius: 4px; }
        label { display: block; font-weight: 600; margin-bottom: 4px; font-size: 14px; }
        input[type=text], input[type=email], input[type=password], select { width: 100%; padding: 8px 10px; border: 1px solid var(--borda); border-radius: 6px; font: inherit; }
        .linha { display: grid; grid-template-columns: 2fr 1.4fr 1fr auto; gap: 16px; align-items: end; }
        .opcoes label { display: inline-flex; gap: 6px; font-weight: 400; margin-right: 14px; }
        .btn { display: inline-block; padding: 7px 14px; border-radius: 6px; border: 1px solid var(--borda); background: #fff; font: inherit; font-size: 14px; cursor: pointer; color: var(--texto); text-decoration: none; }
        .btn:hover { background: var(--fundo); }
        .btn-primario { background: var(--verde); border-color: var(--verde); color: #fff; }
        .btn-primario:hover { background: #116329; }
        .btn-perigo { color: var(--vermelho); }
        .btn-perigo:hover { background: #ffebe9; }
        .acoes { display: flex; gap: 6px; }
        .acoes form { margin: 0; }
        .alerta { padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; border: 1px solid; }
        .alerta-ok { background: #dafbe1; border-color: #4ac26b; }
        .alerta-aviso { background: #fff8c5; border-color: #d4a72c; }
        .alerta-erro { background: #ffebe9; border-color: #ff8182; }
        .token-novo { display: flex; gap: 8px; margin: 10px 0; }
        .token-novo input { flex: 1; font-family: ui-monospace, Consolas, monospace; font-size: 14px; padding: 8px 10px; border: 1px solid var(--borda); border-radius: 6px; background: #fff; }
        .selo { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; border: 1px solid; }
        .selo-ok { color: var(--verde); border-color: #4ac26b; background: #dafbe1; }
        .selo-aviso { color: var(--amarelo); border-color: #d4a72c; background: #fff8c5; }
        .selo-erro { color: var(--vermelho); border-color: #ff8182; background: #ffebe9; }
        .selo-neutro { color: var(--suave); border-color: var(--borda); background: var(--fundo); }
        .suave { color: var(--suave); font-size: 13px; }
        .erro-campo { color: var(--vermelho); font-size: 13px; margin-top: 4px; }
        @media (max-width: 800px) { .linha { grid-template-columns: 1fr; } table { display: block; overflow-x: auto; } }
    </style>
</head>
<body>
    <nav>
        <strong>API My_mercado</strong>
        @auth
            <a href="{{ route('admin.painel') }}">Painel</a>
        @endauth
        @if (config('mercado.docs'))
            <a href="{{ url('docs') }}">Documentação</a>
            <a href="{{ url('docs/swagger') }}">Swagger</a>
        @endif
        @auth
            <form method="POST" action="{{ route('logout') }}" style="margin:0">
                @csrf
                <button type="submit">Sair ({{ auth()->user()->name }})</button>
            </form>
        @endauth
    </nav>
    <main>
        @yield('conteudo')
    </main>
</body>
</html>
