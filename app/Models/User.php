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
use App\Services\Replicado\ReplicadoService;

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
        'codpes',
        'nome_social',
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
     * Fonte única do papel Administrador: o ambiente (`LOG_AS_ADMINISTRATOR`).
     * A interface não pode conceder esse papel como fonte efetiva.
     */
    public function isEnvironmentAdministrator(): bool
    {
        if (!$this->codpes) {
            return false;
        }

        $administrators = array_map(
            static fn ($codpes): string => (string) trim((string) $codpes),
            (array) config('monitoria.log_as_administrator', [])
        );

        return in_array(trim((string) $this->codpes), $administrators, true);
    }

    public function administratorSource(): string
    {
        return 'LOG_AS_ADMINISTRATOR';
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

        $shouldHave = $this->isEnvironmentAdministrator();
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

    public function getNomeExibicaoAttribute(): ?string
    {
        return $this->nome_social ?: $this->name;
    }

    public function syncVinculoRoles(): void
    {
        if (!$this->codpes) {
            return;
        }

        $result = app(ReplicadoService::class)->vinculos((string) $this->codpes);

        if ($result->isUnavailable()) {
            // Queda do Replicado é ambígua: preserva os papéis existentes.
            \Illuminate\Support\Facades\Log::warning('Replicado indisponível; papéis de vínculo preservados.', [
                'error' => $result->error,
            ]);

            return;
        }

        $vinculos = $result->isOk() ? (array) $result->data : [];
        $target = app(ReplicadoService::class)->rolesForVinculos($vinculos);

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
        $result = app(ReplicadoService::class)->vinculos((string) $codpes);

        if (! $result->isOk()) {
            return [];
        }

        $service = app(ReplicadoService::class);

        return $service->rolesForVinculos((array) $result->data);
    }
}
