<?php

namespace Tests\Feature\Security;

use App\Support\PermissionMatrix;
use Database\Seeders\RolesAndPermissionsSeeder;
use Spatie\Permission\Models\Role;
use Tests\Feature\Scenario\ScenarioTestCase;

class PermissionMatrixTest extends ScenarioTestCase
{
    public function test_monitor_role_was_removed_from_seeder_and_database(): void
    {
        $this->assertFalse(Role::where('name', 'Monitor')->exists());

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertFalse(Role::where('name', 'Monitor')->exists());
        $this->assertNotContains('Monitor', PermissionMatrix::roleNames());
    }

    public function test_every_matrix_permission_exists_and_admin_has_all(): void
    {
        $all = PermissionMatrix::allPermissions();
        $this->assertNotEmpty($all);
        $this->assertSame($all, PermissionMatrix::permissionsFor('Administrador'));

        foreach ($all as $permission) {
            $this->assertDatabaseHas('permissions', ['name' => $permission]);
        }

        $admin = Role::findByName('Administrador');
        foreach ($all as $permission) {
            $this->assertTrue($admin->hasPermissionTo($permission), "Administrador sem {$permission}");
        }
    }

    public function test_every_role_only_grants_permissions_declared_in_the_canonical_list(): void
    {
        $all = PermissionMatrix::allPermissions();

        foreach (PermissionMatrix::roles() as $role => $definition) {
            $permissions = PermissionMatrix::permissionsFor($role);

            $this->assertSame([], array_values(array_diff($permissions, $all)), "Papel {$role} declara permissão inexistente.");

            $model = Role::findByName($role);
            foreach ($permissions as $permission) {
                $this->assertTrue($model->hasPermissionTo($permission), "Papel {$role} sem {$permission}");
            }
        }
    }

    public function test_president_selects_globally_and_vice_only_observes(): void
    {
        $this->assertTrue(PermissionMatrix::hasPermission('Presidente de Comissão', 'Selecionar monitor'));
        $this->assertTrue(PermissionMatrix::hasPermission('Presidente de Comissão', 'Preterir monitor'));
        $this->assertSame('global', PermissionMatrix::scopeFor('Presidente de Comissão', 'Selecionar monitor'));

        $this->assertFalse(PermissionMatrix::hasPermission('Vice Presidente de Comissão', 'Selecionar monitor'));
        $this->assertFalse(PermissionMatrix::hasPermission('Vice Presidente de Comissão', 'Preterir monitor'));
        $this->assertTrue(PermissionMatrix::hasPermission('Vice Presidente de Comissão', 'visualizar todos inscritos'));
    }

    public function test_member_selects_only_in_own_department_and_teacher_scope_is_own(): void
    {
        $this->assertSame('departamento', PermissionMatrix::scopeFor('Membro Comissão', 'Selecionar monitor'));
        $this->assertSame('departamento', PermissionMatrix::scopeFor('Membro Comissão', 'Preterir monitor'));

        $this->assertTrue(PermissionMatrix::hasPermission('Docente', 'registrar frequencia'));
        $this->assertSame('proprio', PermissionMatrix::scopeFor('Docente', 'registrar frequencia'));
        $this->assertSame('proprio', PermissionMatrix::scopeFor('Docente', 'editar turma'));

        $this->assertFalse(PermissionMatrix::hasPermission('Docente', 'Selecionar monitor'));
        $this->assertFalse(PermissionMatrix::hasPermission('Docente', 'Preterir monitor'));
    }

    public function test_secretaria_keeps_frequency_access_and_queue_monitor_visibility(): void
    {
        $this->assertTrue(PermissionMatrix::hasPermission('Secretaria', 'registrar frequencia'));
        $this->assertTrue(PermissionMatrix::hasPermission('Secretaria', 'visualizar monitor de fila'));

        $secretaria = Role::findByName('Secretaria');
        $this->assertTrue($secretaria->hasPermissionTo('registrar frequencia'));
        $this->assertTrue($secretaria->hasPermissionTo('visualizar monitor de fila'));
    }

    public function test_only_administrator_has_the_administrator_role_permission_set(): void
    {
        $admin = PermissionMatrix::permissionsFor('Administrador');
        $secretaria = PermissionMatrix::permissionsFor('Secretaria');

        $this->assertNotSame($admin, $secretaria);
        $this->assertContains('editar usuario', $admin);
        $this->assertContains('editar usuario', $secretaria);
        $this->assertNotContains('visualizar monitor de fila', PermissionMatrix::permissionsFor('Aluno'));
    }
}
