<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSelectionRequest extends FormRequest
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
            'enrollment_id' => 'required|numeric',
            'requisition_id' => 'nullable|numeric|exists:App\Models\Requisition,id',
            'motivo_excecao' => 'nullable|string|max:1000',
            'justificativa_cota' => 'nullable|string|max:1000',
        ];

        return $rules;
    }
}
