@extends('admin.layout')

@section('titulo', 'Painel')

@php
    $nomesAcoes = [
        'login' => 'Login', 'logout' => 'Logout', 'login_falhou' => 'Login falhou',
        'token_criado' => 'Token criado', 'token_rotacionado' => 'Token rotacionado',
        'token_revogado' => 'Token revogado', 'tokens_expirados_removidos' => 'Expirados removidos',
    ];
    $ativos = $tokens->filter(fn ($t) => ! $t->expires_at || $t->expires_at->isFuture())->count();
    $expirados = $tokens->count() - $ativos;
@endphp

@section('conteudo')
    <h1>Gerenciamento da API</h1>

    @if (session('token_novo'))
        <div class="alerta alerta-ok">
            <strong>Token "{{ session('token_novo')['nome'] }}" criado.</strong>
            Copie agora: por segurança, <strong>ele não será mostrado de novo</strong> (no banco fica só o hash).
            <div class="token-novo">
                <input id="token-novo" type="text" readonly value="{{ session('token_novo')['valor'] }}" onclick="this.select()">
                <button type="button" class="btn" onclick="copiarToken(this)">Copiar</button>
            </div>
            <span class="suave">Use no app: <code>Authorization: Bearer &lt;token&gt;</code> (ou <code>X-API-Key: &lt;token&gt;</code>).</span>
        </div>
    @endif

    @if (session('status'))
        <div class="alerta alerta-ok">{{ session('status') }}</div>
    @endif

    @if ($config['chaves_estaticas'] > 0)
        <div class="alerta alerta-aviso">
            Há {{ $config['chaves_estaticas'] }} chave(s) estática(s) em <code>API_KEYS</code> no <code>.env</code>, com acesso total e sem expiração.
            Use só em testes; para apps, prefira os tokens abaixo e deixe <code>API_KEYS</code> vazio.
        </div>
    @endif

    <div class="cards">
        <div class="card"><span>Banco do mercado</span>
            <b>@if ($status['banco']) <span class="selo selo-ok">online</span> @else <span class="selo selo-erro">indisponível</span> @endif</b></div>
        <div class="card"><span>Tokens ativos</span><b>{{ $ativos }}</b></div>
        <div class="card"><span>Produtos</span><b>{{ $status['produtos'] ?? '—' }}</b></div>
        <div class="card"><span>Notas pendentes do app</span><b>{{ $status['notas_pendentes'] ?? '—' }}</b></div>
        <div class="card"><span>Vendas hoje</span><b>{{ $status['vendas_hoje'] ?? '—' }}</b></div>
    </div>

    <section>
        <h2>Novo token</h2>
        <form method="POST" action="{{ route('admin.tokens.store') }}">
            @csrf
            <div class="linha">
                <div>
                    <label for="nome">Nome (aplicativo ou aparelho)</label>
                    <input id="nome" type="text" name="nome" value="{{ old('nome') }}" maxlength="100" required placeholder="Ex.: App Android - celular do caixa">
                    @error('nome') <div class="erro-campo">{{ $message }}</div> @enderror
                </div>
                <div class="opcoes">
                    <label style="display:block;font-weight:600">Permissões</label>
                    @php $marcadas = old('permissoes', ['leitura']); @endphp
                    <label><input type="checkbox" name="permissoes[]" value="leitura" @checked(in_array('leitura', $marcadas))> Leitura (GET)</label>
                    <label><input type="checkbox" name="permissoes[]" value="escrita" @checked(in_array('escrita', $marcadas))> Escrita (POST/PATCH/DELETE)</label>
                    @error('permissoes') <div class="erro-campo">{{ $message }}</div> @enderror
                </div>
                <div>
                    <label for="validade">Validade</label>
                    <select id="validade" name="validade">
                        @foreach (\App\Http\Controllers\Admin\TokenController::VALIDADES as $valor => $texto)
                            <option value="{{ $valor }}" @selected(old('validade', '90') === (string) $valor)>{{ $texto }}</option>
                        @endforeach
                    </select>
                </div>
                <div><button type="submit" class="btn btn-primario">Criar token</button></div>
            </div>
            <p class="suave" style="margin-bottom:0">
                Boa prática: um token por aparelho ou aplicativo, só com as permissões necessárias e com validade.
                Se um aparelho for perdido, revogue só o token dele.
            </p>
        </form>
    </section>

    <section>
        <div style="display:flex;justify-content:space-between;align-items:center">
            <h2>Tokens</h2>
            @if ($expirados > 0)
                <form method="POST" action="{{ route('admin.tokens.expirados') }}" data-confirmar="Remover {{ $expirados }} token(s) expirado(s)?">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn">Remover {{ $expirados }} expirado(s)</button>
                </form>
            @endif
        </div>

        @if ($tokens->isEmpty())
            <p class="suave">Nenhum token criado ainda.</p>
        @else
            <table>
                <thead>
                    <tr><th>Nome</th><th>Permissões</th><th>Situação</th><th>Criado</th><th>Último uso</th><th>Expira</th><th></th></tr>
                </thead>
                <tbody>
                    @foreach ($tokens as $t)
                        @php
                            $expirado = $t->expires_at && $t->expires_at->isPast();
                            $venceLogo = ! $expirado && $t->expires_at && $t->expires_at->lt(now()->addDays(7));
                        @endphp
                        <tr>
                            <td><strong>{{ $t->name }}</strong><br><span class="suave mono">#{{ $t->id }} · por {{ $t->tokenable?->name ?? '—' }}</span></td>
                            <td>
                                @foreach ($t->abilities as $p)
                                    <span class="selo selo-neutro">{{ $p === '*' ? 'tudo' : $p }}</span>
                                @endforeach
                            </td>
                            <td>
                                @if ($expirado) <span class="selo selo-erro">expirado</span>
                                @elseif ($venceLogo) <span class="selo selo-aviso">vence em breve</span>
                                @else <span class="selo selo-ok">ativo</span>
                                @endif
                            </td>
                            <td>{{ $t->created_at->format('d/m/Y H:i') }}</td>
                            <td>{{ $t->last_used_at ? $t->last_used_at->diffForHumans() : 'nunca' }}</td>
                            <td>{{ $t->expires_at ? $t->expires_at->format('d/m/Y') : 'sem expiração' }}</td>
                            <td>
                                <div class="acoes">
                                    <form method="POST" action="{{ route('admin.tokens.rotacionar', $t->id) }}"
                                          data-confirmar="Gerar um token novo para &quot;{{ $t->name }}&quot;? O atual deixa de funcionar na hora.">
                                        @csrf
                                        <button type="submit" class="btn" title="Gera um token novo e revoga este">Rotacionar</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.tokens.destroy', $t->id) }}"
                                          data-confirmar="Revogar &quot;{{ $t->name }}&quot;? Os apps que o usam passam a receber 401.">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn btn-perigo">Revogar</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>

    <section>
        <h2>Configuração</h2>
        <table>
            <tr><th style="width:240px">URL base da API</th><td><code>{{ $config['url_api'] }}</code> <span class="suave">(no celular, troque <code>localhost</code> pelo IP do PC)</span></td></tr>
            <tr><th>Limite de requisições</th><td>{{ $config['limite'] }} por minuto, por token <span class="suave">(<code>API_RATE_LIMIT</code>; acima disso a API responde 429)</span></td></tr>
            <tr><th>Prefixo dos tokens</th><td><code>{{ $config['prefixo'] !== '' ? $config['prefixo'] : '(nenhum)' }}</code> <span class="suave">(<code>SANCTUM_TOKEN_PREFIX</code>; facilita detectar tokens vazados)</span></td></tr>
            <tr><th>Documentação pública</th><td>{{ $config['docs'] ? 'ativada' : 'desativada' }} <span class="suave">(<code>API_DOCS</code>)</span></td></tr>
            <tr><th>Chaves estáticas</th><td>{{ $config['chaves_estaticas'] }} <span class="suave">(<code>API_KEYS</code>)</span></td></tr>
        </table>
        <p class="suave" style="margin-bottom:0">Para mudar, edite <code>laravel-api/.env</code> e rode <code>php artisan config:clear</code>.</p>
    </section>

    <section>
        <h2>Auditoria (últimas 30 ações)</h2>
        @if ($auditoria->isEmpty())
            <p class="suave">Nenhuma ação registrada.</p>
        @else
            <table>
                <thead><tr><th>Quando</th><th>Ação</th><th>Detalhe</th><th>Usuário</th><th>IP</th></tr></thead>
                <tbody>
                    @foreach ($auditoria as $a)
                        <tr>
                            <td>{{ $a->created_at->format('d/m/Y H:i:s') }}</td>
                            <td>{{ $nomesAcoes[$a->acao] ?? $a->acao }}</td>
                            <td>{{ $a->detalhe }}</td>
                            <td>{{ $a->user?->name ?? '—' }}</td>
                            <td class="mono">{{ $a->ip }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>

    <script>
        // Confirmação lida de data-confirmar (texto puro), sem montar JavaScript com dados do banco
        document.querySelectorAll('form[data-confirmar]').forEach((form) => {
            form.addEventListener('submit', (e) => { if (!confirm(form.dataset.confirmar)) e.preventDefault(); });
        });

        function copiarToken(botao) {
            const campo = document.getElementById('token-novo');
            const ok = () => { botao.textContent = 'Copiado!'; setTimeout(() => botao.textContent = 'Copiar', 2000); };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(campo.value).then(ok);
            } else {
                // Fora de HTTPS/localhost o navegador bloqueia a Clipboard API
                campo.select();
                document.execCommand('copy');
                ok();
            }
        }
    </script>
@endsection
