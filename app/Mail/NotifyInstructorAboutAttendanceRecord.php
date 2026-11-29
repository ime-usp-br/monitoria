<?php

namespace App\Mail;

use App\Mail\Concerns\HasOutboxHeader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use App\Models\MailTemplate;
use App\Models\Frequency;
use App\Models\Instructor;
use App\Models\Selection;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;
use Illuminate\Support\Facades\Log;

class NotifyInstructorAboutAttendanceRecord extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, HasOutboxHeader;

    public $schoolclass, $instructor, $student, $month, $year, $period, $link, $mailtemplate;

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct(Frequency $frequency, $link, MailTemplate $mailtemplate, ?Instructor $instructor = null)
    {
        $this->schoolclass = $frequency->schoolclass;
        $this->instructor = $instructor ?? $frequency->schoolclass->requisition?->instructor;
        $this->student = $frequency->student;
        $this->month = $frequency->month;
        $this->year = $frequency->schoolclass->schoolterm->year;
        $this->period = $frequency->schoolclass->schoolterm->period;
        $this->link = $link;
        $this->mailtemplate = $mailtemplate;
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

        $selection = Selection::where('student_id', $this->student->id)
                            ->where('school_class_id', $this->schoolclass->id)
                            ->first();
    
        if (!$selection || $selection->sitatl !== 'Ativo') {
            Log::info('Email de frequência cancelado para monitor desligado.', [
                'school_class_id' => $this->schoolclass->id,
            ]);
            return null;
        }

        $cssToInlineStyles = new CssToInlineStyles();

        $subject = app(\App\Services\MailTemplateRenderer::class)->render(
            html_entity_decode($this->mailtemplate->subject),
            [
                "schoolclass"=>$this->schoolclass,
                "instructor"=>$this->instructor,
                "student"=>$this->student,
                "month"=>$this->month,
                "year"=>$this->year,
                "period"=>$this->period,
                "link"=>$this->link,
            ]
        );
        
        $body = app(\App\Services\MailTemplateRenderer::class)->render(
            html_entity_decode($this->mailtemplate->body),
            [
                "schoolclass"=>$this->schoolclass,
                "instructor"=>$this->instructor,
                "student"=>$this->student,
                "month"=>$this->month,
                "year"=>$this->year,
                "period"=>$this->period,
                "link"=>$this->link,
            ]
        );

        $css = file_get_contents(base_path() . '/public/css/mail.css');

        return $this->html($cssToInlineStyles->convert($body, $css))
                    ->subject($subject);
    }
}
