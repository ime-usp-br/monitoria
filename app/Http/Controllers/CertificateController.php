<?php

namespace App\Http\Controllers;

use App\Enums\SelectionStatus;
use App\Http\Requests\IndexCertificateRequest;
use App\Jobs\GenerateCertificatePdf;
use App\Models\ReportGeneration;
use App\Models\Selection;
use App\Models\Student;
use App\Models\SchoolTerm;
use App\Services\CertificateService;
use App\Services\SchoolTermLocator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Auth;
use Session;

class CertificateController extends Controller
{
    public function __construct(private CertificateService $certificateService)
    {
    }

    public function index(IndexCertificateRequest $request)
    {
        if(Auth::check()){
            $hasSelection = Selection::whereHas("student", function($query){$query->where("codpes",Auth::user()->codpes);})->get()->isNotEmpty();
            if(!Auth::user()->hasRole(["Aluno", "Secretaria", "Administrador"])){
                if(!$hasSelection){
                    abort(403);
                }
            }
        }else{
            return redirect("login");
        }

        $validated = $request->validated();
        $isManager = Auth::user()->hasRole(["Secretaria", "Administrador"]);
        $studentId = Student::where("codpes", Auth::user()->codpes)->value("id");

        if(isset($validated['periodoId'])){
            $schoolterm = SchoolTerm::find($validated['periodoId']);
        }else{
            $locator = app(SchoolTermLocator::class);
            $schoolterm = $locator->forStage('andamento')
                ?? $locator->forStage('encerrado')
                ?? SchoolTerm::getLatest();
        }

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $query = Selection::query()
            ->whereIn("sitatl", [SelectionStatus::Ativo->value, SelectionStatus::Concluido->value])
            ->with([
                'student',
                'schoolclass.schoolterm',
                'requisition.instructor',
                'certificateRequests',
            ])
            ->join('school_classes', 'school_classes.id', '=', 'selections.school_class_id')
            ->join('school_terms', 'school_terms.id', '=', 'school_classes.school_term_id')
            ->select('selections.*');

        if ($isManager) {
            $query->where('school_classes.school_term_id', $schoolterm->id)
                ->join('students', 'students.id', '=', 'selections.student_id')
                ->addSelect('students.nompes as student_name')
                ->orderBy('students.nompes');
        } else {
            $query->where('selections.student_id', $studentId)
                ->orderByDesc('school_terms.year')
                ->orderByDesc('school_terms.period');
        }

        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($query) use ($search) {
                $query->whereHas('student', function ($query) use ($search) {
                    $query->where('nompes', 'like', '%'.$search.'%')
                        ->orWhere('nome_social', 'like', '%'.$search.'%')
                        ->orWhere('codpes', 'like', $search.'%');
                })->orWhereHas('schoolclass', function ($query) use ($search) {
                    $query->where('coddis', 'like', '%'.$search.'%')
                        ->orWhere('codtur', 'like', '%'.$search.'%')
                        ->orWhere('nomdis', 'like', '%'.$search.'%');
                });
            });
        }

        $selections = $query->paginate(20)->withQueryString();

        if($selections->isEmpty()){
            Session::flash("alert-warning", "Você não realizou nenhuma monitoria.");
            return back();
        }

        return view('certificates.index', compact(['selections','schoolterm']));
    }

    public function request(Request $request, Selection $selection)
    {
        $this->authorizeRequest($selection);

        try {
            $certificateRequest = $this->certificateService->request($selection, Auth::user());
        } catch (ValidationException $exception) {
            Session::flash('alert-warning', $exception->errors()['certificate'][0] ?? 'Não foi possível solicitar o Atestado de Monitoria.');
            return back();
        }

        $message = $certificateRequest->isReissue()
            ? 'Sua solicitação de reemissão do Atestado de Monitoria foi registrada.'
            : 'Sua solicitação de Atestado de Monitoria foi registrada.';

        Session::flash(
            'alert-info',
            $message.' Protocolo: '.$certificateRequest->protocol
            .'. A Secretaria de Monitoria será notificada e o atestado, após validação no USP ASSINA, será enviado a você por e-mail.'
        );

        return back();
    }

    public function generate(Selection $selection)
    {
        $this->authorizeGenerate();

        try {
            // Valida a elegibilidade antes de enfileirar, para que estados
            // inelegíveis continuem retornando aviso imediato na interface.
            $this->certificateService->templateFor($selection);
            $filename = $this->certificateService->filenameFor($selection);
        } catch (ValidationException $exception) {
            Session::flash('alert-warning', $exception->errors()['certificate'][0] ?? 'Não foi possível gerar o Atestado de Monitoria.');
            return back();
        }

        $generation = ReportGeneration::create([
            'type' => ReportGeneration::TYPE_CERTIFICATE,
            'status' => ReportGeneration::STATUS_GENERATING,
            'selection_id' => $selection->getKey(),
            'school_term_id' => $selection->school_term_id,
            'requested_by_user_id' => Auth::id(),
            'disk' => 'local',
            'file_name' => $filename,
        ]);

        GenerateCertificatePdf::dispatch($generation->getKey());

        return $this->generationPayload($generation, ReportGeneration::STATUS_GENERATING);
    }

    public function generation(ReportGeneration $generation): JsonResponse
    {
        $this->authorizeGenerate();
        $this->assertCertificateGeneration($generation);

        return $this->generationPayload($generation->refresh());
    }

    public function download(ReportGeneration $generation): BinaryFileResponse|JsonResponse
    {
        $this->authorizeGenerate();
        $this->assertCertificateGeneration($generation);

        if ($generation->isFailed()) {
            return response()->json([
                'status' => false,
                'state' => ReportGeneration::STATUS_ERROR,
                'estado' => ReportGeneration::STATUS_ERROR,
                'message' => $generation->error_message ?: 'Não foi possível gerar o Atestado de Monitoria.',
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
                'status_url' => route('certificates.generation', $generation),
                'download_url' => route('certificates.download', $generation),
                'message' => 'O atestado ainda está sendo gerado.',
            ], 409);
        }

        return response()->file($absolutePath, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.($generation->file_name ?: 'atestado.pdf').'"',
        ]);
    }

    private function assertCertificateGeneration(ReportGeneration $generation): void
    {
        if ($generation->type !== ReportGeneration::TYPE_CERTIFICATE) {
            abort(404);
        }

        $user = Auth::user();
        $ownsGeneration = $user && (int) $generation->requested_by_user_id === (int) $user->getKey();
        $isManager = $user && $user->hasRole(['Secretaria', 'Administrador']);

        if (! $ownsGeneration && ! $isManager) {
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
            'status_url' => route('certificates.generation', $generation),
            'download_url' => route('certificates.download', $generation),
            'message' => match ($state) {
                ReportGeneration::STATUS_READY => 'Atestado pronto para download.',
                ReportGeneration::STATUS_ERROR => $generation->error_message ?: 'Não foi possível gerar o Atestado de Monitoria.',
                default => 'Atestado em geração.',
            },
        ]);
    }

    private function authorizeRequest(Selection $selection): void
    {
        if (! Auth::check()) {
            abort(403);
        }

        $user = Auth::user();

        if ($user->hasRole(["Secretaria", "Administrador"])) {
            return;
        }

        $studentId = Student::where("codpes", $user->codpes)->value("id");

        if ($studentId === null || (int) $selection->student_id !== (int) $studentId) {
            abort(403);
        }
    }

    private function authorizeGenerate(): void
    {
        if (! Auth::check() || ! Auth::user()->hasRole(["Secretaria", "Administrador"])) {
            abort(403);
        }
    }
}
