<?php

namespace App\Http\Controllers;

use App\Services\HealthCheckService;
use Illuminate\Http\JsonResponse;

/**
 * Readiness HTTP (DOS-006 / DTC-003).
 *
 * `/up` permanece como liveness do framework. Este endpoint só responde 200
 * quando banco e fila estão disponíveis; caso contrário responde 503 sem expor
 * mensagens internas (o detalhe fica no comando `monitoria:health`).
 */
class HealthController extends Controller
{
    public function __invoke(HealthCheckService $health): JsonResponse
    {
        $checks = $health->readiness();
        $ready = true;

        foreach ($checks as $check) {
            if (! $check['ok']) {
                $ready = false;
                break;
            }
        }

        return response()->json([
            'ready' => $ready,
            'checks' => array_map(
                static fn (array $check): array => ['name' => $check['name'], 'ok' => $check['ok']],
                $checks
            ),
        ], $ready ? 200 : 503);
    }
}
