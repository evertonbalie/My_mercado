@extends('admin.layout')

@section('titulo', 'Entrar')

@section('conteudo')
    <section style="max-width: 400px; margin: 40px auto;">
        <h1>Entrar no painel</h1>

        <form method="POST" action="{{ url('admin/login') }}">
            @csrf
            <p>
                <label for="email">E-mail</label>
                <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
                @error('email') <div class="erro-campo">{{ $message }}</div> @enderror
            </p>
            <p>
                <label for="password">Senha</label>
                <input id="password" type="password" name="password" required autocomplete="current-password">
                @error('password') <div class="erro-campo">{{ $message }}</div> @enderror
            </p>
            <p class="opcoes">
                <label><input type="checkbox" name="lembrar" value="1"> Manter conectado</label>
            </p>
            <button type="submit" class="btn btn-primario" style="width:100%">Entrar</button>
        </form>

        <p class="suave" style="margin-top:16px">
            Sem acesso? No PC do servidor, dentro de <code>laravel-api</code>, rode
            <code>php artisan admin:criar seu@email</code>.
        </p>
    </section>
@endsection
