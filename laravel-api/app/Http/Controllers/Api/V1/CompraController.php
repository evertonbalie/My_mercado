<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Services\CompraService;
use App\Support\ApiResponse;
use App\Support\Format;
use App\Support\Paginacao;
use App\Support\Validator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CompraController extends ApiController
{
    /** GET /api/v1/compras?produto=&local=&chave=&codigo_barras=&data_inicio=&data_fim=&order_by=&order_dir=&page=&per_page= */
    public function index(Request $req): JsonResponse
    {
        $v = new Validator($req->query());
        $filtros = [
            'produto' => $v->texto('produto', max: 100),
            'local' => $v->texto('local', max: 100),
            'chave' => $v->texto('chave', max: 60),
            'codigo_barras' => $v->codigoBarras('codigo_barras'),
            'data_inicio' => $v->data('data_inicio'),
            'data_fim' => $v->data('data_fim'),
        ];
        $ordem = $v->enum('order_by', CompraService::ORDENACAO, padrao: 'data_emissao');
        $direcao = $v->enum('order_dir', ['asc', 'desc'], padrao: 'desc');
        $pag = Paginacao::daQuery($v);
        if ($filtros['data_inicio'] && $filtros['data_fim'] && $filtros['data_inicio'] > $filtros['data_fim']) {
            $v->erro('data_fim', 'Deve ser igual ou posterior a data_inicio.');
        }
        $v->validar();

        [$itens, $total] = (new CompraService)
            ->listar($filtros, $ordem, $direcao, $pag->porPagina, $pag->offset());

        return ApiResponse::paginado(array_map(fn ($c) => $this->compraJson($c), $itens), $pag, $total);
    }

    /** GET /api/v1/compras/{id} */
    public function show(string $id): JsonResponse
    {
        $idInt = $this->idDaRota($id);
        $compra = (new CompraService)->porId($idInt);
        if (! $compra) {
            throw ApiException::naoEncontrado("Compra #{$idInt} não encontrada.");
        }

        return ApiResponse::ok($this->compraJson($compra));
    }

    /** GET /api/v1/notas/{chave} — itens de uma NFC-e agrupados */
    public function nota(string $chave): JsonResponse
    {
        $chave = preg_replace('/\D/', '', $chave);
        if (strlen($chave) !== 44) {
            throw ApiException::validacao(['chave' => 'A chave da NFC-e deve ter 44 dígitos.']);
        }

        $itens = (new CompraService)->itensDaNota($chave);
        if (! $itens) {
            throw ApiException::naoEncontrado("Nota {$chave} não encontrada.");
        }

        $itensJson = array_map(fn ($c) => $this->compraJson($c), $itens);
        $primeiro = $itens[0];

        return ApiResponse::ok([
            'chave' => $chave,
            'numero_nota' => Format::texto($primeiro['numero_nota']),
            'local' => Format::texto($primeiro['local']),
            'data_emissao' => Format::dataHoraLocal($primeiro['data_emissao']),
            'data_importacao' => Format::dataHoraLocal($primeiro['data_importacao']),
            'quantidade_itens' => count($itensJson),
            'valor_total' => round(array_sum(array_map(fn ($i) => $i['valor_total'] ?? $i['preco'] ?? 0, $itensJson)), 2),
            'url_consulta' => 'https://app.sefa.pa.gov.br/consulta-nfce/#/consulta?chave=' . $chave,
            'itens' => $itensJson,
        ]);
    }
}
