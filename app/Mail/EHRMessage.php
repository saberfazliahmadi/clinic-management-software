<?php
namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class EHRMessage extends Mailable
{
    // The name $message is used by Laravel in the views of emails
    public $message_text ;
    public $name_of_clinic ;

    public function __construct(string $message_text , string $name_of_clinic)
    {
        $this->message_text   = $message_text ;
        $this->name_of_clinic = $name_of_clinic ;
    }

    // The subject is shown on locked phones, so it says nothing about the health of the patient
    public function envelope() : Envelope
    {
        return new Envelope(subject: 'Follow-up message from '.$this->name_of_clinic) ;
    }

    // No Markdown, because it would join the lines of the medications and change signs like * and #
    public function content() : Content
    {
        return new Content(html: 'emails.EHR.message' , text: 'emails.EHR.message_plain') ;
    }
}
