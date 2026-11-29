<?php

namespace App\Mail;

use App\Mail\Concerns\HasOutboxHeader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use App\Models\Student;
use App\Models\SchoolClass;
use App\Models\Selection;
use App\Models\Instructor;
use App\Models\MailTemplate;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

class NotifyInstructorAboutEvaluation extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, HasOutboxHeader;

    public $student, $instructor, $schoolclass, $selection, $link, $mailtemplate;

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct(Selection $selection, $link, MailTemplate $mailtemplate, ?Instructor $instructor = null)
    {
        $this->student = $selection->student;
        $this->instructor = $instructor ?? $selection->requisition?->instructor;
        $this->schoolclass = $selection->schoolclass;
        $this->selection = $selection;
        $this->mailtemplate = $mailtemplate;
        $this->link = $link;
        $this->afterCommit();
    }

    /**
     * Build the message.
     *
     * @return $this
     */
    public function build()
    {
        $this->attachOutboxHeader();

        $cssToInlineStyles = new CssToInlineStyles();
        
        $subject = app(\App\Services\MailTemplateRenderer::class)->render(
            html_entity_decode($this->mailtemplate->subject),
            [
                "schoolclass"=>$this->schoolclass,
                "student"=>$this->student,
                "instructor"=>$this->instructor,
                "selection"=>$this->selection,
                "link"=>$this->link,
            ]
        );
        
        $body = app(\App\Services\MailTemplateRenderer::class)->render(
            html_entity_decode($this->mailtemplate->body),
            [
                "schoolclass"=>$this->schoolclass,
                "student"=>$this->student,
                "instructor"=>$this->instructor,
                "selection"=>$this->selection,
                "link"=>$this->link,
            ]
        );

        $css = file_get_contents(base_path() . '/public/css/mail.css');

        return $this->html($cssToInlineStyles->convert($body, $css))
                    ->subject($subject);
    }
}
