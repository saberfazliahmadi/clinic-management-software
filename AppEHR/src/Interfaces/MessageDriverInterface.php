<?php
namespace AppEHR\Interfaces;

use App\Models\patients_general_info;

/** One way to send a message to a patient. To add another one, write its driver and add it to MessageSender **/
interface MessageDriverInterface
{
    /** Whether the server has the settings to send with this driver **/
    public function isConfigured() : bool ;

    /** The address of this patient, or NULL when there is none that this driver can use **/
    public function addressOf(patients_general_info $patient) : ?string ;

    /** The number of characters a text may have, or NULL when there is no limit **/
    public function maximumLength() : ?int ;

    /** Tries it only once, because a second try could send the message twice.
     Throws MessageRefusedException when the provider says that it does not send the message.
     After every other exception nobody knows whether the message was sent **/
    public function send(string $address , string $text , string $name_of_clinic) : void ;
}
