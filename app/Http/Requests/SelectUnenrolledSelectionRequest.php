<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SelectUnenrolledSelectionRequest extends FormRequest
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
        return [
            'school_class_id' => 'required|numeric|exists:App\Models\SchoolClass,id',
            'codpes' => 'required|numeric',
            'dispensar_historico' => 'sometimes|bool',
            'motivo_dispensa' => 'nullable|max:512',
            'requisition_id' => 'nullable|numeric|exists:App\Models\Requisition,id',
            'justificativa_cota' => 'nullable|string|max:1000',
        ];
    }
}