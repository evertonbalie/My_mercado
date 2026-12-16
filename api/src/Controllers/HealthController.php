<?php
namespace Api\Controllers;

use Api\Request;
use Api\Response;

final class HealthController extends Controller
{
    /** GET /v1/health (público) */
    public function show(Request $req): Response
    {
        $this->pdo->query('SELECT 1')->fetchColumn();
        return Response::ok([
            'status' => 'ok',
            'versao' => 'v1',
            'banco' => 'ok',
            'hora_servidor' => date(DATE_ATOM),
        ]);
    }
}
