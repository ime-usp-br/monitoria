<?php

namespace Tests\Feature\Scenario;

use App\Models\Instructor;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CodpesParityTest extends ScenarioTestCase
{
    public function test_codpes_de_users_e_string_unica_e_join_tem_paridade(): void
    {
        $this->assertContains(
            strtolower((string) Schema::getColumnType('users', 'codpes')),
            ['string', 'varchar', 'char']
        );

        $student = Student::create([
            'codpes' => '0160001',
            'nompes' => 'Aluno Zero Esquerda',
            'codema' => 'zero.aluno@ime.usp.br',
        ]);

        $instructor = Instructor::create([
            'codpes' => '0160002',
            'nompes' => 'Docente Zero Esquerda',
            'codema' => 'zero.docente@ime.usp.br',
            'department_id' => $this->department('MAC')->id,
        ]);

        $studentUser = $this->userWithCodpes('0160001');
        $instructorUser = $this->userWithCodpes('0160002');

        $studentJoin = DB::table('users')
            ->join('students', 'students.codpes', '=', 'users.codpes')
            ->where('users.id', $studentUser->id)
            ->count();

        $instructorJoin = DB::table('users')
            ->join('instructors', 'instructors.codpes', '=', 'users.codpes')
            ->where('users.id', $instructorUser->id)
            ->count();

        $this->assertSame(1, $studentJoin);
        $this->assertSame(1, $instructorJoin);
        $this->assertSame('0160001', $studentUser->fresh()->codpes);
        $this->assertSame('0160002', $instructorUser->fresh()->codpes);
    }

    public function test_zero_a_esquerda_perdido_e_detectado_e_reconciliado(): void
    {
        Student::create([
            'codpes' => '0160010',
            'nompes' => 'Aluno Reconciliado',
            'codema' => 'reconciliado@ime.usp.br',
        ]);

        $migration = $this->migration();
        $resolved = $migration->reconcileCodpes('160010');

        $this->assertSame('reconciled', $resolved['status']);
        $this->assertSame('0160010', $resolved['codpes']);
        $this->assertContains('0160010', $resolved['candidates']);

        // A representação reconciliada mantém o join de identidade correto.
        $user = $this->userWithCodpes('0160010');
        $this->assertSame(1, DB::table('users')
            ->join('students', 'students.codpes', '=', 'users.codpes')
            ->where('users.id', $user->id)
            ->count());
    }

    public function test_valor_ambiguo_fica_em_schema_rejects_sem_sobrescrever(): void
    {
        Student::create([
            'codpes' => '00160020',
            'nompes' => 'Aluno Ambiguo A',
            'codema' => 'ambiguo.a@ime.usp.br',
        ]);

        Student::create([
            'codpes' => '0160020',
            'nompes' => 'Aluno Ambiguo B',
            'codema' => 'ambiguo.b@ime.usp.br',
        ]);

        $migration = $this->migration();
        $resolved = $migration->reconcileCodpes('160020', 424242);

        $this->assertSame('ambiguous', $resolved['status']);
        $this->assertSame('160020', $resolved['codpes']);

        $this->assertDatabaseHas('schema_rejects', [
            'table_name' => 'users',
            'record_id' => 424242,
            'reason' => 'codpes_leading_zero_ambiguous',
        ]);
    }

    public function test_valor_divergente_sem_correspondencia_fica_em_schema_rejects_sem_sobrescrever(): void
    {
        $user = $this->userWithCodpes('77770001');

        $migration = $this->migration();
        $resolved = $migration->reconcileCodpes('77770001', $user->id);

        $this->assertSame('unreconciled', $resolved['status']);
        $this->assertSame('77770001', $resolved['codpes']);
        $this->assertSame([], $resolved['candidates']);

        $this->assertDatabaseHas('schema_rejects', [
            'table_name' => 'users',
            'record_id' => $user->id,
            'reason' => 'codpes_unreconciled',
        ]);

        $reject = DB::table('schema_rejects')
            ->where('record_id', $user->id)
            ->where('reason', 'codpes_unreconciled')
            ->first();

        $this->assertNotNull($reject);
        $payload = json_decode((string) $reject->payload, true);
        $this->assertSame('77770001', $payload['original']);
        $this->assertSame('77770001', $payload['canonical']);

        // A detecção não reescreve o valor do usuário.
        $this->assertSame('77770001', $user->fresh()->codpes);
    }

    public function test_dois_usuarios_sem_codpes_migram_sem_colisao_de_unicidade(): void
    {
        $original = DB::getDefaultConnection();
        $connection = 'codpes_legacy_probe';

        config([
            'database.connections.'.$connection => array_merge(
                (array) config('database.connections.mysql'),
                ['prefix' => 'legacy_codpes_']
            ),
        ]);

        DB::purge($connection);

        $legacy = DB::connection($connection);
        $schema = $legacy->getSchemaBuilder();

        try {
            $schema->create('users', function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->string('email')->nullable();
                $table->integer('codpes')->nullable();
                $table->timestamps();
            });

            $schema->create('schema_quarantine', function (Blueprint $table) {
                $table->id();
                $table->string('migration', 191)->nullable();
                $table->string('table_name', 191)->nullable();
                $table->unsignedBigInteger('record_id')->nullable();
                $table->string('reason', 191)->nullable();
                $table->json('details')->nullable();
                $table->char('fingerprint', 64)->nullable();
                $table->timestamps();
            });

            $schema->create('schema_rejects', function (Blueprint $table) {
                $table->id();
                $table->string('migration', 191)->nullable();
                $table->string('table_name', 191)->nullable();
                $table->unsignedBigInteger('record_id')->nullable();
                $table->string('reason', 191)->nullable();
                $table->json('payload')->nullable();
                $table->char('fingerprint', 64)->nullable();
                $table->timestamps();
            });

            $legacy->table('users')->insert([
                ['name' => 'Sem Codpes A', 'email' => 'sem.a@ime.usp.br', 'codpes' => null],
                ['name' => 'Sem Codpes B', 'email' => 'sem.b@ime.usp.br', 'codpes' => null],
                ['name' => 'Com Codpes', 'email' => 'com@ime.usp.br', 'codpes' => 424242],
            ]);

            // A migration usa as facades DB/Schema, portanto roda sob a
            // conexão prefixada com a coluna INTEGER legada.
            DB::setDefaultConnection($connection);
            Schema::clearResolvedInstance('db.schema');

            $this->migration()->up();

            DB::setDefaultConnection($original);
            Schema::clearResolvedInstance('db.schema');

            $this->assertContains(
                strtolower((string) $schema->getColumnType('users', 'codpes')),
                ['string', 'varchar', 'char', 'text']
            );
            $this->assertTrue($schema->hasIndex('users', 'users_codpes_unique'));

            // Nenhum NULL foi convertido silenciosamente para ''.
            $this->assertSame(2, $legacy->table('users')->whereNull('codpes')->count());
            $this->assertSame(0, $legacy->table('users')->where('codpes', '')->count());
            $this->assertSame('424242', (string) $legacy->table('users')->where('name', 'Com Codpes')->value('codpes'));

            // Múltiplos NULL continuam permitidos: a coluna preserva a
            // nulabilidade legada em vez de colidir no UNIQUE.
            $legacy->table('users')->insert([
                'name' => 'Sem Codpes C',
                'email' => 'sem.c@ime.usp.br',
                'codpes' => null,
            ]);

            $this->assertSame(3, $legacy->table('users')->whereNull('codpes')->count());
        } finally {
            DB::setDefaultConnection($original);
            Schema::clearResolvedInstance('db.schema');

            foreach (['schema_rejects', 'schema_quarantine', 'users'] as $table) {
                $schema->dropIfExists($table);
            }

            DB::purge($connection);
        }
    }

    private function userWithCodpes(string $codpes): User
    {
        return User::withoutAutomaticRoleSync(fn () => User::factory()->create([
            'name' => 'Usuario '.$codpes,
            'email' => 'usuario.'.$codpes.'@ime.usp.br',
            'codpes' => $codpes,
        ]));
    }

    private function migration(): \NormalizeCodpesTypes
    {
        if (! class_exists('NormalizeCodpesTypes')) {
            require_once database_path('migrations/2026_11_29_000024_normalize_codpes_types.php');
        }

        return new \NormalizeCodpesTypes();
    }
}
