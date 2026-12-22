<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

class CourseReminderMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public array $r)
    {
    }

    public function envelope(): Envelope
    {
        $subject = $this->r['completed'] > 0
            ? "Progres Anda {$this->r['percent']}% — lanjutkan \"{$this->r['course_title']}\""
            : "Kursus \"{$this->r['course_title']}\" menunggu Anda";

        return new Envelope(subject: $subject);
    }

    public function headers(): Headers
    {
        // Tombol "Berhenti berlangganan" bawaan Gmail/Outlook.
        return new Headers(text: ['List-Unsubscribe' => '<' . $this->r['unsubscribe_url'] . '>']);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.course-reminder');
    }
}
