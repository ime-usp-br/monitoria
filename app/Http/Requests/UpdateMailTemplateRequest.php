<?php

namespace App\Http\Requests;

use App\Rules\AllowedMailTemplatePlaceholders;
use App\Rules\SafeMailTemplate;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMailTemplateRequest extends FormRequest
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
            'name' => 'required',
            'description_and_mail_class' => 'required',
            'subject' => ['required', 'max:256', new SafeMailTemplate(), new AllowedMailTemplatePlaceholders()],
            'body' => ['required', 'max:8192', new SafeMailTemplate(), new AllowedMailTemplatePlaceholders()],
            'sending_frequency' => 'required',
            'sending_date' => 'required_unless:sending_frequency,Manual',
            'sending_hour' => 'required_unless:sending_frequency,Manual',
        ];

        return $rules;
    }
}
