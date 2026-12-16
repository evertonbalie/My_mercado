<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Cria um administrador do painel, ou troca a senha de um existente.
 *   php artisan admin:criar seu@email --nome="Seu Nome"
 * A senha é pedida no terminal (não fica no histórico do shell).
 */
final class CriarAdmin extends Command
{
    protected $signature = 'admin:criar {email : E-mail de login} {--nome=Administrador : Nome exibido no painel}';

    protected $description = 'Cria um administrador do painel da API ou redefine a senha dele';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $senha = (string) $this->secret('Senha (mínimo 10 caracteres, com letras e números)');
        $confirmacao = (string) $this->secret('Repita a senha');

        $v = Validator::make(
            ['email' => $email, 'senha' => $senha, 'senha_confirmation' => $confirmacao],
            [
                'email' => ['required', 'email'],
                'senha' => ['required', 'confirmed', Password::min(10)->letters()->numbers()],
            ],
            ['senha.confirmed' => 'As senhas não conferem.'],
        );
        if ($v->fails()) {
            foreach ($v->errors()->all() as $erro) {
                $this->error($erro);
            }

            return self::FAILURE;
        }

        $existe = User::where('email', $email)->exists();
        User::updateOrCreate(['email' => $email], ['name' => (string) $this->option('nome'), 'password' => $senha]);

        $this->info($existe ? "Senha de {$email} redefinida." : "Administrador {$email} criado.");
        $this->line('Acesse: ' . url('admin'));

        return self::SUCCESS;
    }
}
