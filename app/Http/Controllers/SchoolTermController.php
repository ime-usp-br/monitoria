<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSchoolTermRequest;
use App\Http\Requests\UpdateSchoolTermRequest;
use Illuminate\Support\Facades\Storage;
use App\Models\SchoolTerm;
use App\Services\DeletionGuard;
use App\Services\SchoolTermService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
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

        // A validação de unicidade/estado pertence ao SchoolTermService
        // (dono único de `school_terms`); o controlador apenas apresenta o aviso.
        try {
            app(SchoolTermService::class)->validateCreate($validated);
        } catch (ValidationException $exception) {
            Session::flash('alert-warning', collect($exception->errors())->flatten()->first());

            return back();
        }

        $validated['public_notice_file_path'] = $validated['public_notice']->store($validated['year'] . $validated['period'][0]);
        $validated = Arr::except($validated, ['public_notice']);

        app(SchoolTermService::class)->create($validated);

        Session::flash('alert-success', 'Período letivo cadastrado com sucesso.');
        return redirect('/schoolterms');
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

        // Unicidade e estado único são apresentados como aviso; transições
        // inválidas continuam como erro de validação do serviço.
        try {
            app(SchoolTermService::class)->validateUpdate($schoolterm, $validated);
        } catch (ValidationException $exception) {
            Session::flash('alert-warning', collect($exception->errors())->flatten()->first());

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

        app(SchoolTermService::class)->delete($schoolterm);

        Session::flash('alert-success', 'Período letivo vazio excluído.');
        return redirect('/schoolterms');
    }

    public function publicNotice(SchoolTerm $schoolterm)
    {
        $path = $schoolterm->public_notice_file_path;

        abort_if(empty($path) || !Storage::exists($path), 404);

        $period = (string) $schoolterm->period;
        $periodCode = str_starts_with($period, '1') ? '1' : (str_starts_with($period, '2') ? '2' : '');
        $filename = 'edital_monitoria_'.$schoolterm->year.($periodCode !== '' ? '_'.$periodCode : '').'.pdf';

        return Storage::download($path, $filename);
    }
}
