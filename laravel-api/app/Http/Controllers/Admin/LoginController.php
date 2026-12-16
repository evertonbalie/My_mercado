<?php

namespace App\Http\Controllers\Admin;

use App\Models\Auditoria;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class LoginController extends Controller
{
    private const TENTATIVAS = 5;

    public function form(): View
    {
        return view('admin.login');
    }

    public function entrar(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        // Bloqueia força bruta: 5 tentativas por e-mail + IP; libera 60 s após a última
        $chave = Str::transliterate(Str::lower($dados['email']) . '|' . $request->ip());
        if (RateLimiter::tooManyAttempts($chave, self::TENTATIVAS)) {
            $segundos = RateLimiter::availableIn($chave);
            throw ValidationException::withMessages([
                'email' => "Muitas tentativas. Tente novamente em {$segundos} segundos.",
            ]);
        }

        if (! Auth::attempt($dados, $request->boolean('lembrar'))) {
            RateLimiter::hit($chave, 60);
            Auditoria::registrar('login_falhou', $dados['email']);
            throw ValidationException::withMessages(['email' => 'E-mail ou senha incorretos.']);
        }

        RateLimiter::clear($chave);
        $request->session()->regenerate(); // evita fixação de sessão
        Auditoria::registrar('login');

        return redirect()->intended(route('admin.painel'));
    }

    public function sair(Request $request): RedirectResponse
    {
        Auditoria::registrar('logout');
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
