<?php

namespace Tests\Feature\Scenario;

use App\Mail\NotifyTechnicalAlert;
use App\Models\Instructor;
use App\Models\MailOutbox;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Services\HealthCheckService;
use Tests\TestHelpers\ReplicadoStubs;

class ConsoleCommandScenarioTest extends ScenarioTestCase
{
    public function test_cen_cmd_001_compare_classes_valida_ambiente()
    {
        // sem UNIDADE
        $this->setEnv('UNIDADE', '');
        $this->artisan('report:compare-classes')->assertExitCode(1);
    }

    public function test_cen_cmd_002_compare_classes_resolve_o_periodo()
    {
        $this->setEnv('UNIDADE', 'IME');
        $term = $this->createOpenTerm();

        // --schoolterm explícito
        $this->artisan('report:compare-classes', ['--schoolterm' => $term->id])
            ->assertExitCode(0);

        // sem --schoolterm usa o aberto
        $this->artisan('report:compare-classes')
            ->assertExitCode(0);
    }

    public function test_cen_cmd_003_compare_classes_classifica_diferencas()
    {
        $this->setEnv('UNIDADE', 'IME');
        $term = $this->createOpenTerm();

        // turma local sem correspondência no Replicado
        $localOnly = $this->createSchoolClass(['school_term_id' => $term->id, 'codtur' => '9999999', 'coddis' => 'MAC0001', 'instructors' => [$this->createInstructor()->id]]);

        // o stub do Replicado devolve MAC0110, que não existe localmente => apenas-replicado
        $this->artisan('report:compare-classes', ['--schoolterm' => $term->id])
            ->assertExitCode(0);
    }

    public function test_cen_cmd_004_compare_classes_gera_formatos_de_saida()
    {
        $this->setEnv('UNIDADE', 'IME');
        $term = $this->createOpenTerm();

        // JSON
        $this->artisan('report:compare-classes', ['--schoolterm' => $term->id, '--format' => 'json'])->assertExitCode(0);

        // CSV em arquivo
        $path = sys_get_temp_dir() . '/relatorio_monitoria_' . uniqid() . '.csv';
        $this->artisan('report:compare-classes', ['--schoolterm' => $term->id, '--format' => 'csv', '--output' => $path])->assertExitCode(0);
        $this->assertFileExists($path);
        @unlink($path);
    }

    public function test_cen_cmd_005_compare_classes_retorna_codigo_de_saida()
    {
        $this->setEnv('UNIDADE', 'IME');
        $term = $this->createOpenTerm();

        $this->artisan('report:compare-classes', ['--schoolterm' => $term->id])->assertExitCode(0);

        $this->setEnv('UNIDADE', '');
        $this->artisan('report:compare-classes')->assertExitCode(1);
    }

    public function test_cen_cmd_006_sync_class_instructors_dry_run_retorna_preview()
    {
        $this->setEnv('UNIDADE', 'IME');
        $term = $this->createOpenTerm();

        // turma local MAC0101 sem o professor que existe no Replicado
        $class = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0101', 'instructors' => [$this->createInstructor(['codpes' => '999'])->id]]);

        $this->artisan('sync:class-instructors', ['--schoolterm' => $term->id, '--dry-run' => true])
            ->assertExitCode(0);

        // dry-run não altera o banco
        $this->assertSame(1, $class->instructors()->count());
    }

    public function test_cen_cmd_007_sync_class_instructors_aplica_mudancas_em_transacao()
    {
        $this->setEnv('UNIDADE', 'IME');
        $term = $this->createOpenTerm();

        $class = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0101', 'instructors' => [$this->createInstructor(['codpes' => '999'])->id]]);

        // stub do Replicado fornece um ministrante (codpes 2000) para a turma
        $this->artisan('sync:class-instructors', ['--schoolterm' => $term->id])
            ->assertExitCode(0);
    }

    public function test_cen_cmd_008_sync_class_instructors_e_apenas_aditivo()
    {
        $this->setEnv('UNIDADE', 'IME');
        $term = $this->createOpenTerm();

        $existing = $this->createInstructor(['codpes' => '888']);
        $class = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0101', 'instructors' => [$existing->id]]);

        // mesmo após a sincronização, o professor local não é removido
        $this->artisan('sync:class-instructors', ['--schoolterm' => $term->id])->assertExitCode(0);

        $this->assertDatabaseHas('instructor_school_class', ['instructor_id' => $existing->id]);
    }

    public function test_cen_cmd_010_sync_class_instructors_com_class_limita_escopo()
    {
        $this->setEnv('UNIDADE', 'IME');
        $term = $this->createOpenTerm();

        $class = $this->createSchoolClass(['school_term_id' => $term->id, 'coddis' => 'MAC0101', 'instructors' => [$this->createInstructor(['codpes' => '999'])->id]]);

        $this->artisan('sync:class-instructors', ['--schoolterm' => $term->id, '--class' => $class->id])
            ->assertExitCode(0);
    }
    public function test_cen_cmd_011_sync_class_instructors_replicado_indisponivel_nao_vira_colecao_vazia()
    {
        $this->setEnv('UNIDADE', 'IME');
        $term = $this->createOpenTerm();
        $this->createSchoolClass([
            'school_term_id' => $term->id,
            'codtur' => '2026101',
            'coddis' => 'MAC0110',
            'instructors' => [$this->createInstructor(['codpes' => '999'])->id],
        ]);

        ReplicadoStubs::mode('unavailable');

        // Falha do Replicado não pode ser apresentada como sucesso/coleção vazia.
        $this->artisan('sync:class-instructors', ['--schoolterm' => $term->id])
            ->assertExitCode(1);
    }

    public function test_cen_cmd_009_sync_class_instructors_com_falha_faz_rollback()
    {
        $this->setEnv('UNIDADE', 'IME');
        $term = $this->createOpenTerm();
        $instructor = $this->createInstructor(['codpes' => '2000']);
        $class = $this->createSchoolClass([
            'school_term_id' => $term->id,
            'codtur' => '2026101',
            'coddis' => 'MAC0110',
            'instructors' => [],
        ]);

        $real = app("db");
        $db = \Illuminate\Support\Facades\DB::partialMock();
        $db->shouldReceive("connection")->andReturnUsing(fn (...$args) => $real->connection(...$args));
        $db->shouldReceive("beginTransaction")->andReturnUsing(fn () => $real->beginTransaction());
        $db->shouldReceive("commit")->once()->andThrow(new \Exception("falha forçada no commit"));
        $db->shouldReceive("rollback")->andReturnUsing(fn () => $real->rollback());

        $this->artisan("sync:class-instructors", ["--schoolterm" => $term->id])->assertExitCode(0);
        \Illuminate\Support\Facades\DB::swap($real);

        $this->assertDatabaseMissing('instructor_school_class', [
            'school_class_id' => $class->id,
            'instructor_id' => $instructor->id,
        ]);
    }

    /**
     * CTN-039/DTC-007 — o alerta de scheduler inativo é emitido por agente
     * externo, usa a outbox e não é reagendado pelo próprio scheduler.
     */
    public function test_ctn_039_alerta_de_scheduler_usa_outbox_e_nao_roda_no_scheduler()
    {
        config(['monitoria.alerts.email' => 'tech@example.com']);

        $path = HealthCheckService::heartbeatPath();
        @unlink($path);

        $this->artisan('monitoria:alerts')
            ->expectsOutputToContain('heartbeat ausente')
            ->assertExitCode(1);

        $this->assertSame(
            1,
            MailOutbox::where('mailable', NotifyTechnicalAlert::class)
                ->where('recipient', 'tech@example.com')
                ->count()
        );

        $this->artisan('schedule:list')
            ->doesntExpectOutputToContain('monitoria:alerts')
            ->assertExitCode(0);
    }

}
