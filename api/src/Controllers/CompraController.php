<?php
namespace Api\Controllers;

use Api\ApiException;
use Api\Format;
use Api\Paginacao;
use Api\Request;
use Api\Response;
use Api\Services\CompraService;
use Api\Validator;

final class CompraController extends Controller
{
    /** GET /v1/compras?produto=&local=&chave=&codigo_barras=&data_inicio=&data_fim=&order_by=&order_dir=&page=&per_page= */
    public function index(Request $req): Response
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

        [$itens, $total] = (new CompraService($this->pdo))
            ->listar($filtros, $ordem, $direcao, $pag->porPagina, $pag->offset());

        return Response::paginado(array_map([$this, 'compraJson'], $itens), $pag, $total);
    }

    /** GET /v1/compras/{id} */
    public function show(Request $req, array $params): Response
    {
        $id = $this->idDaRota($params);
        $compra = (new CompraService($this->pdo))->porId($id);
        if (!$compra) {
            throw ApiException::naoEncontrado("Compra #{$id} não encontrada.");
        }
        return Response::ok($this->compraJson($compra));
    }

    /** GET /v1/notas/{chave} — itens de uma NFC-e agrupados */
    public function nota(Request $req, array $params): Response
    {
        $chave = preg_replace('/\D/', '', $params['chave'] ?? '');
        if (strlen($chave) !== 44) {
            throw ApiException::validacao(['chave' => 'A chave da NFC-e deve ter 44 dígitos.']);
        }

        $itens = (new CompraService($this->pdo))->itensDaNota($chave);
        if (!$itens) {
            throw ApiException::naoEncontrado("Nota {$chave} não encontrada.");
        }

        $itensJson = array_map([$this, 'compraJson'], $itens);
        $primeiro = $itens[0];

        return Response::ok([
            'chave' => $chave,
            'numero_nota' => Format::texto($primeiro['numero_nota']),
            'local' => Format::texto($primeiro['local']),
            'data_emissao' => Format::dataHoraLocal($primeiro['data_emissao']),
            'data_importacao' => Format::dataHoraLocal($primeiro['data_importacao']),
            'quantidade_itens' => count($itensJson),
            'valor_total' => round(array_sum(array_map(fn($i) => $i['valor_total'] ?? $i['preco'] ?? 0, $itensJson)), 2),
            'url_consulta' => 'https://app.sefa.pa.gov.br/consulta-nfce/#/consulta?chave=' . $chave,
            'itens' => $itensJson,
        ]);
    }
}
