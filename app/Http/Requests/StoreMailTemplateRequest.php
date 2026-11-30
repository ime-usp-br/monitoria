<?php

namespace App\Http\Requests;

use App\Models\MailTemplate;
use App\Rules\AllowedMailTemplatePlaceholders;
use App\Rules\SafeMailTemplate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMailTemplateRequest extends FormRequest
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

        return [
            'name' => 'required|string|max:'.$nameMax,
            'description_and_mail_class' => 'required',
            'subject' => ['required', 'max:'.$subjectMax, new SafeMailTemplate, new AllowedMailTemplatePlaceholders],
            'body' => ['required', 'max:'.$bodyMax, new SafeMailTemplate, new AllowedMailTemplatePlaceholders],
            'sending_frequency' => ['required', Rule::in(MailTemplate::sendingFrequencies())],
            'sending_date' => 'required_unless:sending_frequency,Manual',
            'sending_hour' => 'required_unless:sending_frequency,Manual',
        ];
    }

    /**
     * Valida o catálogo de finalidade e a integridade do campo combinado
     * (RGN-018 / DOS-027). Sem isso, um `mail_class` arbitrário passaria na
     * requisição e nunca dispararia, falhando em silêncio.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $application = $this->application();

            if ($application === null) {
                $validator->errors()->add('description_and_mail_class', 'Selecione uma aplicação válida.');

                return;
            }

            if (! MailTemplate::isValidMailClass($application['mail_class'])) {
                $validator->errors()->add('description_and_mail_class', 'Aplicação de e-mail inválida.');
            }

            if ($application['description'] === '' || mb_strlen($application['description']) > 256) {
                $validator->errors()->add('description_and_mail_class', 'A descrição da aplicação é inválida.');
            }
        });
    }

    /**
     * @return array{description: string, mail_class: string}|null
     */
    private function application(): ?array
    {
        $raw = $this->input('description_and_mail_class');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($decoded)
            || ! isset($decoded['mail_class'], $decoded['description'])
            || ! is_string($decoded['mail_class'])
            || ! is_string($decoded['description'])) {
            return null;
        }

        return [
            'description' => trim($decoded['description']),
            'mail_class' => $decoded['mail_class'],
        ];
    }
}
