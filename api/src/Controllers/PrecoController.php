<?php
namespace Api\Controllers;

use Api\Format;
use Api\Request;
use Api\Response;
use Api\Services\CompraService;
use Api\Validator;

/**
 * Pesquisa de preços de custo (mesma busca da tela index.php, por trecho do nome).
 */
final class PrecoController extends Controller
{
    /** GET /v1/precos/estatisticas?produto= */
    public function estatisticas(Request $req): Response
    {
        $termo = $this->termo($req);
        $e = (new CompraService($this->pdo))->estatisticas($termo);

        return Response::ok([
            'produto' => $termo,
            'minimo' => Format::dinheiro($e['minimo']),
            'media' => Format::dinheiro($e['media']),
            'maximo' => Format::dinheiro($e['maximo']),
            'quantidade_registros' => (int) $e['qtd'],
        ]);
    }

    /** GET /v1/precos/historico?produto= */
    public function historico(Request $req): Response
    {
        $termo = $this->termo($req);
        $itens = array_map(fn($h) => [
            'compra_id' => (int) $h['id'],
            'produto' => $h['produto'],
            'preco' => Format::dinheiro($h['preco']),
            'local' => Format::texto($h['local']),
            'data_emissao' => Format::dataHoraLocal($h['data_emissao']),
            'data_importacao' => Format::dataHoraLocal($h['data_importacao']),
        ], (new CompraService($this->pdo))->historico($termo));

        return Response::ok($itens, ['produto' => $termo, 'total' => count($itens)]);
    }

    /** GET /v1/precos/melhores?produto=&limit=10 */
    public function melhores(Request $req): Response
    {
        $v = new Validator($req->query());
        $termo = $v->texto('produto', obrigatorio: true, min: 2, max: 100);
        $limite = $v->inteiro('limit', min: 1, max: 50, padrao: 10);
        $v->validar();

        $itens = (new CompraService($this->pdo))->melhoresPrecos($termo, $limite);
        return Response::ok(array_map([$this, 'compraJson'], $itens), ['produto' => $termo, 'limit' => $limite]);
    }

    private function termo(Request $req): string
    {
        $v = new Validator($req->query());
        $termo = $v->texto('produto', obrigatorio: true, min: 2, max: 100);
        $v->validar();
        return $termo;
    }
}
