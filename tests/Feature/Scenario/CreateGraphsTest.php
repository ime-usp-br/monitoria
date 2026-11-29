<?php

namespace Tests\Feature\Scenario;

use App\Models\SchoolTerm;
use App\Services\Reports\ReportGraphService;
use Illuminate\Support\Facades\File;
use PDO;

class CreateGraphsTest extends ScenarioTestCase
{
    public function test_courses_vazio_nao_quebra_e_gera_legenda(): void
    {
        $connection = config('database.connections.mysql');
        $pdo = new PDO(
            'mysql:host='.$connection['host'].';port='.$connection['port'].';dbname='.$connection['database'],
            $connection['username'],
            $connection['password']
        );
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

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
}
