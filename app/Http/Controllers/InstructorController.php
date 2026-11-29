<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreInstructorRequest;
use App\Http\Requests\UpdateInstructorRequest;
use App\Http\Requests\IndexInstructorRequest;
use App\Http\Requests\SearchInstructorRequest;
use App\Models\Instructor;
use App\Services\AuditLogger;
use App\Services\DeletionGuard;
use App\Services\Replicado\ReplicadoService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Session;

class InstructorController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(IndexInstructorRequest $request)
    {
        // A autorização vem antes de qualquer consulta ao Replicado: um aluno
        // não pode usar o endpoint como oráculo de nomes/CPFs (TEC-08).
        if(!Gate::allows('visualizar docente')){
            abort(403);
        }

        $validated = $request->validated();

        if($request->expectsJson()){
            $codpes = (string) ($validated['codpes'] ?? '');
            $nompes = $codpes !== '' ? app(ReplicadoService::class)->pessoaName($codpes) : null;

            $vinculos = $codpes !== '' ? app(ReplicadoService::class)->pessoaVinculos($codpes) : [];
            $isDocente = collect($vinculos)->contains(fn ($vinculo) => str_contains((string) $vinculo, 'Docente'));

            if(!$isDocente){
                return response()->json(['codpes' => $codpes, 'nompes' => null]);
            }

            return response()->json([
                'codpes' => $codpes,
                'nompes' => $nompes,
            ]);
        }

        $docentes = Instructor::select(DB::raw('instructors.*, SUM(requisitions.requested_number) as requested_number'))
        ->join('requisitions', 'requisitions.instructor_id', '=', 'instructors.id')
        ->groupBy('instructors.id')->orderBy('requested_number', 'desc')
        ->get()->merge(Instructor::doesntHave('requisitions')->get());


        return view('instructors.index', compact('docentes'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \App\Http\Requests\StoreInstructorRequest  $request
     * @return \Illuminate\Http\Response
     */
    public function store(StoreInstructorRequest $request)
    {
        //
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Instructor  $instructor
     * @return \Illuminate\Http\Response
     */
    public function show(Instructor $instructor)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\Instructor  $instructor
     * @return \Illuminate\Http\Response
     */
    public function edit(Instructor $instructor)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \App\Http\Requests\UpdateInstructorRequest  $request
     * @param  \App\Models\Instructor  $instructor
     * @return \Illuminate\Http\Response
     */
    public function update(UpdateInstructorRequest $request, Instructor $instructor)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Instructor  $instructor
     * @return \Illuminate\Http\Response
     */
    public function destroy(Instructor $instructor, DeletionGuard $guard)
    {
        if(!Gate::allows('deletar docente')){
            abort(403);
        }

        $decision = $guard->canDelete($instructor);

        if(!$decision['allowed']){
            Session::flash('alert-warning', $decision['reason']);
            return back();
        }

        DB::transaction(function () use ($instructor) {
            $instructor->schoolclasses()->detach();
            app(AuditLogger::class)->emptyRecordDeleted($instructor);
            $instructor->delete();
        });

        Session::flash('alert-success', 'Cadastro de docente vazio excluído.');
        return back();
    }

    public function requisitions(Instructor $instructor)
    {
        if(!Gate::allows('visualizar docente')){
            abort(403);
        }

        $docente = $instructor;

        return view('instructors.requisitions', compact('docente'));
    }

    public function search(SearchInstructorRequest $request)
    {
        if(!Gate::allows('visualizar docente')){
            abort(403);
        }
        
        $validated = $request->validated();
        $codpes = $validated['codpes'];

        $docentes = new Instructor;
        $docentes = $docentes->when($codpes, function ($query) use ($codpes){
            return $query->where('codpes', $codpes);
        })->get();

        return view('instructors.index', compact('docentes'));
    }
}
