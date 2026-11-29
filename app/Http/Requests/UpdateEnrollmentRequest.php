<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateEnrollmentRequest extends FormRequest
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
        $rules = [
            'disponibilidade_diurno' => 'sometimes|bool',
            'disponibilidade_noturno' => 'sometimes|bool',
            'voluntario' => 'sometimes|bool',
            'observacoes' => 'nullable|max:65500',
            'preferencia_horario' => 'nullable|string|max:255',
            'scholarships' => 'sometimes|array',
            'scholarships.*' => 'required|numeric|exists:App\Models\Scholarship,id',
        ];

        return $rules;
    }
}
