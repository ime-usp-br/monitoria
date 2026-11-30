<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSelfEvaluationRequest extends FormRequest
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
            'student_amount' => 'required|integer|min:0',
            'homework_amount' => 'required|integer|min:0',
            'secondary_activity' => 'sometimes',
            'workload' => 'required|integer|in:0,1,2',
            'workload_reason' => 'sometimes',
            'comments' => 'sometimes|max:'.config('monitoria.forms.comments_max', 1000),
            'justificativa' => 'nullable|string|max:1000',
        ];
    }
}
