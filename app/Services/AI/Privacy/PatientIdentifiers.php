<?php
namespace App\Services\AI\Privacy;

use JsonSerializable;

/** The known data of one patient, which has to disappear from the texts. It is never sent, logged or shown **/
final class PatientIdentifiers implements JsonSerializable
{
    public function __construct(
        #[\SensitiveParameter] public readonly ?string $first_name = null ,
        #[\SensitiveParameter] public readonly ?string $last_name = null ,
        #[\SensitiveParameter] public readonly ?string $mobile_number = null ,
        #[\SensitiveParameter] public readonly ?string $phone_number = null ,
        #[\SensitiveParameter] public readonly ?string $email = null ,
        #[\SensitiveParameter] public readonly ?string $address = null ,
        #[\SensitiveParameter] public readonly ?string $national_number = null ,
        #[\SensitiveParameter] public readonly ?string $external_id = null ,
    )
    {
    }

    public function __debugInfo() : array
    {
        return [] ;
    }

    public function jsonSerialize() : array
    {
        return [] ;
    }
}
