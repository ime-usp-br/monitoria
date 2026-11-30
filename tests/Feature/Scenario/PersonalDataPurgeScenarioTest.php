<?php

namespace Tests\Feature\Scenario;

use App\Models\AuditLog;
use App\Models\CertificateRequest;
use App\Models\Course;
use App\Models\MailOutbox;
use App\Models\RetentionAggregate;
use App\Models\Selection;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PersonalDataPurgeScenarioTest extends ScenarioTestCase
{
    public function test_ctn_017_expurgo_anonimiza_titular_sem_violar_fk_e_preserva_agregados(): void
    {
        $env = $this->seedEnvironment();
        $student = $env['student'];
        $instructor = $env['instructor'];
        $user = $env['aluno'];

        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $this->createFrequency(['selection_id' => $selection->id, 'month' => 3, 'registered' => true]);
        $this->createFrequency(['selection_id' => $selection->id, 'month' => 4]);

        $course = Course::create([
            'student_id' => $student->id,
            'schoolterm_id' => $env['term']->id,
            'nomcur' => 'Bacharelado em Matematica',
            'nomund' => 'Universidade de Sao Paulo',
            'sglund' => 'USP',
        ]);

        Storage::put($env['school_record']->file_path, '%PDF-1.4 historico pessoal');

        $certificate = CertificateRequest::create([
            'selection_id' => $selection->id,
            'instructor_id' => $instructor->id,
            'instructor_name_snapshot' => 'Professor Do Ime',
            'instructor_role_snapshot' => 'Docente',
            'requested_by_user_id' => $user->id,
            'requested_codpes' => (string) $student->codpes,
            'school_term_id' => $env['term']->id,
            'requested_at' => now()->subYears(10),
            'status' => CertificateRequest::STATUS_ENVIADO,
            'protocol' => 'PROT-PII-0001',
        ]);

        $outbox = MailOutbox::create([
            'mailable' => 'App\\Mail\\NotifySelectStudent',
            'recipient' => 'aluno@ime.usp.br',
            'subject' => 'Voce foi selecionado',
            'payload' => base64_encode(serialize($student->nompes)),
            'status' => MailOutbox::STATUS_SENT,
            'attempts' => 1,
            'certificate_request_id' => $certificate->id,
        ]);

        $log = AuditLog::record(AuditLogger::SELECTION_CREATED, [
            'actor_id' => $user->id,
            'actor_codpes' => (string) $user->codpes,
            'entity_type' => Selection::class,
            'entity_id' => $selection->id,
            'before' => null,
            'after' => [
                'student_id' => $student->id,
                'codpes' => (string) $student->codpes,
                'student' => ['nompes' => $student->nompes, 'email' => $student->codema],
                'recommendations' => ['11111111', '22222222'],
                'comments' => 'comentario pessoal',
                'sitatl' => 'Ativo',
            ],
        ]);

        $this->agePersonalRecords([
            'users' => [$user->id],
            'students' => [$student->id],
            'instructors' => [$instructor->id],
            'school_records' => [$env['school_record']->id],
            'selections' => [$selection->id],
            'frequencies' => DB::table('frequencies')->where('selection_id', $selection->id)->pluck('id')->all(),
            'courses' => [$course->id],
            'audit_logs' => [$log->id],
        ]);

        DB::table('certificate_requests')->where('id', $certificate->id)->update([
            'requested_at' => now()->subYears(10),
        ]);
        DB::table('mail_outbox')->where('id', $outbox->id)->update([
            'created_at' => now()->subYears(10),
            'updated_at' => now()->subYears(10),
        ]);

        $this->artisan('monitoria:purge-personal-data')->assertExitCode(0);

        // Outbox eliminada antes da FK RESTRICT de certificate_requests.
        $this->assertDatabaseMissing('mail_outbox', ['id' => $outbox->id]);

        // Atestado retido, protocolo preservado e solicitante anonimizado.
        $certificate->refresh();
        $this->assertSame('PROT-PII-0001', $certificate->protocol);
        $this->assertNull($certificate->requested_by_user_id);
        $this->assertSame('***', $certificate->instructor_name_snapshot);
        $this->assertDatabaseHas('certificate_requests', ['id' => $certificate->id]);

        // Trilha preservada, ator anonimizado e PII mascarada.
        $freshLog = AuditLog::find($log->id);
        $this->assertNotNull($freshLog);
        $this->assertSame(AuditLogger::SELECTION_CREATED, $freshLog->action);
        $this->assertNull($freshLog->actor_id);
        $this->assertSame('', $freshLog->actor_codpes);
        $this->assertSame('***', $freshLog->after['codpes']);
        $this->assertSame('***', $freshLog->after['student']['nompes']);
        $this->assertSame('***', $freshLog->after['comments']);
        $this->assertSame(['***', '***'], $freshLog->after['recommendations']);
        $this->assertSame('Ativo', $freshLog->after['sitatl']);

        // Identidades sempre existem; nunca hard delete.
        $this->assertDatabaseHas('students', ['id' => $student->id]);
        $this->assertDatabaseHas('instructors', ['id' => $instructor->id]);
        $this->assertDatabaseHas('users', ['id' => $user->id]);

        $cleanStudent = $student->fresh();
        $this->assertSame('Titular anonimizado', $cleanStudent->nompes);
        $this->assertTrue(str_starts_with((string) $cleanStudent->codpes, 'anon-'));
        $this->assertSame('anonimizado-'.$student->id.'@anonimizado.invalid', $cleanStudent->codema);

        $cleanInstructor = $instructor->fresh();
        $this->assertSame('Titular anonimizado', $cleanInstructor->nompes);
        $this->assertTrue(str_starts_with((string) $cleanInstructor->codpes, 'anon-'));

        $cleanUser = $user->fresh();
        $this->assertSame('Titular anonimizado', $cleanUser->name);
        $this->assertLessThan(0, (int) $cleanUser->codpes);
        $this->assertSame('anonimizado-'.$user->id.'@anonimizado.invalid', $cleanUser->email);

        // Conteúdo pessoal eliminado, linha/agregado preservado.
        $record = $env['school_record']->fresh();
        $this->assertNotNull($record);
        $this->assertStringStartsWith('anonimizado/', (string) $record->file_path);
        $this->assertFalse(Storage::exists('20261/historico.pdf'));

        // Vínculos pessoais folha eliminados, mas o agregado institucional é
        // retido por seleção/turma e por período letivo (FIS-001 / CTN-017).
        $this->assertSame(0, DB::table('frequencies')->where('selection_id', $selection->id)->count());
        $this->assertDatabaseMissing('courses', ['id' => $course->id]);

        $this->assertSame([
            'rows' => 2,
            'registered' => 1,
        ], RetentionAggregate::frequenciesForSelection($selection->id));
        $this->assertSame(2, RetentionAggregate::value(
            'frequencies',
            RetentionAggregate::SCOPE_SCHOOL_TERM,
            $env['term']->id,
            RetentionAggregate::METRIC_ROWS
        ));
        $this->assertSame(1, RetentionAggregate::value(
            'courses',
            RetentionAggregate::SCOPE_SCHOOL_TERM,
            $env['term']->id,
            RetentionAggregate::METRIC_ROWS
        ));

        $cleanSelection = $selection->fresh();
        $this->assertNotNull($cleanSelection);
        $this->assertSame(0, (int) $cleanSelection->codpescad);
        $this->assertNull($cleanSelection->motdes);
        $this->assertSame($student->id, (int) $cleanSelection->student_id);

        // Evidência do expurgo com contagem por tabela e agregado retido.
        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditLogger::PRIVACY_PURGED,
        ]);
        $evidence = AuditLog::where('action', AuditLogger::PRIVACY_PURGED)->latest('id')->first();
        $this->assertSame(1, $evidence->after['tables']['mail_outbox']);
        $this->assertArrayHasKey('selections', $evidence->after['tables']);

        $retainedFrequencies = collect($evidence->after['aggregates'])->first(fn (array $row): bool => $row['table'] === 'frequencies'
            && $row['scope_type'] === RetentionAggregate::SCOPE_SELECTION
            && (int) $row['scope_id'] === (int) $selection->id
            && $row['metric'] === RetentionAggregate::METRIC_ROWS);

        $this->assertNotNull($retainedFrequencies, 'O evento privacy.purged deve refletir o agregado retido.');
        $this->assertSame(2, (int) $retainedFrequencies['value']);

        // Idempotência: segunda execução não reidentifica, não apaga agregados
        // e não duplica a contagem retida.
        $studentSnapshot = $cleanStudent->only(['codpes', 'nompes', 'codema']);
        $selectionSnapshot = $cleanSelection->only(['codpescad', 'motdes', 'student_id']);

        $this->artisan('monitoria:purge-personal-data')->assertExitCode(0);

        $this->assertSame($studentSnapshot, $student->fresh()->only(['codpes', 'nompes', 'codema']));
        $this->assertSame($selectionSnapshot, $selection->fresh()->only(['codpescad', 'motdes', 'student_id']));
        $this->assertSame([
            'rows' => 2,
            'registered' => 1,
        ], RetentionAggregate::frequenciesForSelection($selection->id));
        $this->assertSame(1, RetentionAggregate::value(
            'courses',
            RetentionAggregate::SCOPE_SCHOOL_TERM,
            $env['term']->id,
            RetentionAggregate::METRIC_ROWS
        ));
        $this->assertDatabaseHas('selections', ['id' => $selection->id]);
        $this->assertSame(1, CertificateRequest::where('id', $certificate->id)->count());
    }

    /**
     * Envelhece os registros pessoais para ficarem acima do prazo de retenção.
     *
     * @param  array<string, array<int, int|string>>  $idsByTable
     */
    private function agePersonalRecords(array $idsByTable): void
    {
        $old = now()->subYears(20);

        foreach ($idsByTable as $table => $ids) {
            if ($ids === []) {
                continue;
            }

            $updates = ['created_at' => $old];

            // `audit_logs` é a única tabela da matriz sem `updated_at`.
            if ($table !== 'audit_logs') {
                $updates['updated_at'] = $old;
            }

            DB::table($table)->whereIn('id', $ids)->update($updates);
        }
    }
}
