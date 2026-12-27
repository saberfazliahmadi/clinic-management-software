<?php
namespace AppEHR\Drivers\SenderSms;

use App\Models\patients_general_info;
use AppEHR\Exceptions\MessageRefusedException;
use AppEHR\Exceptions\UnknownAnswerException;
use AppEHR\Interfaces\MessageDriverInterface;
use Illuminate\Support\Facades\Http;

/** https://kavenegar.com/rest.html
 The key is a part of the address of the request. Never log this address or the message of an exception, which can contain it **/
class KavehNegar implements MessageDriverInterface
{
    public function isConfigured() : bool
    {
        return (string) config('services.kavenegar.api_key') !== '' ;
    }

    public function addressOf(patients_general_info $patient) : ?string
    {
        // One number only, because a comma would send the message to several people
        $mobile_number = (string) $patient->patient_mobile_number ;
        return preg_match('/^\+?[0-9]{8,15}\z/' , $mobile_number) ? $mobile_number : null ;
    }

    public function maximumLength() : ?int
    {
        return 1800 ;
    }

    public function send(string $address , string $text , string $name_of_clinic) : void
    {
        $fields = [ 'receptor' => $address , 'message' => $text ] ;
        // Without a sender Kavenegar uses the standard line of the account
        if( (string) config('services.kavenegar.sender') !== '' )
        {
            $fields['sender'] = config('services.kavenegar.sender') ;
        }

        $response = Http::asForm()->connectTimeout(5)->timeout(10)->withoutRedirecting()
            ->post(config('services.kavenegar.base_url').'/v1/'.config('services.kavenegar.api_key').'/sms/send.json' , $fields) ;

        $status = $response->json('return.status') ;
        if( ! is_int($status) )
        {
            throw new UnknownAnswerException($response->status()) ;
        }
        if( $status !== 200 )
        {
            throw new MessageRefusedException($status) ;
        }
    }
}
