<?php

namespace App\Http\Controllers;

use App\Models\Instructor;
use App\Models\Student;
use App\Models\User;
use App\Services\Replicado\ReplicadoUnavailableException;
use Auth;
use Illuminate\Support\Facades\Log;

class MainController extends Controller
{
    public function index()
    {
        $user = Auth::user();

        if ($user) {
            if ($user->hasRole('Aluno')) {
                $this->syncStudent($user);
            }

            if ($user->hasRole('Docente')) {
                $this->syncInstructor($user);
            }
        }

        return view('main');
    }

    /**
     * Sincroniza o aluno apenas com dados reais do Replicado.
     *
     * Indisponibilidade é falha externa: não cria aluno em branco e não
     * derruba a home (INV-011/CTN-034).
     */
    private function syncStudent(User $user): void
    {
        if (blank($user->codpes)) {
            return;
        }

        try {
            $data = Student::getFromReplicadoByCodpes((string) $user->codpes);
        } catch (ReplicadoUnavailableException $exception) {
            $this->reportUnavailable('aluno', $user, $exception);

            return;
        }

        if (empty($data)) {
            return;
        }

        Student::updateOrCreate(['codpes' => (string) $user->codpes], $data);
    }

    private function syncInstructor(User $user): void
    {
        if (blank($user->codpes)) {
            return;
        }

        try {
            $data = Instructor::getFromReplicadoByCodpes((string) $user->codpes);
        } catch (ReplicadoUnavailableException $exception) {
            $this->reportUnavailable('docente', $user, $exception);

            return;
        }

        if (empty($data)) {
            return;
        }

        Instructor::updateOrCreate(['codpes' => (string) $user->codpes], $data);
    }

    private function reportUnavailable(string $vinculo, User $user, ReplicadoUnavailableException $exception): void
    {
        Log::warning('Replicado indisponível ao sincronizar '.$vinculo.'; escrita cancelada.', [
            'codpes' => $user->codpes,
            'error' => $exception->getMessage(),
        ]);

        session()->flash('alert-warning', 'Não foi possível atualizar seus dados no Replicado. Tente novamente mais tarde.');
    }
}
