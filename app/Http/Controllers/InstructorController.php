<?php

namespace App\Http\Controllers;

use App\Http\Requests\IndexInstructorRequest;
use App\Http\Requests\SearchInstructorRequest;
use App\Models\Instructor;
use App\Services\AuditLogger;
use App\Services\DepartmentScope;
use App\Services\DeletionGuard;
use App\Services\Replicado\ReplicadoService;
use Auth;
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

        $docentes = Instructor::select(DB::raw('instructors.*, COALESCE(SUM(requisitions.requested_number), 0) as requested_number'))
        ->leftJoin('requisitions', 'requisitions.instructor_id', '=', 'instructors.id')
        ->when($validated['search'] ?? null, function ($query, $search) {
            $query->where(function ($query) use ($search) {
                $query->where('instructors.nompes', 'like', '%'.$search.'%')
                    ->orWhere('instructors.codpes', 'like', $search.'%')
                    ->orWhere('instructors.codema', 'like', '%'.$search.'%');
            });
        })
        ->groupBy('instructors.id')
        ->orderByDesc('requested_number')
        ->orderBy('instructors.nompes')
        ->paginate(20)
        ->withQueryString();


        return view('instructors.index', compact('docentes'));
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

        $user = Auth::user();

        // INV-003/RGN-012: Membro de Comissão só lê solicitações docentes do
        // próprio departamento. Sem Instructor, a leitura é negada sem erro.
        if (! DepartmentScope::isGlobalReader($user)
            && ! DepartmentScope::allowsRead($user, $instructor->department_id)) {
            app(AuditLogger::class)->accessDenied(
                Instructor::class,
                $instructor->getKey(),
                [
                    'route' => 'instructors.requisitions',
                    'department_id' => $instructor->department_id,
                    'viewer_department_id' => DepartmentScope::departmentIdFor($user),
                ],
                $user
            );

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
        })->orderBy('nompes')->paginate(20)->withQueryString();

        return view('instructors.index', compact('docentes'));
    }
}
