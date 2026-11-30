<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MailTemplate extends Model
{
    use HasFactory;

    /**
     * Catálogo único de finalidades de e-mail (RGN-018 / DOS-027).
     *
     * A chave é o `mail_class` usado pelo motor de template e pelas consultas
     * de disparo; o valor é a descrição exibida no formulário.
     *
     * @var array<string, string>
     */
    public const MAIL_CLASSES = [
        'NotifyInstructorAboutSelectAssistant' => 'E-mail enviado aos professores ao final do processo de seleção',
        'NotifySelectStudent' => 'E-mail enviado aos monitores ao final do processo de seleção',
        'NotifyStudentAboutSelectionConfirmation' => 'E-mail de convocação para o aluno confirmar/recusar a vaga de monitoria',
        'NotifyInstructorAboutAttendanceRecord' => 'E-mail enviado aos professores sobre o registro de frequência dos monitores',
        'NotifyStudentAboutSelfEvaluation' => 'E-mail enviado aos monitores sobre a auto avaliação',
        'NotifyInstructorAboutEvaluation' => 'E-mail enviado aos professores sobre a avaliação dos monitores',
        'NotifyCertificateRequest' => 'E-mail enviado à Secretaria sobre a solicitação de Atestado de Monitoria',
    ];

    protected $fillable = [
        'name',
        'mail_class',
        'description',
        'sending_frequency',
        'sending_date',
        'sending_hour',
        'active',
        'subject',
        'body',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    /**
     * Catálogo de frequências (RGN-018): a fonte canônica continua sendo a
     * configuração, consumida pelo formulário e pelas requisições.
     *
     * @return array<int, string>
     */
    public static function sendingFrequencies(): array
    {
        return array_values((array) config('monitoria.forms.mail_frequencies', [
            'Manual',
            'Única',
            'Mensal',
            'Inicio do período de avaliação',
            'Final do período de avaliação',
        ]));
    }

    public static function isValidMailClass(?string $mailClass): bool
    {
        return $mailClass !== null && array_key_exists($mailClass, self::MAIL_CLASSES);
    }

    public static function isValidSendingFrequency(?string $frequency): bool
    {
        return $frequency !== null && in_array($frequency, self::sendingFrequencies(), true);
    }

    /**
     * Um modelo só pode ser ativado/disparado se sua configuração pertence aos
     * catálogos oficiais (RGN-018 / DOS-027).
     */
    public function hasValidConfiguration(): bool
    {
        return self::isValidMailClass($this->mail_class)
            && self::isValidSendingFrequency($this->sending_frequency);
    }

    /**
     * Unicidade lógica de modelo ativo por finalidade e frequência
     * (CTN-025 / RGN-018). A restrição física equivalente é criada pela
     * migration `unique_active_mail_templates`.
     */
    public static function hasOtherActive(string $mailClass, string $sendingFrequency, ?int $ignoreId = null): bool
    {
        return static::query()
            ->where('mail_class', $mailClass)
            ->where('sending_frequency', $sendingFrequency)
            ->where('active', true)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }
}
