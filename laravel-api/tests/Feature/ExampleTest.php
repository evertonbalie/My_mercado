<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Rotas públicas: raiz e documentação. */
class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_raiz_leva_ao_painel(): void
    {
        $this->get('/')->assertRedirect('admin');
    }

    public function test_documentacao_publica(): void
    {
        $this->get('/docs')->assertOk()->assertSee('API REST do My_mercado');
        $this->get('/docs/openapi.yaml')->assertOk()->assertSee('openapi: 3.1.0');
    }

    public function test_documentacao_pode_ser_desativada(): void
    {
        config(['mercado.docs' => false]);

        $this->get('/docs')->assertNotFound();
        $this->get('/docs/swagger')->assertNotFound();
    }
}
