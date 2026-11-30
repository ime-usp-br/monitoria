<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSchoolRecordRequest;
use App\Http\Requests\UpdateSchoolRecordRequest;
use App\Http\Requests\DownloadSchoolRecordRequest;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use App\Models\SchoolRecord;
use App\Models\SchoolTerm;
use App\Models\Student;
use App\Models\Enrollment;
use App\Services\DepartmentScope;
use App\Services\SchoolTermLocator;
use Session;
use Auth;

class SchoolRecordController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        //
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        if(!Auth::user()->hasRole('Aluno')){
            abort(403);
        }elseif(!app(SchoolTermLocator::class)->activeWindowFor('inscricao')){
            Session::flash('alert-warning', 'Período de inscrições encerrado');
            return redirect('/');
        }

        return view('schoolrecords.create');
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \App\Http\Requests\StoreSchoolRecordRequest  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreSchoolRecordRequest $request)
    {
        $schoolterm = app(SchoolTermLocator::class)->activeWindowFor('inscricao');

        if(!Auth::user()->hasRole('Aluno')){
            abort(403);
        }elseif(!$schoolterm){
            Session::flash('alert-warning', 'Período de inscrições encerrado');
            return redirect('/');
        }

        $validated = $request->validated();
        $student = Student::where(['codpes'=>Auth::user()->codpes])->firstOrFail();

        // O I/O de storage fica fora da transação/lock para não reter o lock
        // do aluno durante a escrita do arquivo (FIS-003).
        $path = $validated['file']->store($schoolterm->year . $schoolterm->period[0]);

        try {
            $this->createVersion($student, $schoolterm, $path);
        } catch (\Throwable $exception) {
            // Se a transação falhar, o arquivo já gravado não deve ficar órfão.
            Storage::delete($path);

            throw $exception;
        }

        return redirect(route('enrollments.index'));
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\SchoolRecord  $schoolRecord
     * @return \Illuminate\Http\Response
     */
    public function show(SchoolRecord $schoolRecord)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\SchoolRecord  $schoolRecord
     * @return \Illuminate\Http\Response
     */
    public function edit(SchoolRecord $schoolRecord)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \App\Http\Requests\UpdateSchoolRecordRequest  $request
     * @param  \App\Models\SchoolRecord  $schoolRecord
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateSchoolRecordRequest $request, SchoolRecord $schoolRecord)
    {
        $schoolterm = app(SchoolTermLocator::class)->activeWindowFor('inscricao');

        if(!Auth::user()->hasRole('Aluno')){
            abort(403);
        }elseif(!$schoolterm){
            Session::flash('alert-warning', 'Período de inscrições encerrado');
            return redirect('/');
        }

        $this->authorize("update", $schoolRecord);

        $validated = $request->validated();

        // O reenvio pela UI é o segundo envio real do aluno: deve gerar uma
        // nova versão vigente e preservar a anterior (RGN-019/CTN-029).
        abort_unless(
            (int) $schoolRecord->schoolterm_id === (int) $schoolterm->getKey(),
            403
        );

        $path = $validated['file']->store($schoolterm->year . $schoolterm->period[0]);

        try {
            $this->createVersion(
                Student::findOrFail($schoolRecord->student_id),
                $schoolterm,
                $path
            );
        } catch (\Throwable $exception) {
            Storage::delete($path);

            throw $exception;
        }

        Session::flash('alert-success', 'Histórico atualizado com sucesso');
        
        return redirect(route('enrollments.index'));
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\SchoolRecord  $schoolRecord
     * @return \Illuminate\Http\Response
     */
    public function destroy(SchoolRecord $schoolRecord)
    {
        //
    }

    /**
     * Cria uma nova versão vigente do histórico e desmarca as anteriores.
     *
     * A serialização por `lockForUpdate` no aluno garante que a numeração de
     * versões e a marcação de vigência nunca concorram (CTN-029). O caminho do
     * arquivo é recebido já gravado, mantendo o I/O fora da transação.
     */
    private function createVersion(Student $student, SchoolTerm $schoolterm, string $path): SchoolRecord
    {
        return DB::transaction(function () use ($student, $schoolterm, $path) {
            Student::whereKey($student->getKey())->lockForUpdate()->firstOrFail();

            $versions = SchoolRecord::where('student_id', $student->getKey())
                ->where('schoolterm_id', $schoolterm->getKey());

            $nextVersion = ((int) (clone $versions)->max('version')) + 1;

            (clone $versions)->where('is_current', true)->update(['is_current' => false]);

            $historico = new SchoolRecord;

            $historico->file_path = $path;
            $historico->version = $nextVersion;
            $historico->is_current = true;

            $historico->schoolterm()->associate($schoolterm);
            $historico->student()->associate($student);

            $historico->save();

            return $historico;
        });
    }

    public function download(DownloadSchoolRecordRequest $request)
    {
        if(!Gate::allows('baixar histórico escolar')){
            abort(403);
        }

        $schoolRecord = SchoolRecord::findOrFail($request->validated()["schoolrecord_id"]);

        $this->authorize("download", $schoolRecord);

        $user = Auth::user();
        $globalRoles = ['Presidente de Comissão', 'Vice Presidente de Comissão', 'Secretaria', 'Administrador'];

        if ($user->hasRole('Membro Comissão') && ! $user->hasAnyRole($globalRoles)) {
            $departmentId = DepartmentScope::instructorDepartment($user)?->getKey();

            $allowed = $departmentId !== null && Enrollment::where('student_id', $schoolRecord->student_id)
                ->whereHas('schoolclass', function ($query) use ($schoolRecord, $departmentId) {
                    $query->where('school_term_id', $schoolRecord->schoolterm_id)
                        ->where('department_id', $departmentId);
                })
                ->exists();

            abort_unless($allowed, 403);
        }

        abort_unless(Storage::exists($schoolRecord->file_path), 404);

        return Storage::download($schoolRecord->file_path, explode("/", $schoolRecord->file_path)[0].".pdf");
    }
}
