<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\RecommendationController;
use App\Http\Requests\DownloadPublicNoticeRequest;
use App\Http\Requests\StoreActivityRequest;
use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\StoreFrequencyRequest;
use App\Http\Requests\StoreInstructorRequest;
use App\Http\Requests\StoreRecommendationRequest;
use App\Http\Requests\StoreStudentRequest;
use App\Http\Requests\UpdateActivityRequest;
use App\Http\Requests\UpdateDepartmentRequest;
use App\Http\Requests\UpdateInstructorRequest;
use App\Http\Requests\UpdateRecommendationRequest;
use App\Http\Requests\UpdateSelectionRequest;
use App\Http\Requests\UpdateStudentRequest;
use App\Policies\FrequencyPolicy;
use App\Policies\RecommendationPolicy;
use App\Policies\SelectionPolicy;
use App\Policies\StudentPolicy;
use App\Providers\BroadcastServiceProvider;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeadCodeRemovedTest extends TestCase
{
    public function test_controllers_de_stub_foram_removidos(): void
    {
        foreach ([
            ActivityController::class,
            DepartmentController::class,
            RecommendationController::class,
        ] as $class) {
            $this->assertFalse(class_exists($class), "{$class} deveria ter sido removida.");
        }
    }

    public function test_requests_bloqueados_foram_removidos(): void
    {
        foreach ([
            StoreActivityRequest::class,
            UpdateActivityRequest::class,
            StoreDepartmentRequest::class,
            UpdateDepartmentRequest::class,
            StoreRecommendationRequest::class,
            UpdateRecommendationRequest::class,
            StoreStudentRequest::class,
            UpdateStudentRequest::class,
            StoreInstructorRequest::class,
            UpdateInstructorRequest::class,
            StoreFrequencyRequest::class,
            UpdateSelectionRequest::class,
            DownloadPublicNoticeRequest::class,
        ] as $class) {
            $this->assertFalse(class_exists($class), "{$class} deveria ter sido removida.");
        }
    }

    public function test_policies_nao_registradas_foram_removidas(): void
    {
        foreach ([
            FrequencyPolicy::class,
            RecommendationPolicy::class,
            StudentPolicy::class,
            SelectionPolicy::class,
        ] as $class) {
            $this->assertFalse(class_exists($class), "{$class} deveria ter sido removida.");
        }
    }

    public function test_rotas_de_stub_foram_removidas(): void
    {
        foreach ([
            'students.create', 'students.store', 'students.show', 'students.edit', 'students.update',
            'instructors.create', 'instructors.store', 'instructors.show', 'instructors.edit', 'instructors.update',
            'users.create', 'users.store', 'users.show', 'users.destroy',
            'schoolterms.show', 'selections.update',
        ] as $name) {
            $this->assertFalse(Route::has($name), "Rota {$name} deveria ter sido removida.");
        }
    }

    public function test_api_user_e_download_post_nao_existem(): void
    {
        $this->get('/api/user')->assertNotFound();
        $this->assertFalse(Route::has('schoolterms.download'));
        // O caminho agora só casa com a rota de update do recurso (405), nunca
        // com um endpoint público de download por caminho.
        $this->post('/schoolterms/download', ['path' => '20261/edital.pdf'])->assertStatus(405);
    }

    public function test_broadcast_morto_nao_registra_canal_nem_provider(): void
    {
        $this->assertFalse(class_exists(BroadcastServiceProvider::class));
        $this->assertFileDoesNotExist(base_path('routes/channels.php'));
        $this->assertFileDoesNotExist(base_path('routes/api.php'));

        $hasBroadcastAuth = collect(Route::getRoutes())->contains(
            fn ($route) => $route->uri() === 'broadcasting/auth'
        );

        $this->assertFalse($hasBroadcastAuth, 'A rota broadcasting/auth não deveria estar registrada.');
    }

    public function test_sanctum_e_tokens_pessoais_foram_removidos(): void
    {
        // Não existe rota de API nem consumidor de token pessoal: o pacote e a
        // configuração são resíduos e não podem voltar (ETP-049/DTC-015).
        $this->assertFalse(class_exists(Sanctum::class));
        $this->assertFileDoesNotExist(base_path('config/sanctum.php'));

        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('laravel/sanctum', $composer['require'] ?? []);
        $this->assertArrayNotHasKey('laravel/sanctum', $composer['require-dev'] ?? []);
    }
}
