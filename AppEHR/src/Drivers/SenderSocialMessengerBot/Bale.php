<?php
namespace AppEHR\Drivers\SenderSocialMessengerBot;

use App\Models\patients_general_info;
use AppEHR\Exceptions\MessageRefusedException;
use AppEHR\Exceptions\UnknownAnswerException;
use AppEHR\Interfaces\MessageDriverInterface;
use Illuminate\Support\Facades\Http;

/** https://docs.bale.ai/#sendmessage
 The token is a part of the address of the request. Never log this address or the message of an exception, which can contain it **/
class Bale implements MessageDriverInterface
{
    // Bale reads every text as Markdown and can not be told not to. These signs look the same and stay as they are
    private const SIGNS_OF_MARKDOWN = [ '*' => '∗' , '](' => '] (' , '```' => "'''" ] ;

    public function isConfigured() : bool
    {
        return (string) config('services.bale.bot_token') !== '' ;
    }

    public function addressOf(patients_general_info $patient) : ?string
    {
        // The id of the chat of the patient with the bot. No page of the app saves it yet
        $chat_id = (int) $patient->patient_from_external_platform_id ;
        return $chat_id > 0 ? (string) $chat_id : null ;
    }

    public function maximumLength() : ?int
    {
        return 4096 ;
    }

    public function send(string $address , string $text , string $name_of_clinic) : void
    {
        $response = Http::asForm()->connectTimeout(5)->timeout(10)->withoutRedirecting()
            ->post(config('services.bale.base_url').'/bot'.config('services.bale.bot_token').'/sendMessage' , [ 'chat_id' => $address , 'text' => strtr($text , self::SIGNS_OF_MARKDOWN) ]) ;

        $is_sent = $response->json('ok') ;
        if( ! is_bool($is_sent) )
        {
            throw new UnknownAnswerException($response->status()) ;
        }
        if( ! $is_sent )
        {
            throw new MessageRefusedException((int) ($response->json('error_code') ?? $response->status())) ;
        }
    }
}
