<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSchoolRecordRequest;
use App\Http\Requests\UpdateSchoolRecordRequest;
use App\Http\Requests\DownloadSchoolRecordRequest;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use App\Models\SchoolRecord;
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

        DB::transaction(function () use ($validated, $schoolterm) {
            $path = $validated['file']->store($schoolterm->year . $schoolterm->period[0]);

            $historico = new SchoolRecord;

            $historico->file_path = $path;

            $historico->schoolterm()->associate($schoolterm);
            $historico->student()->associate(Student::where(['codpes'=>Auth::user()->codpes])->first());

            $historico->save();
        });
        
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

        DB::transaction(function () use ($validated, $schoolterm, $schoolRecord) {
            $path = $validated['file']->store($schoolterm->year . $schoolterm->period[0]);

            $schoolRecord->file_path = $path;

            $schoolRecord->save();
        });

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
