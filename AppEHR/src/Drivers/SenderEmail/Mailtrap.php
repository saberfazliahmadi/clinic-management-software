<?php
namespace AppEHR\Drivers\SenderEmail;

use App\LogTypes\LogTypes;
use App\Mail\EHRDetialsSent;
use Illuminate\Support\Facades\Mail;

// To check Emails were sent, check your account on https://mailtrap.io
// Put your own Mailtrap account details in the .env file, never in this file (keys are listed in .env.example)
/**
MAIL_MAILER=smtp
MAIL_HOST=smtp.mailtrap.io
MAIL_PORT=2525
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_ENCRYPTION=tls
 */
class Mailtrap
{
    public function send( $detail , $message )
    {
        Mail::to('example@example.com')->send(new EHRDetialsSent($detail , $message));

        // An email that can not be sent throws an exception
        LogTypes::runNormalLog('The Mailtrap Email was Successfully sent') ;
    }
}