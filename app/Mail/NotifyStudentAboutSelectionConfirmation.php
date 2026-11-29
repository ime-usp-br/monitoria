<?php

namespace App\Mail;

use App\Mail\Concerns\HasOutboxHeader;
use App\Models\MailTemplate;
use App\Models\Selection;
use App\Services\MailTemplateRenderer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

class NotifyStudentAboutSelectionConfirmation extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, HasOutboxHeader;

    public $student, $schoolclass, $selection, $link, $mailtemplate;

    public function __construct(Selection $selection, string $link, MailTemplate $mailtemplate)
    {
        $this->student = $selection->student;
        $this->schoolclass = $selection->schoolclass;
        $this->selection = $selection;
        $this->link = $link;
        $this->mailtemplate = $mailtemplate;
        $this->afterCommit();
    }

    public function build()
    {
        $this->attachOutboxHeader();

        $cssToInlineStyles = new CssToInlineStyles();

        $variables = [
            'schoolclass' => $this->schoolclass,
            'student' => $this->student,
            'selection' => $this->selection,
            'link' => $this->link,
        ];

        $renderer = app(MailTemplateRenderer::class);

        $subject = $renderer->render(html_entity_decode($this->mailtemplate->subject), $variables);
        $body = $renderer->render(html_entity_decode($this->mailtemplate->body), $variables);

        $css = file_get_contents(base_path() . '/public/css/mail.css');

        return $this->html($cssToInlineStyles->convert($body, $css))
            ->subject($subject);
    }
}
