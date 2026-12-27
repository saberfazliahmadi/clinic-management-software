<?php
namespace AppEHR;

use AppEHR\Drivers\SenderEmail\Email;
use AppEHR\Drivers\SenderSms\KavehNegar;
use AppEHR\Drivers\SenderSocialMessengerBot\Bale;
use Illuminate\Support\Manager;

/** Strategy Design Pattern: MessageSenderFacade::driver('sms') gives the driver of this channel.
 Do not send with a driver directly, PatientMessagesService checks the address and the credit first **/
class MessageSender extends Manager
{
    // The channels that a user can choose, with their names on the pages
    const CHANNELS = [ 'email' => 'Email' , 'sms' => 'SMS' , 'bale' => 'Bale' ] ;

    public function getDefaultDriver()
    {
        return 'email' ;
    }

    public function createEmailDriver()
    {
        return new Email() ;
    }

    public function createSmsDriver()
    {
        return new KavehNegar() ;
    }

    public function createBaleDriver()
    {
        return new Bale() ;
    }
}
