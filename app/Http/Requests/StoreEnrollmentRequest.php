<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreEnrollmentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $observacoesMax = (int) config('monitoria.forms.observacoes_max', 16383);
        $preferences = implode(',', (array) config('monitoria.forms.enrollment_preference', [
            'Diurno',
            'Noturno',
            'Indiferente',
        ]));

        $rules = [
            'school_class_id' => 'required|numeric|exists:App\Models\SchoolClass,id',
            'disponibilidade_diurno' => 'sometimes|bool',
            'disponibilidade_noturno' => 'sometimes|bool',
            'voluntario' => 'sometimes|bool',
            'observacoes' => 'nullable|max:'.$observacoesMax,
            'preferencia_horario' => 'required|in:'.$preferences,
            'scholarships' => 'sometimes|array',
            'scholarships.*' => 'required|numeric|exists:App\Models\Scholarship,id',
        ];

        return $rules;
    }
}
