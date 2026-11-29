<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class DeadCodeRemovedTest extends TestCase
{
    public function test_controllers_de_stub_foram_removidos(): void
    {
        foreach ([
            \App\Http\Controllers\ActivityController::class,
            \App\Http\Controllers\DepartmentController::class,
            \App\Http\Controllers\RecommendationController::class,
        ] as $class) {
            $this->assertFalse(class_exists($class), "{$class} deveria ter sido removida.");
        }
    }

    public function test_requests_bloqueados_foram_removidos(): void
    {
        foreach ([
            \App\Http\Requests\StoreActivityRequest::class,
            \App\Http\Requests\UpdateActivityRequest::class,
            \App\Http\Requests\StoreDepartmentRequest::class,
            \App\Http\Requests\UpdateDepartmentRequest::class,
            \App\Http\Requests\StoreRecommendationRequest::class,
            \App\Http\Requests\UpdateRecommendationRequest::class,
            \App\Http\Requests\StoreStudentRequest::class,
            \App\Http\Requests\UpdateStudentRequest::class,
            \App\Http\Requests\StoreInstructorRequest::class,
            \App\Http\Requests\UpdateInstructorRequest::class,
            \App\Http\Requests\StoreFrequencyRequest::class,
            \App\Http\Requests\UpdateSelectionRequest::class,
            \App\Http\Requests\DownloadPublicNoticeRequest::class,
        ] as $class) {
            $this->assertFalse(class_exists($class), "{$class} deveria ter sido removida.");
        }
    }

    public function test_policies_nao_registradas_foram_removidas(): void
    {
        foreach ([
            \App\Policies\FrequencyPolicy::class,
            \App\Policies\RecommendationPolicy::class,
            \App\Policies\StudentPolicy::class,
            \App\Policies\SelectionPolicy::class,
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
        $this->assertFalse(class_exists(\App\Providers\BroadcastServiceProvider::class));
        $this->assertFileDoesNotExist(base_path('routes/channels.php'));
        $this->assertFileDoesNotExist(base_path('routes/api.php'));

        $hasBroadcastAuth = collect(Route::getRoutes())->contains(
            fn ($route) => $route->uri() === 'broadcasting/auth'
        );

        $this->assertFalse($hasBroadcastAuth, 'A rota broadcasting/auth não deveria estar registrada.');
    }
}
