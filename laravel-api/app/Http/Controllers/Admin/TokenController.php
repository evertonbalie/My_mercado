<?php

namespace App\Http\Controllers\Admin;

use App\Models\Auditoria;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Emissão, rotação e revogação de tokens da API (Laravel Sanctum).
 * O valor do token só existe em texto puro no momento da criação: é exibido uma vez e
 * no banco fica apenas o hash SHA-256.
 */
final class TokenController extends Controller
{
    public const PERMISSOES = ['leitura', 'escrita'];

    public const VALIDADES = ['30' => '30 dias', '90' => '90 dias', '180' => '180 dias', '365' => '1 ano', 'nunca' => 'Sem expiração'];

    public function store(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'nome' => ['required', 'string', 'max:100'],
            'permissoes' => ['required', 'array', 'min:1'],
            'permissoes.*' => ['string', Rule::in(self::PERMISSOES)],
            'validade' => ['required', Rule::in(array_keys(self::VALIDADES))],
        ], [
            'permissoes.required' => 'Escolha pelo menos uma permissão.',
        ]);

        $permissoes = array_values(array_intersect(self::PERMISSOES, $dados['permissoes']));
        $expira = $dados['validade'] === 'nunca' ? null : now()->addDays((int) $dados['validade']);
        $novo = $request->user()->createToken(trim($dados['nome']), $permissoes, $expira);

        Auditoria::registrar('token_criado', sprintf('#%d "%s" [%s] %s',
            $novo->accessToken->getKey(), $novo->accessToken->name, implode(', ', $permissoes),
            $expira ? 'expira em ' . $expira->format('d/m/Y') : 'sem expiração'));

        return $this->mostrarUmaVez($novo->plainTextToken, $novo->accessToken->name);
    }

    /** Emite um token novo com o mesmo nome, permissões e duração, e revoga o antigo. */
    public function rotacionar(Request $request, int $id): RedirectResponse
    {
        $antigo = PersonalAccessToken::findOrFail($id);
        $duracao = $antigo->expires_at ? max(1, (int) round($antigo->created_at->diffInDays($antigo->expires_at))) : null;

        $novo = DB::transaction(function () use ($request, $antigo, $duracao) {
            $novo = $request->user()->createToken($antigo->name, $antigo->abilities, $duracao ? now()->addDays($duracao) : null);
            $antigo->delete();

            return $novo;
        });

        Auditoria::registrar('token_rotacionado', sprintf('#%d → #%d "%s"', $id, $novo->accessToken->getKey(), $antigo->name));

        return $this->mostrarUmaVez($novo->plainTextToken, $antigo->name);
    }

    public function destroy(int $id): RedirectResponse
    {
        $token = PersonalAccessToken::findOrFail($id);
        $token->delete();
        Auditoria::registrar('token_revogado', sprintf('#%d "%s"', $id, $token->name));

        return redirect()->route('admin.painel')->with('status', "Token \"{$token->name}\" revogado. Os apps que o usavam passam a receber 401.");
    }

    public function removerExpirados(): RedirectResponse
    {
        $total = PersonalAccessToken::query()->where('expires_at', '<', now())->delete();
        Auditoria::registrar('tokens_expirados_removidos', "{$total} token(s)");

        return redirect()->route('admin.painel')->with('status', "{$total} token(s) expirado(s) removido(s).");
    }

    private function mostrarUmaVez(string $token, string $nome): RedirectResponse
    {
        // Flash: fica disponível só na próxima página (a sessão é criptografada: SESSION_ENCRYPT=true)
        return redirect()->route('admin.painel')->with('token_novo', ['valor' => $token, 'nome' => $nome]);
    }
}
