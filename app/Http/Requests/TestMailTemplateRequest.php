<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class TestMailTemplateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return Gate::any(['Editar E-mails', 'Disparar emails']);
    }

    /**
     * O destinatário do teste nunca vem do formulário (DTC-016/SEG-011):
     * qualquer valor enviado é descartado e substituído pelo e-mail do
     * operador autenticado antes da validação.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => $this->user()?->email,
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'mailtemplate_id' => 'required|numeric|exists:App\Models\MailTemplate,id',
            'email' => 'required|email|max:255',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'Não foi possível identificar o e-mail do operador para o envio de teste.',
            'email.email' => 'O e-mail do operador é inválido para o envio de teste.',
        ];
    }
}
