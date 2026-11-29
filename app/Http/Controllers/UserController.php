<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Services\AuditLogger;
use Spatie\Permission\Models\Role;
use App\Http\Requests\UserRequest;
use App\Http\Requests\UserSearchRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class UserController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if(!Gate::allows('editar usuario')){
            abort(403);
        }

        $perfisEspeciais = ['Administrador', 'Secretaria', 'Membro Comissão', 'Presidente de Comissão', 'Vice Presidente de Comissão'];
        $usuarios = User::whereHas('roles', function($q) use ($perfisEspeciais){ 
                        return $q->whereIn('name', $perfisEspeciais);})->orderBy('users.name')->get()
                    ->merge(
                    User::whereDoesntHave('roles', function($q) use ($perfisEspeciais){ 
                        return $q->whereIn('name', $perfisEspeciais);})->orderBy('users.name')->get());

        $roles = Role::all();

        return view('users.index', compact('usuarios', 'roles'));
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
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        if(!Gate::allows('editar usuario')){
            abort(403);
        }

        $usuario = User::find($id);
        $roles = Role::all();

        return view('users.edit', compact('usuario', 'roles'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(UserRequest $request, $id)
    {
        if(!Gate::allows('editar usuario')){
            abort(403);
        }

        $validated = $request->validated();
        $usuario = User::findOrFail($id);

        $requester = $request->user();
        $managesAdministrators = $requester && $requester->hasRole('Administrador');
        $changesAdministrator = in_array('Administrador', $validated['roles'], true)
            || $usuario->hasRole('Administrador');

        if (!$managesAdministrators && $changesAdministrator) {
            abort(403, 'Apenas administradores podem gerenciar o papel de Administrador.');
        }

        $roles = array_values(array_unique($validated['roles']));
        unset($validated['roles']);
        $before = $usuario->getRoleNames()->values()->all();

        User::withoutAutomaticRoleSync(function () use ($usuario, $validated, $roles, $before) {
            DB::transaction(function () use ($usuario, $validated, $roles, $before) {
                $usuario->roles()->detach();
                $usuario->assignRole($roles);
                $usuario->update($validated);

                app(AuditLogger::class)->rolesChanged(
                    $usuario,
                    $before,
                    $usuario->getRoleNames()->values()->all(),
                    request()->user()
                );
            });
        });

        return redirect('/users');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        //
    }

    public function search(UserSearchRequest $request){
        if(!Gate::allows('editar usuario')){
            abort(403);
        }

        $validated = $request->validated();

        $nome = $validated["name"];
        $perfis = $validated["roles"] ?? [];
        $codpes = $validated["codpes"];

        $usuarios = new User;
        $roles = Role::all();

        $usuarios = $usuarios->when($nome, function ($query) use ($nome) {
            return $query->where("name", "like", "%".$nome."%");
        })->when($codpes, function ($query) use ($codpes) {
            return $query->where("codpes", "like", $codpes);
        });

        if($perfis){
            $usuarios = $usuarios->role($perfis);
        }

        $usuarios = $usuarios->orderBy("name", "asc");
        $usuarios = $usuarios->get();
        return view('users.index', compact('usuarios', 'roles'));
    }

    public function loginas()
    {
        if(!Gate::allows('editar usuario')){
            abort(403);
        }

        return view("users.loginas");
    }
}
