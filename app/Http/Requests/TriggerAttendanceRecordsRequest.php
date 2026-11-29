<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TriggerAttendanceRecordsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return \Illuminate\Support\Facades\Gate::allows('Disparar emails');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $rules = [
            'frequencies_id' => 'required|array',
            'frequencies_id.*' => 'required|numeric|exists:App\Models\Frequency,id',
        ];

        return $rules;
    }
}
