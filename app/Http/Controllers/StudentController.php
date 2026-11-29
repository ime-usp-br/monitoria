<?php

namespace App\Http\Controllers;

use App\Http\Requests\IndexStudentRequest;
use App\Models\Student;
use App\Services\AuditLogger;
use App\Services\DeletionGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Session;
use Auth;

class StudentController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(IndexStudentRequest $request)
    {
        $operationalRoles = [
            'Administrador',
            'Secretaria',
            'Docente',
            'Presidente de Comissão',
            'Vice Presidente de Comissão',
            'Membro Comissão',
        ];

        if (!Auth::check() || !Auth::user()->hasAnyRole($operationalRoles)) {
            abort(403);
        }

        $validated = $request->validated();

        if($request->expectsJson()){
            if(array_key_exists('codpes', $validated)){
                $estudante = Student::getFromReplicadoByCodpes($validated['codpes']);

                if($estudante){
                    return response()->json($this->summary($estudante));
                }
            }elseif(array_key_exists('nompes', $validated)){
                $estudantes = Student::getFromReplicadoByNompes($validated['nompes']);

                if($estudantes){
                    return response()->json(array_map(fn ($estudante) => $this->summary($estudante), $estudantes));
                }
            }

            return response()->json("");
        }
    }

    /**
     * DTO mínimo consumido pelos modais de busca (DEC-23/TEC-08): apenas os
     * campos usados na tela, sem nome social, e-mail ou demais dados brutos.
     */
    private function summary(array $estudante): array
    {
        return [
            'codpes' => (string) ($estudante['codpes'] ?? ''),
            'nompes' => $estudante['nompes'] ?? null,
        ];
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Student  $student
     * @return \Illuminate\Http\Response
     */
    public function destroy(Student $student, DeletionGuard $guard)
    {
        if(!Gate::allows('editar usuario')){
            abort(403);
        }

        $decision = $guard->canDelete($student);

        if(!$decision['allowed']){
            Session::flash('alert-warning', $decision['reason']);
            return back();
        }

        DB::transaction(function () use ($student) {
            app(AuditLogger::class)->emptyRecordDeleted($student);
            $student->delete();
        });

        Session::flash('alert-success', 'Cadastro de aluno vazio excluído.');
        return back();
    }
}
