<?php
namespace App\Services\AI\Tasks;

use App\LogTypes\LogTypes;
use App\Services\AI\AiSettings;
use App\Services\AI\Http\AiClient;
use App\Services\AI\Privacy\PatientIdentifiers;
use App\Services\AI\Privacy\ScrubbedParts;
use App\Services\AI\Privacy\ScrubbingFailedException;
use App\Services\AI\Results\AiResult;
use App\Services\AI\Results\MedicationReport;

/** Asks the AI service about conflicts between a prescription and the record of a patient. It only reads and never saves anything.
 It has its own switch (AI_CLINICAL_CHECKS), because this is the only task that sends texts of real patients **/
class MedicationSafetyCheck
{
    private const TASK = 'medication-safety' ;

    public function __construct(private AiClient $client)
    {
    }

    /** @param array<string , string> $texts the other texts of the patient by their kind **/
    public function run(#[\SensitiveParameter] string $prescription , #[\SensitiveParameter] array $texts , PatientIdentifiers $identifiers , string $age) : AiResult
    {
        if( !AiSettings::fromConfig()->allowsClinicalChecks() )
        {
            return AiResult::unavailable(AiResult::DISABLED) ;
        }
        if( strlen($prescription.implode('' , $texts)) > ScrubbedParts::MAX_BYTES )
        {
            return AiResult::unavailable(AiResult::TOO_LARGE) ;
        }

        try
        {
            $parts = ScrubbedParts::of($prescription , $texts , $identifiers , $age) ;
        }
        catch (ScrubbingFailedException $exception)
        {
            LogTypes::runExceptionLog($exception) ;
            return AiResult::unavailable(AiResult::NOT_SCRUBBED) ;
        }
        if( !$parts->hasMedication() )
        {
            return AiResult::unavailable(AiResult::NO_MEDICATION) ;
        }
        if( $parts->isTooLarge() )
        {
            return AiResult::unavailable(AiResult::TOO_LARGE) ;
        }

        $answer = $this->client->runTask(self::TASK , $parts) ;
        if( !$answer->isAvailable() )
        {
            return $answer ;
        }
        $report = MedicationReport::of($answer->data() , $parts) ;
        if( $report === null )
        {
            LogTypes::runNormalLog('AI Service Unavailable' , [ 'Reason' => AiResult::INVALID_ANSWER ]) ;
            return AiResult::unavailable(AiResult::INVALID_ANSWER) ;
        }
        return AiResult::available($report) ;
    }
}
