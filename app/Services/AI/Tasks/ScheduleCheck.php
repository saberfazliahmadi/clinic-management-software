<?php
namespace App\Services\AI\Tasks;

use App\LogTypes\LogTypes;
use App\Services\AI\AiSettings;
use App\Services\AI\Http\AiClient;
use App\Services\AI\Privacy\ScheduleEntries;
use App\Services\AI\Results\AiResult;
use App\Services\AI\Results\ScheduleReport;

/** Asks the AI service if the steps around an appointment fit together. It only reads and never books or changes anything.
 It sends no text, but it needs the same switch as the medication check (AI_CLINICAL_CHECKS), because the times are real **/
class ScheduleCheck
{
    private const TASK = 'schedule-check' ;

    public function __construct(private AiClient $client)
    {
    }

    public function run(ScheduleEntries $entries) : AiResult
    {
        if( !AiSettings::fromConfig()->allowsClinicalChecks() )
        {
            return AiResult::unavailable(AiResult::DISABLED) ;
        }

        $answer = $this->client->runTask(self::TASK , $entries) ;
        if( !$answer->isAvailable() )
        {
            return $answer ;
        }
        $report = ScheduleReport::of($answer->data() , $entries) ;
        if( $report === null )
        {
            LogTypes::runNormalLog('AI Service Unavailable' , [ 'Reason' => AiResult::INVALID_ANSWER ]) ;
            return AiResult::unavailable(AiResult::INVALID_ANSWER) ;
        }
        return AiResult::available($report) ;
    }
}
