<?php

namespace App\Rules;

use App\Support\MailTemplatePlaceholders;
use Illuminate\Contracts\Validation\Rule;

class AllowedMailTemplatePlaceholders implements Rule
{
    private ?string $mailClass = null;

    public function passes($attribute, $value): bool
    {
        $this->mailClass = $this->resolveMailClass();
        $unknown = MailTemplatePlaceholders::unknownRoots((string) $value, $this->mailClass);

        return $unknown === [];
    }

    public function message(): string
    {
        $unknown = $this->mailClass === null
            ? 'selecione uma aplicação válida'
            : implode(', ', array_diff(
                MailTemplatePlaceholders::rootsIn((string) request()->input('body')),
                MailTemplatePlaceholders::for($this->mailClass)
            ));

        return 'O template usa placeholder(s) fora do catálogo oficial da mensagem: '.$unknown.'.';
    }

    private function resolveMailClass(): ?string
    {
        $raw = request()->input('description_and_mail_class');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? ($decoded['mail_class'] ?? null) : null;
    }
}
