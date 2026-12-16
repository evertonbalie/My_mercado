<?php
namespace Api\Controllers;

use Api\ApiException;
use Api\Format;
use Api\Paginacao;
use Api\Request;
use Api\Response;
use Api\Services\NotaService;
use Api\Validator;

final class NotaController extends Controller
{
    /**
     * POST /v1/notas
     * Corpo: {"chave": "44 dígitos"} ou {"url": "URL do QR Code"}.
     * Aceita também formulário. Responde 201 na primeira vez e 200 nas seguintes.
     */
    public function receber(Request $req): Response
    {
        $corpo = $req->corpo();
        $v = new Validator($corpo);
        $origem = $v->texto('origem', max: 50);

        $bruto = $corpo['chave'] ?? $corpo['url'] ?? $corpo['qrcode'] ?? null;
        if ($bruto === null || (is_string($bruto) && trim($bruto) === '')) {
            $v->erro('chave', 'Envie a chave de 44 dígitos ou a URL do QR Code.');
            $v->validar();
        }
        if (!is_string($bruto) && !is_int($bruto)) {
            $v->erro('chave', 'Deve ser um texto.');
            $v->validar();
        }

        $chave = NotaService::extrairChave((string) $bruto);
        if ($chave === null) {
            $v->erro('chave', 'Chave de acesso inválida. Envie os 44 dígitos ou a URL do QR Code.');
        }
        $v->validar();

        $resultado = (new NotaService($this->pdo))->receber($chave, $origem ?? 'app');
        $data = $this->notaRecebidaJson($resultado['registro']) + ['ja_recebida' => !$resultado['novo']];

        return $resultado['novo'] ? Response::criado($data) : Response::ok($data);
    }

    /** GET /v1/notas/recebidas?status=&tipo=&page=&per_page= */
    public function index(Request $req): Response
    {
        $v = new Validator($req->query());
        $status = $v->enum('status', NotaService::STATUS);
        $tipo = $v->enum('tipo', NotaService::TIPOS);
        $pag = Paginacao::daQuery($v);
        $v->validar();

        $notas = new NotaService($this->pdo);
        [$itens, $total] = $notas->listar($status, $tipo, $pag->porPagina, $pag->offset());

        return Response::paginado(
            array_map([$this, 'notaRecebidaJson'], $itens),
            $pag,
            $total,
            ['pendentes' => $notas->contarPorStatus('pendente')]
        );
    }

    /** GET /v1/notas/recebidas/{id} */
    public function show(Request $req, array $params): Response
    {
        $id = $this->idDaRota($params);
        $registro = (new NotaService($this->pdo))->porId($id);
        if (!$registro) {
            throw ApiException::naoEncontrado("Chave recebida #{$id} não encontrada.");
        }
        return Response::ok($this->notaRecebidaJson($registro));
    }

    /** PATCH /v1/notas/recebidas/{id}  {status, mensagem?} */
    public function atualizar(Request $req, array $params): Response
    {
        $id = $this->idDaRota($params);
        $v = new Validator($req->corpo());
        $status = $v->enum('status', NotaService::STATUS, obrigatorio: true);
        $mensagem = $v->texto('mensagem', max: 500);
        $v->validar();

        $registro = (new NotaService($this->pdo))->atualizarStatus($id, $status, $mensagem);
        if (!$registro) {
            throw ApiException::naoEncontrado("Chave recebida #{$id} não encontrada.");
        }
        return Response::ok($this->notaRecebidaJson($registro));
    }

    private function notaRecebidaJson(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'chave' => $r['chave'],
            'tipo' => $r['tipo'],
            'status' => $r['status'],
            'origem' => Format::texto($r['origem']),
            'mensagem' => Format::texto($r['mensagem']),
            'recebida_em' => Format::dataHoraUtc($r['recebida_em']),
            'processada_em' => Format::dataHoraUtc($r['processada_em']),
        ];
    }
}
