<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TriggerSelectionConfirmationsRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'selections_id' => 'required|array',
            'selections_id.*' => 'required|numeric|exists:App\Models\Selection,id',
        ];
    }
}
