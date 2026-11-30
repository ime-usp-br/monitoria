<?php

namespace App\Http\Controllers;

use App\Http\Requests\MakeReportRequest;
use App\Jobs\GenerateReportPdf;
use App\Models\ReportGeneration;
use App\Models\SchoolTerm;
use App\Services\AuditLogger;
use App\Services\Reports\ReportGraphService;
use App\Services\Reports\ReportPdfCache;
use App\Services\Reports\ReportPdfRenderer;
use App\Services\Reports\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportController extends Controller
{
    public function __construct(
        private ReportService $reportService,
        private ReportGraphService $graphService,
        private ReportPdfCache $cache,
        private ReportPdfRenderer $renderer,
    ) {
    }

    public function index()
    {
        if (!Gate::allows('gerar relatorio')) {
            abort(403);
        }

        $schoolterms = SchoolTerm::all();

        return view('reports.index', compact('schoolterms'));
    }

    public function make(MakeReportRequest $request)
    {
        if (!Gate::allows('gerar relatorio')) {
            abort(403);
        }

        $validated = $request->validated();
        $schoolterm = SchoolTerm::findOrFail($validated['periodoId']);

        $generation = ReportGeneration::create([
            'type' => ReportGeneration::TYPE_REPORT,
            'status' => ReportGeneration::STATUS_GENERATING,
            'school_term_id' => $schoolterm->getKey(),
            'requested_by_user_id' => Auth::id(),
            'disk' => 'local',
            'file_name' => 'relatorio.pdf',
        ]);

        GenerateReportPdf::dispatch($generation->getKey());

        return $this->generationPayload($generation, ReportGeneration::STATUS_GENERATING);
    }

    public function generation(ReportGeneration $generation): JsonResponse
    {
        if (!Gate::allows('gerar relatorio')) {
            abort(403);
        }

        $this->assertReportGeneration($generation);

        return $this->generationPayload($generation->refresh());
    }

    public function download(ReportGeneration $generation): BinaryFileResponse|JsonResponse
    {
        if (!Gate::allows('gerar relatorio')) {
            abort(403);
        }

        $this->assertReportGeneration($generation);

        if ($generation->isFailed()) {
            return response()->json([
                'status' => false,
                'state' => ReportGeneration::STATUS_ERROR,
                'estado' => ReportGeneration::STATUS_ERROR,
                'message' => $generation->error_message ?: 'Não foi possível gerar o relatório.',
            ], 409);
        }

        $absolutePath = $generation->absolutePath();

        if (! $generation->isReady() || $absolutePath === null || ! File::exists($absolutePath)) {
            return response()->json([
                'status' => true,
                'state' => ReportGeneration::STATUS_GENERATING,
                'estado' => ReportGeneration::STATUS_GENERATING,
                'generation' => $generation->getKey(),
                'id' => $generation->getKey(),
                'status_url' => route('reports.generation', $generation),
                'download_url' => route('reports.download', $generation),
                'message' => 'O relatório ainda está sendo gerado.',
            ], 409);
        }

        $schoolterm = SchoolTerm::find($generation->school_term_id);

        if ($schoolterm) {
            app(AuditLogger::class)->reportDownloaded($schoolterm);
        }

        return response()->file($absolutePath, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.($generation->file_name ?: 'relatorio.pdf').'"',
        ]);
    }

    private function assertReportGeneration(ReportGeneration $generation): void
    {
        if ($generation->type !== ReportGeneration::TYPE_REPORT) {
            abort(404);
        }

        $user = Auth::user();

        if (! $user) {
            abort(403);
        }

        $ownsGeneration = (int) $generation->requested_by_user_id === (int) $user->getKey();

        if (! $ownsGeneration && ! $user->hasAnyRole(['Administrador', 'Secretaria'])) {
            abort(403);
        }
    }

    private function generationPayload(ReportGeneration $generation, ?string $state = null): JsonResponse
    {
        $state ??= $generation->status;

        return response()->json([
            'status' => $state !== ReportGeneration::STATUS_ERROR,
            'state' => $state,
            'estado' => $state,
            'generation' => $generation->getKey(),
            'id' => $generation->getKey(),
            'status_url' => route('reports.generation', $generation),
            'download_url' => route('reports.download', $generation),
            'message' => match ($state) {
                ReportGeneration::STATUS_READY => 'Relatório pronto para download.',
                ReportGeneration::STATUS_ERROR => $generation->error_message ?: 'Não foi possível gerar o relatório.',
                default => 'Relatório em geração.',
            },
        ]);
    }

    public function external(Request $request): JsonResponse
    {
        $version = (string) config('monitoria.report.external_version', 'v1');
        $legacyRoute = $request->routeIs('reports.external');

        $bearer = $request->bearerToken();
        $queryToken = $request->query('token');
        $queryToken = is_string($queryToken) ? $queryToken : null;

        $bearerOnly = (bool) config('monitoria.report.external_bearer_only');
        $allowQueryToken = (bool) config('monitoria.report.external_allow_query_token');

        // Em produção o padrão é Bearer obrigatório. O token em query só
        // continua aceito quando a janela de depreciação é habilitada
        // explicitamente (PND-008), emitindo `Sunset` na resposta.
        if (app()->environment('production') && ! $allowQueryToken) {
            $bearerOnly = true;
        }

        if (filled($bearer)) {
            $slot = $this->matchExternalToken($bearer);

            if ($slot === null) {
                $this->logExternalCredential($request, 'bearer', 'none', false);

                return $this->externalError($version, 'invalid_token', 'Token incorreto.', 401, $legacyRoute);
            }

            $credential = ['type' => 'bearer', 'slot' => $slot];
        } elseif (filled($queryToken)) {
            if ($bearerOnly) {
                $this->logExternalCredential($request, 'query', 'none', false);

                return $this->externalError(
                    $version,
                    'bearer_required',
                    'Autenticação via Authorization: Bearer é obrigatória.',
                    401,
                    $legacyRoute
                );
            }

            $slot = $this->matchExternalToken($queryToken);

            if ($slot === null) {
                $this->logExternalCredential($request, 'query', 'none', false);

                return $this->externalError($version, 'invalid_token', 'Token incorreto.', 401, $legacyRoute);
            }

            $credential = ['type' => 'query', 'slot' => $slot];
        } else {
            return $this->externalError($version, 'missing_token', 'Não foi encontrado o token.', 401, $legacyRoute);
        }

        $this->logExternalCredential($request, $credential['type'], $credential['slot'], true);

        $usedQueryCredential = $credential['type'] === 'query';
        $emitDeprecation = $legacyRoute || $usedQueryCredential;

        if ($usedQueryCredential) {
            Log::notice('external_report.query_token_deprecated', [
                'sunset' => (string) config('monitoria.report.external_sunset', ''),
                'ip' => $request->ip(),
            ]);
        }

        $ano = $request->query('ano');
        $ano = is_scalar($ano) ? (string) $ano : '';

        $periodo = $request->query('periodo');
        $periodo = is_scalar($periodo) ? (string) $periodo : '';

        if ($ano === '') {
            return $this->externalError($version, 'missing_year', 'Não foi encontrado o ano.', 422, $emitDeprecation);
        }

        if (! is_numeric($ano) || (int) $ano < 1900 || (int) $ano > 2100) {
            return $this->externalError($version, 'invalid_year', 'O ano deve ser um inteiro entre 1900 e 2100.', 422, $emitDeprecation);
        }

        if ($periodo === '') {
            return $this->externalError($version, 'missing_period', 'Não foi encontrado o periodo.', 422, $emitDeprecation);
        }

        if (! in_array($periodo, ['1', '2'], true)) {
            return $this->externalError($version, 'invalid_period', 'O periodo deve ser 1 ou 2.', 422, $emitDeprecation);
        }

        $periodLabel = $periodo === '1' ? '1° Semestre' : '2° Semestre';

        $semestre = SchoolTerm::where('year', (int) $ano)
            ->where('period', $periodLabel)
            ->first();

        if (! $semestre) {
            return $this->externalError(
                $version,
                'term_not_found',
                'Não foi encontrado um semestre que atenda sua busca.',
                404,
                $emitDeprecation
            );
        }

        try {
            $pdf = $this->cache->remember((int) $semestre->getKey(), 'external', function () use ($semestre) {
                $this->graphService->generate($semestre);
                $data = $this->reportService->forTerm($semestre);

                return $this->renderer->render('reports.latex-external', $data);
            });
        } catch (\Throwable $exception) {
            Log::error('Falha ao gerar os gráficos do relatório externo.', [
                'periodo' => $semestre->getKey(),
                'exception' => $exception->getMessage(),
            ]);

            return $this->externalError(
                $version,
                'report_generation_failed',
                'Não foi possível gerar o relatório externo.',
                500,
                $emitDeprecation
            );
        }

        return $this->externalResponse([
            'contract_version' => $version,
            'status' => true,
            'message' => 'Relatório gerado com sucesso.',
            'data' => [
                'report' => base64_encode($pdf),
                'school_term_id' => $semestre->getKey(),
                'ano' => (int) $ano,
                'periodo' => (int) $periodo,
            ],
            'error' => null,
        ], 200, $emitDeprecation);
    }

    /**
     * Aceita a credencial primária e a credencial de rotação (dupla
     * credencial) e devolve qual slot casou.
     */
    private function matchExternalToken(string $provided): ?string
    {
        $candidates = [
            'primary' => (string) config('services.external_report.token'),
            'next' => (string) config('services.external_report.next_token'),
        ];

        foreach ($candidates as $slot => $expected) {
            if ($expected !== '' && hash_equals($expected, $provided)) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * Telemetria de uso por credencial (DTC-009): permite medir a adoção de
     * Bearer antes de desligar o token em query.
     */
    private function logExternalCredential(Request $request, string $type, string $slot, bool $accepted): void
    {
        Log::info('external_report.credential_used', [
            'credential' => $type,
            'slot' => $slot,
            'accepted' => $accepted,
            'route' => $request->route() ? $request->route()->getName() : null,
            'ip' => $request->ip(),
        ]);
    }

    private function externalError(
        string $version,
        string $code,
        string $message,
        int $status,
        bool $emitDeprecation
    ): JsonResponse {
        return $this->externalResponse([
            'contract_version' => $version,
            'status' => false,
            'message' => $message,
            'data' => null,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $status, $emitDeprecation);
    }

    /**
     * Envelope único de sucesso e erro. A forma do JSON nunca muda: o estado
     * vive em `status`, o conteúdo em `data` e a falha em `error`.
     *
     * @param  array<string, mixed>  $payload
     */
    private function externalResponse(array $payload, int $status, bool $emitDeprecation): JsonResponse
    {
        $response = response()->json($payload, $status);

        if ($emitDeprecation) {
            $response->headers->set('Deprecation', 'true');

            $sunset = trim((string) config('monitoria.report.external_sunset', ''));

            if ($sunset !== '') {
                $response->headers->set('Sunset', $sunset);
            }
        }

        return $response;
    }
}
