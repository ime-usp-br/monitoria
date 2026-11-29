<?php

namespace App\Http\Controllers;

use App\Enums\SchoolTermStatus;
use App\Http\Requests\StoreSchoolTermRequest;
use App\Http\Requests\UpdateSchoolTermRequest;
use App\Http\Requests\DownloadPublicNoticeRequest;
use Illuminate\Support\Facades\Storage;
use App\Models\SchoolTerm;
use App\Services\AuditLogger;
use App\Services\DeletionGuard;
use App\Services\SchoolTermService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Session;

class SchoolTermController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if(!Gate::allows('visualizar periodo letivo')){
            abort(403);
        }

        $periodos = SchoolTerm::all()->sortBy(["year","period"])->reverse();

        return view('schoolterms.index', compact('periodos'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        if(!Gate::allows('criar periodo letivo')){
            abort(403);
        }

        $periodo = new SchoolTerm;

        return view('schoolterms.create', compact('periodo'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \App\Http\Requests\StoreSchoolTermRequest  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreSchoolTermRequest $request)
    {
        if(!Gate::allows('criar periodo letivo')){
            abort(403);
        }

        $validated = $request->validated();

        if(SchoolTerm::where(['year' => $validated['year'], 'period' => $validated['period']])->exists()){
            Session::flash("alert-warning", 'Já existe um período letivo cadastrado para este ano e semestre. Use Editar para alterá-lo.');
            return back();
        }

        $status = SchoolTermStatus::fromLegacy($validated['status']);

        if($status !== SchoolTermStatus::Encerrado && SchoolTerm::where('status', $status->value)->exists()){
            Session::flash("alert-warning", "O sistema permite apenas um período letivo com estado {$status->value} por vez.");
            return back();
        }

        $validated['public_notice_file_path'] = $validated['public_notice']->store($validated['year'] . $validated['period'][0]);
        $validated = Arr::except($validated, ['public_notice']);

        app(SchoolTermService::class)->create($validated);

        Session::flash('alert-success', 'Período letivo cadastrado com sucesso.');
        return redirect('/schoolterms');
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\SchoolTerm  $schoolterm
     * @return \Illuminate\Http\Response
     */
    public function show(SchoolTerm $schoolterm)
    {
        if(!Gate::allows('visualizar periodo letivo')){
            abort(403);
        }

    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\SchoolTerm  $schoolterm
     * @return \Illuminate\Http\Response
     */
    public function edit(SchoolTerm $schoolterm)
    {
        if(!Gate::allows('editar periodo letivo')){
            abort(403);
        }

        $periodo = $schoolterm;

        return view('schoolterms.edit', compact('periodo'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \App\Http\Requests\UpdateSchoolTermRequest  $request
     * @param  \App\Models\SchoolTerm  $schoolterm
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateSchoolTermRequest $request, SchoolTerm $schoolterm)
    {
        if(!Gate::allows('editar periodo letivo')){
            abort(403);
        }

        $validated = $request->validated();

        if(SchoolTerm::where(['year' => $validated['year'], 'period' => $validated['period']])
            ->where('id', '!=', $schoolterm->id)->exists()){
            Session::flash("alert-warning", 'Já existe outro período letivo cadastrado para este ano e semestre.');
            return back();
        }

        $status = SchoolTermStatus::fromLegacy($validated['status']);

        if($status !== SchoolTermStatus::Encerrado && SchoolTerm::where('status', $status->value)
            ->where('id', '!=', $schoolterm->id)->exists()){
            Session::flash("alert-warning", "O sistema permite apenas um período letivo com estado {$status->value} por vez.");
            return back();
        }

        if(in_array("public_notice",array_keys($validated))){
            $validated['public_notice_file_path'] = $validated['public_notice']->store($validated['year'] . $validated['period'][0]);
        }

        $validated = Arr::except($validated, ['public_notice']);

        app(SchoolTermService::class)->update($schoolterm, $validated);

        Session::flash('alert-success', 'Período letivo atualizado com sucesso.');
        return redirect('/schoolterms');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\SchoolTerm  $schoolterm
     * @return \Illuminate\Http\Response
     */
    public function destroy(SchoolTerm $schoolterm, DeletionGuard $guard)
    {
        if(!Gate::allows('deletar periodo letivo')){
            abort(403);
        }

        $decision = $guard->canDelete($schoolterm);

        if(!$decision['allowed']){
            Session::flash('alert-warning', $decision['reason']);
            return back();
        }

        DB::transaction(function () use ($schoolterm) {
            app(AuditLogger::class)->emptyRecordDeleted($schoolterm);
            $schoolterm->delete();
        });

        Session::flash('alert-success', 'Período letivo vazio excluído.');
        return redirect('/schoolterms');
    }

    public function download(DownloadPublicNoticeRequest $request)
    {
        $validated = $request->validated();

        $isPublicNotice = SchoolTerm::where('public_notice_file_path', $validated['path'])->exists();
        abort_unless($isPublicNotice, 404);

        return Storage::download($validated['path'], 'edital_monitoria.pdf');
    }
}
