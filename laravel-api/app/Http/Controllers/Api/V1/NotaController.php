<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Services\NotaService;
use App\Support\ApiResponse;
use App\Support\Format;
use App\Support\Paginacao;
use App\Support\Validator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class NotaController extends ApiController
{
    /**
     * POST /api/v1/notas
     * Corpo: {"chave": "44 dígitos"} ou {"url": "URL do QR Code"}.
     * Aceita também formulário. Responde 201 na primeira vez e 200 nas seguintes.
     */
    public function receber(Request $req): JsonResponse
    {
        $corpo = $this->corpo($req);
        $v = new Validator($corpo);
        $origem = $v->texto('origem', max: 50);

        $bruto = $corpo['chave'] ?? $corpo['url'] ?? $corpo['qrcode'] ?? null;
        if ($bruto === null || (is_string($bruto) && trim($bruto) === '')) {
            $v->erro('chave', 'Envie a chave de 44 dígitos ou a URL do QR Code.');
            $v->validar();
        }
        if (! is_string($bruto) && ! is_int($bruto)) {
            $v->erro('chave', 'Deve ser um texto.');
            $v->validar();
        }

        $chave = NotaService::extrairChave((string) $bruto);
        if ($chave === null) {
            $v->erro('chave', 'Chave de acesso inválida. Envie os 44 dígitos ou a URL do QR Code.');
        }
        $v->validar();

        $resultado = (new NotaService)->receber($chave, $origem ?? 'app');
        $data = $this->notaRecebidaJson($resultado['registro']) + ['ja_recebida' => ! $resultado['novo']];

        return $resultado['novo'] ? ApiResponse::criado($data) : ApiResponse::ok($data);
    }

    /** GET /api/v1/notas/recebidas?status=&tipo=&page=&per_page= */
    public function index(Request $req): JsonResponse
    {
        $v = new Validator($req->query());
        $status = $v->enum('status', NotaService::STATUS);
        $tipo = $v->enum('tipo', NotaService::TIPOS);
        $pag = Paginacao::daQuery($v);
        $v->validar();

        $notas = new NotaService;
        [$itens, $total] = $notas->listar($status, $tipo, $pag->porPagina, $pag->offset());

        return ApiResponse::paginado(
            array_map(fn ($n) => $this->notaRecebidaJson($n), $itens),
            $pag,
            $total,
            ['pendentes' => $notas->contarPorStatus('pendente')]
        );
    }

    /** GET /api/v1/notas/recebidas/{id} */
    public function show(string $id): JsonResponse
    {
        $idInt = $this->idDaRota($id);
        $registro = (new NotaService)->porId($idInt);
        if (! $registro) {
            throw ApiException::naoEncontrado("Chave recebida #{$idInt} não encontrada.");
        }

        return ApiResponse::ok($this->notaRecebidaJson($registro));
    }

    /** PATCH /api/v1/notas/recebidas/{id}  {status, mensagem?} */
    public function atualizar(Request $req, string $id): JsonResponse
    {
        $idInt = $this->idDaRota($id);
        $v = new Validator($this->corpo($req));
        $status = $v->enum('status', NotaService::STATUS, obrigatorio: true);
        $mensagem = $v->texto('mensagem', max: 500);
        $v->validar();

        $registro = (new NotaService)->atualizarStatus($idInt, $status, $mensagem);
        if (! $registro) {
            throw ApiException::naoEncontrado("Chave recebida #{$idInt} não encontrada.");
        }

        return ApiResponse::ok($this->notaRecebidaJson($registro));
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
