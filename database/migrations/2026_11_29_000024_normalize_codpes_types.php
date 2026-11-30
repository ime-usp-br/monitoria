<?php

use App\Models\SchemaQuarantine;
use App\Services\Replicado\PessoaData;
use App\Services\Replicado\ReplicadoService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Normaliza `users.codpes` para string única (INV-010/RGN-016).
 *
 * A coluna legada é INTEGER enquanto `students.codpes` e
 * `instructors.codpes` são string. Isso perde zeros à esquerda e faz com que
 * joins de identidade dependam de conversão implícita.
 *
 * Expansão/contração:
 *  1. detecta divergências comparando o valor numérico de `users.codpes`
 *     com `students.codpes`/`instructors.codpes` (e com o Replicado quando
 *     configurado, apenas fora de teste);
 *  2. reconcilia cada divergência pela representação canônica encontrada e
 *     grava em `schema_rejects` tanto colisões ambíguas quanto valores sem
 *     correspondência local/Replicado, sem sobrescrever em silêncio;
 *  3. cria `users.codpes_string` e faz o backfill a partir da fonte
 *     reconciliada;
 *  4. valida a paridade de identidade usuário↔aluno/docente antes da troca;
 *  5. troca a coluna no fim, preservando o `UNIQUE(codpes)`.
 */
class NormalizeCodpesTypes extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'codpes')) {
            return;
        }

        if ($this->isStringCodpes()) {
            $this->ensureUsersCodpesUnique();

            return;
        }

        if (! Schema::hasColumn('users', 'codpes_string')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('codpes_string', 32)->nullable()->after('codpes');
            });
        }

        $this->backfillCodpesString();
        $this->verifyJoinParity();

        $this->dropUsersCodpesUnique();

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('codpes');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('codpes_string', 'codpes');
        });

        Schema::table('users', function (Blueprint $table) {
            // A coluna legada aceita ausência de codpes (ex.: usuários ainda
            // não vinculados ao Replicado). Manter a nulabilidade evita que o
            // backfill colapse NULL em '' e faça o UNIQUE abortar o deploy.
            $table->string('codpes', 32)->nullable()->change();
            $table->unique('codpes', 'users_codpes_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'codpes') || ! $this->isStringCodpes()) {
            return;
        }

        if (! Schema::hasColumn('users', 'codpes_int')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('codpes_int')->nullable()->after('codpes');
            });
        }

        DB::statement('UPDATE users SET codpes_int = '.$this->castExpression('codpes'));

        $this->dropUsersCodpesUnique();

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('codpes');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('codpes_int', 'codpes');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->integer('codpes')->nullable()->change();
            $table->unique('codpes', 'users_codpes_unique');
        });
    }

    /**
     * Resolve a representação canônica de um `codpes` a partir das fontes
     * locais (`students`/`instructors`) e, fora de teste, do Replicado.
     *
     * Público para permitir que o teste de paridade exercite diretamente o
     * caso de zero à esquerda perdido.
     *
     * @param  array<string, mixed>|null  $payload
     * @return array{codpes: string, status: string, candidates: array<int, string>}
     */
    public function reconcileCodpes(string $value, ?int $userId = null, ?array $payload = null): array
    {
        $current = trim($value);
        $candidates = $this->candidatesFor($current);

        if ($candidates === []) {
            $remote = $this->replicadoCanonical($current);

            if ($remote === null) {
                // Sem candidato local e sem resposta do Replicado não há como
                // provar a forma canônica: o valor é quarentenado em
                // `schema_rejects` e mantido como está, sem sobrescrever.
                $this->reject($userId, 'codpes_unreconciled', array_merge(
                    (array) $payload,
                    ['original' => $current, 'candidates' => [], 'canonical' => $current]
                ));

                return [
                    'codpes' => $current,
                    'status' => 'unreconciled',
                    'candidates' => [],
                ];
            }

            return [
                'codpes' => $remote,
                'status' => 'replicado',
                'candidates' => [],
            ];
        }

        $exact = in_array($current, $candidates, true);
        $canonical = $exact ? $current : $candidates[0];

        if (count($candidates) > 1) {
            // Mais de uma representação distinta para o mesmo valor numérico:
            // não há como escolher sem sobrescrever dados. Mantém a forma
            // atual e quarentena a decisão.
            $canonical = $current;
            $this->reject($userId, 'codpes_leading_zero_ambiguous', array_merge(
                (array) $payload,
                ['original' => $current, 'candidates' => $candidates, 'canonical' => $canonical]
            ));

            return [
                'codpes' => $canonical,
                'status' => $exact ? 'exact_collision' : 'ambiguous',
                'candidates' => $candidates,
            ];
        }

        return [
            'codpes' => $canonical,
            'status' => $exact ? 'exact' : 'reconciled',
            'candidates' => $candidates,
        ];
    }

    private function backfillCodpesString(): void
    {
        $users = DB::table('users')->select('id', 'codpes')->orderBy('id')->get();

        foreach ($users as $user) {
            $current = trim((string) $user->codpes);

            // NULL e vazio significam "sem codpes". Preservá-los como NULL
            // evita converter vários usuários para '' e colidir no UNIQUE.
            if ($current === '') {
                DB::table('users')->where('id', $user->id)->update([
                    'codpes_string' => null,
                ]);

                continue;
            }

            $resolved = $this->reconcileCodpes($current, (int) $user->id, (array) $user);

            DB::table('users')->where('id', $user->id)->update([
                'codpes_string' => $resolved['codpes'],
            ]);
        }
    }

    /**
     * Valida que toda identidade que já casava numericamente continua casando
     * por igualdade de string após a reconciliação.
     */
    private function verifyJoinParity(): void
    {
        if (! Schema::hasTable('schema_quarantine')) {
            return;
        }

        foreach (['students', 'instructors'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'codpes')) {
                continue;
            }

            $before = DB::table('users')
                ->whereExists(function ($query) use ($table) {
                    $query->select(DB::raw(1))
                        ->from($table)
                        ->whereRaw($this->castExpression($table.'.codpes').' = '.$this->castExpression('users.codpes'));
                })
                ->count();

            $after = DB::table('users')
                ->whereExists(function ($query) use ($table) {
                    $query->select(DB::raw(1))
                        ->from($table)
                        ->whereColumn($table.'.codpes', '=', 'users.codpes_string');
                })
                ->count();

            if ($after < $before) {
                SchemaQuarantine::record(self::class, 'users', null, 'codpes_join_parity', [
                    'related_table' => $table,
                    'before' => $before,
                    'after' => $after,
                ]);
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function candidatesFor(string $value): array
    {
        $numeric = (int) $value;

        if ($numeric <= 0) {
            return [];
        }

        $candidates = [];

        foreach (['students', 'instructors'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'codpes')) {
                continue;
            }

            $rows = DB::table($table)
                ->whereNotNull('codpes')
                ->where('codpes', '!=', '')
                ->whereRaw($this->castExpression('codpes').' = ?', [$numeric])
                ->pluck('codpes');

            foreach ($rows as $row) {
                $candidates[(string) $row] = true;
            }
        }

        return array_keys($candidates);
    }

    private function replicadoCanonical(string $codpes): ?string
    {
        if (app()->environment('testing') || blank(config('replicado.host'))) {
            return null;
        }

        try {
            $result = app(ReplicadoService::class)->pessoa($codpes);

            if ($result->isOk() && $result->data instanceof PessoaData) {
                return $result->data->codpes();
            }
        } catch (\Throwable) {
            // Replicado é fonte opcional aqui: a ausência dele não pode
            // abortar a migration. O valor fica em `schema_rejects` como
            // `codpes_unreconciled` e é mantido sem sobrescrita.
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function reject(?int $userId, string $reason, array $payload): void
    {
        if (! Schema::hasTable('schema_rejects')) {
            return;
        }

        SchemaQuarantine::reject(self::class, 'users', $userId, $reason, $payload);
    }

    private function isStringCodpes(): bool
    {
        return in_array(strtolower((string) Schema::getColumnType('users', 'codpes')), [
            'string',
            'varchar',
            'char',
            'text',
        ], true);
    }

    private function dropUsersCodpesUnique(): void
    {
        if (Schema::hasIndex('users', 'users_codpes_unique')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropUnique('users_codpes_unique');
            });
        }
    }

    private function ensureUsersCodpesUnique(): void
    {
        if (! Schema::hasIndex('users', 'users_codpes_unique')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unique('codpes', 'users_codpes_unique');
            });
        }
    }

    private function castExpression(string $column): string
    {
        $driver = DB::connection()->getDriverName();

        return $driver === 'sqlite'
            ? "CAST({$column} AS INTEGER)"
            : "CAST({$column} AS UNSIGNED)";
    }
}
