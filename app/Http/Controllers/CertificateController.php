<?php

namespace App\Http\Controllers;

use App\Enums\SelectionStatus;
use App\Http\Requests\IndexCertificateRequest;
use App\Models\Selection;
use App\Models\Student;
use App\Models\SchoolTerm;
use App\Services\CertificateService;
use App\Services\SchoolTermLocator;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Ismaelw\LaraTeX\LaraTeX;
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

        Session::flash(
            'alert-info',
            'Sua solicitação de Atestado de Monitoria foi registrada. Protocolo: '.$certificateRequest->protocol
            .'. A Secretaria de Monitoria será notificada e o atestado, após validação no USP ASSINA, será enviado a você por e-mail.'
        );

        return back();
    }

    public function generate(Selection $selection)
    {
        $this->authorizeGenerate();

        try {
            $template = $this->certificateService->templateFor($selection);
            $filename = $this->certificateService->filenameFor($selection);
        } catch (ValidationException $exception) {
            Session::flash('alert-warning', $exception->errors()['certificate'][0] ?? 'Não foi possível gerar o Atestado de Monitoria.');
            return back();
        }

        return (new LaraTeX($template))->with([
            'selection' => $selection,
        ])->download($filename);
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
