<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Remove o papel morto "Monitor" e qualquer vínculo residual (DEC-11).
 *
 * O papel nunca teve permissões nem uso funcional: monitores são alunos com
 * uma Selection ativa, não um papel do Spatie.
 */
class RemoveLegacyMonitorRole extends Migration
{
    public function up()
    {
        $roleIds = DB::table('roles')->where('name', 'Monitor')->pluck('id');

        if ($roleIds->isEmpty()) {
            return;
        }

        DB::table('role_has_permissions')->whereIn('role_id', $roleIds)->delete();
        DB::table('model_has_roles')->whereIn('role_id', $roleIds)->delete();
        DB::table('roles')->whereIn('id', $roleIds)->delete();
    }

    public function down()
    {
        $now = now();

        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Monitor',
            'guard_name' => 'web',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $roleId;
    }
}
