<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PersonalDataExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Área "Meus Dados" do titular autenticado (DOS-012 / RGN-013 / CTN-018).
 *
 * A exportação é sempre derivada do usuário da sessão; não existe parâmetro
 * de `codpes`/`student_id` que permita exportar dados de terceiros.
 */
class PersonalDataController extends Controller
{
    public function show(): View
    {
        return view('privacy.meus-dados');
    }

    public function export(
        Request $request,
        PersonalDataExporter $exporter,
        AuditLogger $auditLogger
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $data = $exporter->forUser($user);

        $auditLogger->personalDataExported($user, array_keys($data));

        $document = preg_replace('/[^0-9A-Za-z_-]/', '', (string) $user->codpes);

        if ($document === null || $document === '') {
            $document = (string) $user->getKey();
        }

        return response()->json($data, 200, [
            'Content-Disposition' => 'attachment; filename="meus-dados-'.$document.'.json"',
        ]);
    }
}
