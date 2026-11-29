<?php

namespace App\Http\Controllers;

use App\Models\Instructor;
use App\Models\Student;
use Auth;

class MainController extends Controller
{
    public function index()
    {
        $user = Auth::user();

        if ($user) {
            if ($user->hasRole('Aluno')) {
                Student::updateOrCreate(
                    ['codpes' => (string) $user->codpes],
                    Student::getFromReplicadoByCodpes($user->codpes)
                );
            }

            if ($user->hasRole('Docente')) {
                Instructor::updateOrCreate(
                    ['codpes' => (string) $user->codpes],
                    Instructor::getFromReplicadoByCodpes($user->codpes)
                );
            }
        }

        return view('main');
    }
}
