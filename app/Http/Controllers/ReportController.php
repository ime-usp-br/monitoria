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
        $bearerOnly = (bool) config('monitoria.report.external_bearer_only');
        $bearer = $request->bearerToken();
        $queryToken = $request->input('token');

        if ($bearerOnly && empty($bearer)) {
            return $this->error('Autenticação via Authorization: Bearer é obrigatória.', 401);
        }

        $token = $bearer ?: $queryToken;

        if (empty($token)) {
            return $this->error('Não foi encontrado o token.', 401);
        }

        $expectedToken = (string) config('services.external_report.token');

        if (! hash_equals($expectedToken, (string) $token)) {
            return $this->error('Token incorreto.', 401);
        }

        if (! $bearer && $queryToken) {
            Log::notice('Token do relatório externo enviado na URL; use Authorization: Bearer.', [
                'ip' => $request->ip(),
            ]);
        }

        $ano = $request->query('ano');
        $periodo = $request->query('periodo');

        if ($ano === null || $ano === '') {
            return $this->error('Não foi encontrado o ano.', 422);
        }

        if (! is_numeric($ano) || (int) $ano < 1900 || (int) $ano > 2100) {
            return $this->error('O ano deve ser um inteiro entre 1900 e 2100.', 422);
        }

        if ($periodo === null || $periodo === '') {
            return $this->error('Não foi encontrado o periodo.', 422);
        }

        if (! in_array((string) $periodo, ['1', '2'], true)) {
            return $this->error('O periodo deve ser 1 ou 2.', 422);
        }

        $periodLabel = (string) $periodo === '1' ? '1° Semestre' : '2° Semestre';

        $semestre = SchoolTerm::where('year', (int) $ano)
            ->where('period', $periodLabel)
            ->first();

        if (! $semestre) {
            return $this->error('Não foi encontrado um semestre que atenda sua busca.', 404);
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

            return $this->error('Não foi possível gerar o relatório externo.', 500);
        }

        return response()->json([
            'status' => true,
            'message' => 'Relatório gerado com sucesso.',
            'report' => base64_encode($pdf),
        ]);
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => $message,
        ], $status);
    }
}
