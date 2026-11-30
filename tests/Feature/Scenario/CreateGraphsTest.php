<?php

namespace Tests\Feature\Scenario;

use App\Models\SchoolTerm;
use App\Services\Reports\ReportGraphService;
use Illuminate\Support\Facades\File;
use PDO;

class CreateGraphsTest extends ScenarioTestCase
{
    private function pdo(): PDO
    {
        $connection = config('database.connections.mysql');
        $pdo = new PDO(
            'mysql:host='.$connection['host'].';port='.$connection['port'].';dbname='.$connection['database'],
            $connection['username'],
            $connection['password']
        );
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    public function test_courses_vazio_nao_quebra_e_gera_legenda(): void
    {
        $pdo = $this->pdo();

        $year = 2099;
        $pdo->prepare('delete from school_terms where year = ?')->execute([$year]);
        $pdo->prepare(
            'insert into school_terms (year, period, status, max_enrollments, public_notice_file_path, created_at, updated_at) values (?, ?, ?, ?, ?, now(), now())'
        )->execute([$year, '2° Semestre', 'Encerrado', 1, '']);
        $termId = (int) $pdo->lastInsertId();

        $directory = app(ReportGraphService::class)->outputDirectory($termId);
        File::deleteDirectory($directory);

        try {
            $term = new SchoolTerm();
            $term->setAttribute('id', $termId);

            app(ReportGraphService::class)->generate($term);

            $this->assertFileExists($directory.'/monitorias_por_departamento.jpg');
            $this->assertFileExists($directory.'/monitorias_pie_'.$termId.'.jpg');
        } finally {
            File::deleteDirectory($directory);
            $pdo->prepare('delete from school_terms where id = ?')->execute([$termId]);
        }
    }

    public function test_ctn_012_graficos_contam_apenas_ativo_e_concluido(): void
    {
        $pdo = $this->pdo();

        $year = 2098;
        $pdo->prepare('delete from school_terms where year = ?')->execute([$year]);

        $pdo->prepare(
            'insert into school_terms (year, period, status, max_enrollments, public_notice_file_path, created_at, updated_at) values (?, ?, ?, ?, ?, now(), now())'
        )->execute([$year, '1° Semestre', 'Encerrado', 5, '']);
        $termId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'insert into departments (codset, nomabvset, nomset, sglund, nomund, created_at, updated_at) values (?, ?, ?, ?, ?, now(), now())'
        )->execute([5998, 'MAC', 'Departamento CTN012', 'IME', 'Instituto de Matematica e Estatistica']);
        $departmentId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'insert into instructors (department_id, codpes, nompes, codema, created_at, updated_at) values (?, ?, ?, ?, now(), now())'
        )->execute([$departmentId, '99119999', 'Professor CTN012', 'ctn012.docente@ime.usp.br']);
        $instructorId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'insert into school_classes (school_term_id, department_id, codtur, coddis, nomdis, created_at, updated_at) values (?, ?, ?, ?, ?, now(), now())'
        )->execute([$termId, $departmentId, '2098101', 'MAC9999', 'Disciplina CTN012']);
        $classId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'insert into requisitions (instructor_id, school_class_id, requested_number, priority, created_at, updated_at) values (?, ?, ?, ?, now(), now())'
        )->execute([$instructorId, $classId, 2, '1']);
        $requisitionId = (int) $pdo->lastInsertId();

        $statuses = [
            'Ativo',
            'Concluído',
            'Aguardando Confirmação',
            'Recusado',
            'Desligado',
        ];
        $studentCodpes = [];

        foreach ($statuses as $index => $status) {
            $codpes = (string) (9100000 + $index);
            $studentCodpes[] = $codpes;

            $pdo->prepare(
                'insert into students (codpes, nompes, codema, created_at, updated_at) values (?, ?, ?, now(), now())'
            )->execute([$codpes, 'Aluno CTN012 '.$index, 'ctn012'.$index.'@ime.usp.br']);
            $studentId = (int) $pdo->lastInsertId();

            $pdo->prepare(
                'insert into enrollments (school_class_id, student_id, voluntario, disponibilidade_diurno, disponibilidade_noturno, preferencia_horario, created_at, updated_at) values (?, ?, 0, 0, 0, ?, now(), now())'
            )->execute([$classId, $studentId, 'Manhã']);
            $enrollmentId = (int) $pdo->lastInsertId();

            $pdo->prepare(
                'insert into selections (student_id, school_class_id, school_term_id, enrollment_id, requisition_id, selecionado_sem_inscricao, codpescad, sitatl, created_at, updated_at) values (?, ?, ?, ?, ?, 0, 1, ?, now(), now())'
            )->execute([$studentId, $classId, $termId, $enrollmentId, $requisitionId, $status]);
        }

        $directory = app(ReportGraphService::class)->outputDirectory($termId);
        File::deleteDirectory($directory);

        try {
            $term = new SchoolTerm();
            $term->setAttribute('id', $termId);

            app(ReportGraphService::class)->generate($term);

            $summaryPath = $directory.'/monitorias_summary.json';
            $this->assertFileExists($summaryPath);

            $summary = json_decode(File::get($summaryPath), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame(2, $summary['totals']['elected'], 'Eleitos devem somar apenas Ativo + Concluído.');
            $this->assertSame(1, $summary['totals']['pending']);
            $this->assertSame(1, $summary['totals']['refused']);
            $this->assertSame(2, $summary['by_department']['MAC']['elected']);
            $this->assertSame(1, $summary['by_department']['MAC']['pending']);
            $this->assertSame(1, $summary['by_department']['MAC']['refused']);
        } finally {
            File::deleteDirectory($directory);

            // Ordem compatível com as FKs RESTRICT de 2026_11_29_000002:
            // filhos antes dos pais (selections -> enrollments -> requisitions
            // -> school_classes -> instructors -> school_terms/departments).
            $pdo->prepare('delete from selections where school_class_id = ?')->execute([$classId]);
            $pdo->prepare('delete from enrollments where school_class_id = ?')->execute([$classId]);
            $pdo->prepare('delete from requisitions where school_class_id = ?')->execute([$classId]);
            $pdo->prepare('delete from school_classes where id = ?')->execute([$classId]);
            $pdo->prepare('delete from instructors where id = ?')->execute([$instructorId]);
            $pdo->prepare('delete from school_terms where id = ?')->execute([$termId]);
            $pdo->prepare('delete from departments where id = ?')->execute([$departmentId]);

            $placeholders = implode(',', array_fill(0, count($studentCodpes), '?'));
            $pdo->prepare('delete from students where codpes in ('.$placeholders.')')->execute($studentCodpes);
        }
    }
}
