<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use Spatie\Permission\Models\Role;
use App\Http\Requests\UserRequest;
use App\Http\Requests\UserSearchRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(UserSearchRequest $request)
    {
        if(!Gate::allows('editar usuario')){
            abort(403);
        }

        return $this->listUsers($request->validated());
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
        $administratorFromEnvironment = $usuario->isEnvironmentAdministrator();
        $administratorSource = $usuario->administratorSource();

        return view('users.edit', compact('usuario', 'roles', 'administratorFromEnvironment', 'administratorSource'));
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

        $requestedAdministrator = in_array('Administrador', $validated['roles'], true);
        $administratorFromEnvironment = $usuario->isEnvironmentAdministrator();

        // Administrador não é concedido pela UI: a fonte efetiva é o ambiente.
        // Qualquer marcação vinda do formulário é descartada e recomputada.
        $roles = array_values(array_unique(array_filter(
            $validated['roles'],
            static fn ($role): bool => $role !== 'Administrador'
        )));

        if ($administratorFromEnvironment) {
            $roles[] = 'Administrador';
            $roles = array_values(array_unique($roles));
        }

        if ($roles === []) {
            throw ValidationException::withMessages([
                'roles' => 'Selecione ao menos um perfil. O papel Administrador é derivado exclusivamente do ambiente.',
            ]);
        }

        if ($requestedAdministrator !== $administratorFromEnvironment) {
            Session::flash('alert-warning', 'O papel Administrador deriva exclusivamente de '.$usuario->administratorSource().' e não pode ser alterado por esta tela.');
        }

        unset($validated['roles']);
        $before = $usuario->getRoleNames()->values()->all();

        User::withoutAutomaticRoleSync(function () use ($usuario, $validated, $roles, $before) {
            DB::transaction(function () use ($usuario, $validated, $roles, $before) {
                $usuario->roles()->detach();
                $usuario->unsetRelation('roles');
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

        Session::flash('alert-success', 'Usuário atualizado com sucesso.');
        return redirect('/users');
    }

    public function search(UserSearchRequest $request){
        if(!Gate::allows('editar usuario')){
            abort(403);
        }

        return $this->listUsers($request->validated());
    }

    private function listUsers(array $validated)
    {
        $perfisEspeciais = ['Administrador', 'Secretaria', 'Membro Comissão', 'Presidente de Comissão', 'Vice Presidente de Comissão'];
        $nome = $validated['name'] ?? null;
        $codpes = $validated['codpes'] ?? null;
        $perfis = $validated['roles'] ?? [];
        $search = $validated['search'] ?? null;

        $usuarios = User::query()
            ->with('roles')
            ->withCount(['roles as special_roles_count' => fn ($query) => $query->whereIn('name', $perfisEspeciais)])
            ->when($nome, fn ($query) => $query->where('name', 'like', '%'.$nome.'%'))
            ->when($codpes, fn ($query) => $query->where('codpes', 'like', $codpes.'%'))
            ->when($search, function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%')
                        ->orWhere('codpes', 'like', $search.'%');
                });
            })
            ->when($perfis, fn ($query) => $query->role($perfis))
            ->orderByDesc('special_roles_count')
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        $roles = Role::all();

        return view('users.index', compact('usuarios', 'roles'));
    }

    public function loginas()
    {
        if (config('senhaunica.disableLoginas')) {
            abort(404);
        }

        if(!Gate::allows('editar usuario')){
            abort(403);
        }

        return view("users.loginas");
    }
}
