<?php
namespace App\Services\AI;

use App\Services\AI\Results\AiResult;

/** Belongs next to everything the AI service shows **/
class AiNotice
{
    public const TEXT = 'Engineering and research prototype. It is not a certified medical device (no CE or MDR certification) and must not be used for diagnosis or treatment. Doctors decide on their own.' ;

    // The owner of a clinic is usually not the person who runs the server, so there are no technical details here
    private const REASONS =
    [
        AiResult::DISABLED      => 'The AI service is turned off on this server.' ,
        AiResult::MISCONFIGURED => 'The AI service is turned on, but its settings are not complete. Please tell the person who runs this server.' ,
        AiResult::REFUSED       => 'The AI service does not accept our requests. Please tell the person who runs this server.' ,
    ];
    private const NO_ANSWER = 'The AI service does not answer at the moment. We ask it again after 30 seconds.' ;

    /** @param array<string , string> $reasons of a page that can say more than the list above **/
    public static function explain(AiResult $result , array $reasons = []) : string
    {
        return ($reasons + self::REASONS)[$result->reason()] ?? self::NO_ANSWER ;
    }
}
