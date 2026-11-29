<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

use \Spatie\Permission\Traits\HasRoles;
use \Uspdev\SenhaunicaSocialite\Traits\HasSenhaunica;
use App\Services\AuditLogger;
use Uspdev\Replicado\DB;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, HasRoles, HasSenhaunica;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    protected static $syncingVinculo = false;

    protected static $automaticRoleSyncDisabled = false;

    public static function booted(){

        static::saved(function ($user){
            if (static::$syncingVinculo || static::$automaticRoleSyncDisabled) {
                return;
            }
            static::$syncingVinculo = true;
            try {
                $user->syncAdministratorRole();
                $user->syncVinculoRoles();
            } finally {
                static::$syncingVinculo = false;
            }
        });
    }

    /**
     * Executa uma alteração explícita de papéis pela interface administrativa
     * sem que a sincronização automática (LOG_AS_ADMINISTRATOR/Replicado)
     * desfaça a decisão do operador.
     */
    public static function withoutAutomaticRoleSync(callable $callback)
    {
        $previous = static::$automaticRoleSyncDisabled;
        static::$automaticRoleSyncDisabled = true;

        try {
            return $callback();
        } finally {
            static::$automaticRoleSyncDisabled = $previous;
        }
    }

    /**
     * Concede/revoga Administrador conforme LOG_AS_ADMINISTRATOR, com
     * auditoria. Falhas de sincronização com o Replicado nunca passam por
     * aqui, portanto não revogam o papel.
     */
    public function syncAdministratorRole(): void
    {
        if (!$this->codpes) {
            return;
        }

        $administrators = array_map(
            static fn ($codpes): string => (string) trim((string) $codpes),
            (array) config('monitoria.log_as_administrator', [])
        );

        $shouldHave = in_array((string) $this->codpes, $administrators, true);
        $hasRole = $this->hasRole('Administrador');

        if ($shouldHave === $hasRole) {
            return;
        }

        $before = $this->getRoleNames()->values()->all();

        if ($shouldHave) {
            $this->assignRole('Administrador');
        } else {
            $this->removeRole('Administrador');
        }

        $this->unsetRelation('roles');

        app(AuditLogger::class)->rolesChanged($this, $before, $this->getRoleNames()->values()->all());
    }

    public function syncVinculoRoles(): void
    {
        if (!$this->codpes) {
            return;
        }

        $target = $this->getVinculosFromReplicadoByCodpes($this->codpes);

        foreach (['Aluno', 'Docente'] as $role) {
            $shouldHave = in_array($role, $target, true);
            $hasRole = $this->hasRole($role);

            if ($shouldHave && !$hasRole) {
                $this->assignRole($role);
            } elseif (!$shouldHave && $hasRole) {
                $this->removeRole($role);
            }
        }
    }

    public static function getVinculosFromReplicadoByCodpes($codpes)
    {
        $query = " SELECT VP.tipvin, VP.dtafimvin, VP.tipfnc";
        $query .= " FROM VINCULOPESSOAUSP AS VP";
        $query .= " WHERE VP.codpes = :codpes";
        $param = [
            'codpes' => $codpes,
        ];

        $res = array_unique(DB::fetchAll($query, $param),SORT_REGULAR);
        
        $vinculos = [];
        foreach($res as $r){
            if(!$r['dtafimvin']){
                if( str_contains($r['tipvin'], 'ALUNOGR') || str_contains($r['tipvin'], 'ALUNOPOS') || str_contains($r['tipvin'], 'ALUNOPOSESP')){
                    array_push($vinculos, 'Aluno');
                }elseif(str_contains($r['tipvin'], 'SERVIDOR')){
                    if($r['tipfnc'] == 'Docente'){
                        array_push($vinculos, 'Docente');
                    }
                }
            }
        }

        return $vinculos;
    }
}
