<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\ApiResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;

final class HealthController extends ApiController
{
    /** GET /api/v1/health (público) */
    public function show(): JsonResponse
    {
        DB::connection('mercado')->selectOne('SELECT 1');

        return ApiResponse::ok([
            'status' => 'ok',
            'versao' => 'v1',
            'banco' => 'ok',
            'hora_servidor' => date(DATE_ATOM),
        ]);
    }
}
