<?php
namespace AppEHR\Drivers\SenderEmail;

use App\Mail\EHRMessage;
use App\Models\patients_general_info;
use AppEHR\Exceptions\MessageRefusedException;
use AppEHR\Interfaces\MessageDriverInterface;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

/** Sends with the mailer of config/mail.php **/
class Email implements MessageDriverInterface
{
    public function isConfigured() : bool
    {
        $sender = (string) config('mail.from.address') ;

        // config/mail.php uses hello@example.com when MAIL_FROM_ADDRESS is not set
        return filter_var($sender , FILTER_VALIDATE_EMAIL) !== false
            && ! Str::endsWith(Str::lower($sender) , '@example.com')
            && ! $this->writesToTheLog((string) config('mail.default')) ;
    }

    public function addressOf(patients_general_info $patient) : ?string
    {
        return filter_var((string) $patient->patient_email_address , FILTER_VALIDATE_EMAIL) ?: null ;
    }

    public function maximumLength() : ?int
    {
        return null ;
    }

    public function send(string $address , string $text , string $name_of_clinic) : void
    {
        try
        {
            Mail::to($address)->send(new EHRMessage($text , $name_of_clinic)) ;
        }
        catch (UnexpectedResponseException $exception)
        {
            // Without a code the connection was closed, which can also happen after the server took the email
            throw $exception->getCode() > 0 ? new MessageRefusedException($exception->getCode()) : $exception ;
        }
    }

    /** The mailer "log" writes the address and the text of an email to laravel.log. "failover" can use it as its second mailer **/
    private function writesToTheLog(string $mailer) : bool
    {
        $settings = (array) config('mail.mailers.'.$mailer) ;
        if( ($settings['transport'] ?? '') === 'log' )
        {
            return true ;
        }
        foreach ( (array) ($settings['mailers'] ?? []) as $other_mailer )
        {
            if( $this->writesToTheLog($other_mailer) )
            {
                return true ;
            }
        }
        return false ;
    }
}
