<?php

namespace App\Http\Controllers\Admin;

use App\Models\Auditoria;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

final class PainelController extends Controller
{
    public function index(): View
    {
        return view('admin.painel', [
            'status' => $this->status(),
            'tokens' => PersonalAccessToken::query()->with('tokenable')->latest()->get(),
            'auditoria' => Auditoria::query()->with('user')->latest('id')->limit(30)->get(),
            'config' => [
                'url_api' => url('api/v1'),
                'limite' => (int) config('mercado.rate_limit'),
                'docs' => (bool) config('mercado.docs'),
                'chaves_estaticas' => count((array) config('mercado.api_keys')),
                'prefixo' => (string) config('sanctum.token_prefix'),
            ],
        ]);
    }

    /** Números do banco do mercado. Se o banco estiver indisponível, a página abre mesmo assim. */
    private function status(): array
    {
        try {
            $db = DB::connection('mercado');
            $db->selectOne('SELECT 1');
            $pendentes = $db->selectOne("SELECT COUNT(*) AS n FROM sqlite_master WHERE type = 'table' AND name = 'notas_recebidas'")->n
                ? (int) $db->selectOne("SELECT COUNT(*) AS n FROM notas_recebidas WHERE status = 'pendente'")->n
                : 0;

            return [
                'banco' => true,
                'produtos' => (int) $db->selectOne('SELECT COUNT(*) AS n FROM estoque_produtos')->n,
                'notas_pendentes' => $pendentes,
                // Mesma regra de GET /v1/vendas: date(data_venda) comparado com a data local
                'vendas_hoje' => (int) $db->selectOne('SELECT COUNT(*) AS n FROM vendas WHERE date(data_venda) = ?', [date('Y-m-d')])->n,
            ];
        } catch (Throwable) {
            return ['banco' => false, 'produtos' => null, 'notas_pendentes' => null, 'vendas_hoje' => null];
        }
    }
}
