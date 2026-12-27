<?php
namespace App\Services\AI\Tasks;

use App\LogTypes\LogTypes;
use App\Services\AI\AiSettings;
use App\Services\AI\Http\AiClient;
use App\Services\AI\Privacy\GuidelineFile;
use App\Services\AI\Results\AiResult;
use App\Services\AI\Results\ExtractionReport;

/** Asks the AI service for the passages of a guideline. They are only suggestions until a doctor confirms them **/
class GuidelineExtraction
{
    private const TASK = 'guideline-extract' ;

    public function __construct(private AiClient $client)
    {
    }

    public function run(string $file_type , string $content) : AiResult
    {
        if( !AiSettings::fromConfig()->allowsClinicalChecks() )
        {
            return AiResult::unavailable(AiResult::DISABLED) ;
        }

        $answer = $this->client->runTask(self::TASK , new GuidelineFile($file_type , $content)) ;
        if( !$answer->isAvailable() )
        {
            return $answer ;
        }
        $report = ExtractionReport::of($answer->data() , $file_type) ;
        if( $report === null )
        {
            LogTypes::runNormalLog('AI Service Unavailable' , [ 'Reason' => AiResult::INVALID_ANSWER ]) ;
            return AiResult::unavailable(AiResult::INVALID_ANSWER) ;
        }
        return AiResult::available($report) ;
    }
}
