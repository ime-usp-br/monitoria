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
        $nameMax = (int) config('monitoria.forms.mail_template_name_max', 255);
        $subjectMax = (int) config('monitoria.forms.mail_template_subject_max', 256);
        $bodyMax = (int) config('monitoria.forms.mail_template_body_max', 8192);
        $frequencies = implode(',', (array) config('monitoria.forms.mail_frequencies', [
            'Manual',
            'Única',
            'Mensal',
            'Inicio do período de avaliação',
            'Final do período de avaliação',
        ]));

        $rules = [
            'name' => 'required|string|max:'.$nameMax,
            'description_and_mail_class' => 'required',
            'subject' => ['required', 'max:'.$subjectMax, new SafeMailTemplate, new AllowedMailTemplatePlaceholders],
            'body' => ['required', 'max:'.$bodyMax, new SafeMailTemplate, new AllowedMailTemplatePlaceholders],
            'sending_frequency' => 'required|in:'.$frequencies,
            'sending_date' => 'required_unless:sending_frequency,Manual',
            'sending_hour' => 'required_unless:sending_frequency,Manual',
        ];

        return $rules;
    }
}
