<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateFrequencyRequest extends FormRequest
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
        if (! $this->isMethod('patch')) {
            return [
                'registered' => 'sometimes|boolean',
            ];
        }

        return [
            'registered' => 'required|boolean',
        ];
    }

    public function messages()
    {
        return [
            'registered.required' => 'Informe explicitamente o estado desejado da frequência.',
            'registered.boolean' => 'O estado da frequência deve ser verdadeiro ou falso.',
        ];
    }
}
