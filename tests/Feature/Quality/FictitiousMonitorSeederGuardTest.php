<?php

namespace Tests\Feature\Quality;

use App\Models\Department;
use App\Models\Student;
use Database\Seeders\FictitiousMonitorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FictitiousMonitorSeederGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_ficticio_nao_executa_em_producao(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->seed(FictitiousMonitorSeeder::class);

        $this->assertDatabaseMissing('departments', ['codset' => 5000]);
        $this->assertDatabaseMissing('students', ['codpes' => '9998777']);
        $this->assertSame(0, Student::where('codpes', '9998777')->count());
        $this->assertSame(0, Department::where('codset', 5000)->count());
    }
}
