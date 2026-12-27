<?php
namespace App\Services\AI\Tasks;

use App\LogTypes\LogTypes;
use App\Services\AI\AiSettings;
use App\Services\AI\Http\AiClient;
use App\Services\AI\Privacy\PhotoFile;
use App\Services\AI\Results\AiResult;
use App\Services\AI\Results\PhotoReport;

/** Asks the AI service if a photo can be judged. Fixed rules answer there and never a language model **/
class PhotoCheck
{
    private const TASK = 'photo-check' ;

    public function __construct(private AiClient $client)
    {
    }

    /** @param string[] $candidates the numbers of other photos of this clinic, each with the id of its photo **/
    public function run(#[\SensitiveParameter] string $content , #[\SensitiveParameter] array $candidates) : AiResult
    {
        $settings = AiSettings::fromConfig() ;
        $reason   = match (true)
        {
            !$settings->allowsClinicalChecks()                      => AiResult::DISABLED ,
            // Also with https: a photo can show a face or a name, and nothing of it is removed
            $settings->isReady() && !$settings->allowsPhotoChecks() => AiResult::NOT_PRIVATE ,
            $content === ''                                         => AiResult::EMPTY_FILE ,
            strlen($content) > PhotoWords::MAX_FILE_BYTES           => AiResult::TOO_LARGE ,
            default                                                 => null ,
        } ;
        if( $reason !== null )
        {
            return AiResult::unavailable($reason) ;
        }

        $answer = $this->client->runTask(self::TASK , new PhotoFile($content , $candidates)) ;
        if( !$answer->isAvailable() )
        {
            return $answer ;
        }
        $report = PhotoReport::of($answer->data() , $content , $candidates) ;
        if( $report === null )
        {
            LogTypes::runNormalLog('AI Service Unavailable' , [ 'Reason' => AiResult::INVALID_ANSWER ]) ;
            return AiResult::unavailable(AiResult::INVALID_ANSWER) ;
        }
        return AiResult::available($report) ;
    }
}
