<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Autenticação da API por token (Sanctum): permissões, expiração, revogação e limite por minuto.
 * O banco do mercado está em memória (phpunit.xml). GET /notas/recebidas cria a própria tabela,
 * e PATCH /notas/recebidas/999 responde 404 depois de passar pela autenticação.
 */
class ApiTokenTest extends TestCase
{
    use RefreshDatabase;

    private const LER = '/api/v1/notas/recebidas';

    private const ESCREVER = '/api/v1/notas/recebidas/999';

    private function token(array $permissoes = ['leitura', 'escrita'], $expira = null): string
    {
        return User::factory()->create()->createToken('teste', $permissoes, $expira)->plainTextToken;
    }

    public function test_sem_token_responde_401(): void
    {
        $this->getJson(self::LER)->assertStatus(401)->assertJsonPath('error.code', 'nao_autorizado');
    }

    public function test_token_invalido_responde_401(): void
    {
        $this->withToken('1|mmk_falso')->getJson(self::LER)->assertStatus(401);
        $this->withToken('qualquer-coisa')->getJson(self::LER)->assertStatus(401);
    }

    public function test_token_valido_por_bearer_e_por_x_api_key(): void
    {
        $token = $this->token(['leitura']);

        $this->withToken($token)->getJson(self::LER)->assertOk()->assertJsonPath('meta.total', 0);
        $this->flushHeaders();
        $this->withHeader('X-API-Key', $token)->getJson(self::LER)->assertOk();
    }

    public function test_token_so_de_leitura_nao_pode_escrever(): void
    {
        $this->withToken($this->token(['leitura']))
            ->patchJson(self::ESCREVER, ['status' => 'erro'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'sem_permissao');
    }

    public function test_token_so_de_escrita_nao_pode_ler(): void
    {
        $this->withToken($this->token(['escrita']))->getJson(self::LER)->assertStatus(403);
    }

    public function test_token_de_escrita_passa_pela_autenticacao(): void
    {
        $this->withToken($this->token(['escrita']))
            ->patchJson(self::ESCREVER, ['status' => 'erro'])
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'nao_encontrado');
    }

    public function test_token_expirado_responde_401(): void
    {
        $token = $this->token(['leitura'], now()->addMinute());
        $this->travel(2)->minutes();

        $this->withToken($token)->getJson(self::LER)->assertStatus(401);
    }

    public function test_token_revogado_responde_401(): void
    {
        $user = User::factory()->create();
        $novo = $user->createToken('app', ['leitura']);
        $this->withToken($novo->plainTextToken)->getJson(self::LER)->assertOk();

        $novo->accessToken->delete();

        $this->withToken($novo->plainTextToken)->getJson(self::LER)->assertStatus(401);
    }

    public function test_registra_o_ultimo_uso(): void
    {
        $user = User::factory()->create();
        $novo = $user->createToken('app', ['leitura']);
        $this->assertNull($novo->accessToken->last_used_at);

        $this->withToken($novo->plainTextToken)->getJson(self::LER)->assertOk();

        $this->assertNotNull($novo->accessToken->fresh()->last_used_at);
    }

    public function test_limite_por_minuto_responde_429_com_retry_after(): void
    {
        config(['mercado.rate_limit' => 2]);
        $token = $this->token(['leitura']);

        $this->withToken($token)->getJson(self::LER)->assertOk()->assertHeader('X-RateLimit-Limit', '2');
        $this->withToken($token)->getJson(self::LER)->assertOk();
        $this->withToken($token)->getJson(self::LER)
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'muitas_requisicoes')
            ->assertHeader('Retry-After');
    }

    public function test_limite_e_contado_por_token(): void
    {
        config(['mercado.rate_limit' => 1]);
        $a = $this->token(['leitura']);
        $b = $this->token(['leitura']);

        $this->withToken($a)->getJson(self::LER)->assertOk();
        $this->withToken($a)->getJson(self::LER)->assertStatus(429);
        $this->withToken($b)->getJson(self::LER)->assertOk();
    }

    public function test_chave_estatica_do_env_tem_acesso_total(): void
    {
        config(['mercado.api_keys' => ['chave-de-teste']]);

        $this->withToken('chave-de-teste')->getJson(self::LER)->assertOk();
        $this->withToken('chave-de-teste')->patchJson(self::ESCREVER, ['status' => 'erro'])->assertStatus(404);
    }

    public function test_health_continua_publico(): void
    {
        $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('data.status', 'ok');
    }
}
