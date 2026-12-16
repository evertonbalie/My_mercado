<?php

namespace Tests\Feature;

use App\Models\Auditoria;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** Painel /admin: login, criação, rotação e revogação de tokens, auditoria. */
class PainelAdminTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['email' => 'admin@teste.com', 'password' => 'SenhaForte123']);
    }

    public function test_visitante_e_redirecionado_para_o_login(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/login')->assertOk()->assertSee('Entrar no painel');
    }

    public function test_login_com_senha_errada_falha_e_fica_na_auditoria(): void
    {
        $this->admin();

        $this->from('/admin/login')
            ->post('/admin/login', ['email' => 'admin@teste.com', 'password' => 'errada'])
            ->assertRedirect('/admin/login')
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseHas('auditoria', ['acao' => 'login_falhou', 'detalhe' => 'admin@teste.com']);
    }

    public function test_login_bloqueia_apos_cinco_tentativas_mesmo_com_a_senha_certa(): void
    {
        $this->freezeTime();
        $this->admin();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/login', ['email' => 'admin@teste.com', 'password' => 'errada']);
        }

        $this->post('/admin/login', ['email' => 'admin@teste.com', 'password' => 'SenhaForte123'])
            ->assertSessionHasErrors(['email' => 'Muitas tentativas. Tente novamente em 60 segundos.']);
        $this->assertGuest();
    }

    public function test_login_correto_abre_o_painel(): void
    {
        $this->admin();

        $this->post('/admin/login', ['email' => 'admin@teste.com', 'password' => 'SenhaForte123'])
            ->assertRedirect('/admin');

        $this->assertAuthenticated();
        $this->get('/admin')->assertOk()->assertSee('Gerenciamento da API');
        $this->assertDatabaseHas('auditoria', ['acao' => 'login']);
    }

    public function test_logout_encerra_a_sessao(): void
    {
        $this->actingAs($this->admin())->post('/admin/logout')->assertRedirect('/admin/login');
        $this->assertGuest();
    }

    public function test_cria_token_mostra_uma_unica_vez_e_guarda_so_o_hash(): void
    {
        $this->actingAs($this->admin());

        $resposta = $this->post('/admin/tokens', ['nome' => 'App Android', 'permissoes' => ['leitura'], 'validade' => '90']);
        $resposta->assertRedirect('/admin')->assertSessionHas('token_novo');

        $valor = session('token_novo')['valor'];
        [$id, $segredo] = explode('|', $valor, 2);
        $this->assertStringStartsWith('mmk_', $segredo);

        $token = PersonalAccessToken::findOrFail($id);
        $this->assertSame(hash('sha256', $segredo), $token->token);
        $this->assertNotSame($segredo, $token->token);
        $this->assertSame(['leitura'], $token->abilities);
        $this->assertEqualsWithDelta(90, now()->diffInDays($token->expires_at), 0.01);

        // Aparece na página logo depois da criação...
        $this->get('/admin')->assertSee($valor);
        // ...e nunca mais
        $this->get('/admin')->assertDontSee($valor)->assertSee('App Android');

        $this->assertDatabaseHas('auditoria', ['acao' => 'token_criado']);
    }

    public function test_token_sem_expiracao_e_com_as_duas_permissoes(): void
    {
        $this->actingAs($this->admin())
            ->post('/admin/tokens', ['nome' => 'Integração', 'permissoes' => ['escrita', 'leitura'], 'validade' => 'nunca']);

        $token = PersonalAccessToken::firstOrFail();
        $this->assertNull($token->expires_at);
        $this->assertSame(['leitura', 'escrita'], $token->abilities);
    }

    public function test_criacao_valida_os_campos(): void
    {
        $this->actingAs($this->admin())
            ->post('/admin/tokens', ['nome' => '', 'permissoes' => [], 'validade' => '999'])
            ->assertSessionHasErrors(['nome', 'permissoes', 'validade']);

        $this->post('/admin/tokens', ['nome' => 'X', 'permissoes' => ['admin'], 'validade' => '30'])
            ->assertSessionHasErrors('permissoes.0');

        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_revogar_apaga_o_token(): void
    {
        $user = $this->admin();
        $token = $user->createToken('Celular perdido', ['leitura'])->accessToken;

        $this->actingAs($user)->delete("/admin/tokens/{$token->id}")
            ->assertRedirect('/admin')->assertSessionHas('status');

        $this->assertModelMissing($token);
        $this->assertDatabaseHas('auditoria', ['acao' => 'token_revogado']);
    }

    public function test_rotacionar_troca_o_token_e_mantem_nome_permissoes_e_duracao(): void
    {
        $user = $this->admin();
        $antigo = $user->createToken('App caixa', ['leitura', 'escrita'], now()->addDays(30))->accessToken;

        $this->actingAs($user)->post("/admin/tokens/{$antigo->id}/rotacionar")
            ->assertRedirect('/admin')->assertSessionHas('token_novo');

        $this->assertModelMissing($antigo);
        $novo = PersonalAccessToken::firstOrFail();
        $this->assertNotSame($antigo->id, $novo->id);
        $this->assertSame('App caixa', $novo->name);
        $this->assertSame(['leitura', 'escrita'], $novo->abilities);
        $this->assertEqualsWithDelta(30, now()->diffInDays($novo->expires_at), 0.01);
        $this->assertDatabaseHas('auditoria', ['acao' => 'token_rotacionado']);
    }

    public function test_remover_expirados_mantem_os_validos(): void
    {
        $user = $this->admin();
        $valido = $user->createToken('Válido', ['leitura'], now()->addDay())->accessToken;
        $expirado = $user->createToken('Velho', ['leitura'], now()->subDay())->accessToken;

        $this->actingAs($user)->delete('/admin/tokens-expirados')->assertRedirect('/admin');

        $this->assertModelExists($valido);
        $this->assertModelMissing($expirado);
    }

    public function test_acoes_de_token_exigem_login(): void
    {
        $token = $this->admin()->createToken('X')->accessToken;

        $this->post('/admin/tokens', ['nome' => 'Y', 'permissoes' => ['leitura'], 'validade' => '30'])->assertRedirect('/admin/login');
        $this->delete("/admin/tokens/{$token->id}")->assertRedirect('/admin/login');
        $this->assertModelExists($token);
    }

    public function test_comando_admin_criar_cria_e_redefine_senha(): void
    {
        $this->artisan('admin:criar', ['email' => 'Dono@Mercado.com', '--nome' => 'Dono'])
            ->expectsQuestion('Senha (mínimo 10 caracteres, com letras e números)', 'Mercado2026x')
            ->expectsQuestion('Repita a senha', 'Mercado2026x')
            ->expectsOutputToContain('Administrador dono@mercado.com criado.')
            ->assertSuccessful();

        $this->post('/admin/login', ['email' => 'dono@mercado.com', 'password' => 'Mercado2026x'])->assertRedirect('/admin');

        $this->artisan('admin:criar', ['email' => 'dono@mercado.com'])
            ->expectsQuestion('Senha (mínimo 10 caracteres, com letras e números)', 'NovaSenha2027')
            ->expectsQuestion('Repita a senha', 'NovaSenha2027')
            ->expectsOutputToContain('Senha de dono@mercado.com redefinida.')
            ->assertSuccessful();
        $this->assertSame(1, User::count());
    }

    public function test_comando_admin_criar_recusa_senha_fraca_ou_diferente(): void
    {
        $this->artisan('admin:criar', ['email' => 'a@b.com'])
            ->expectsQuestion('Senha (mínimo 10 caracteres, com letras e números)', 'curta1')
            ->expectsQuestion('Repita a senha', 'curta1')
            ->assertFailed();

        $this->artisan('admin:criar', ['email' => 'a@b.com'])
            ->expectsQuestion('Senha (mínimo 10 caracteres, com letras e números)', 'Mercado2026x')
            ->expectsQuestion('Repita a senha', 'Mercado2026y')
            ->expectsOutputToContain('As senhas não conferem.')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_auditoria_nunca_guarda_o_valor_do_token(): void
    {
        $this->actingAs($this->admin())
            ->post('/admin/tokens', ['nome' => 'App', 'permissoes' => ['leitura'], 'validade' => '30']);
        [, $segredo] = explode('|', session('token_novo')['valor'], 2);

        foreach (Auditoria::all() as $registro) {
            $this->assertStringNotContainsString($segredo, (string) $registro->detalhe);
        }
    }
}
