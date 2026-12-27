<?php
namespace App\Services\AI\Inspector;

use App\LogTypes\LogTypes;
use App\Services\AI\Http\AiClient;
use App\Services\AI\Privacy\AiPayload;
use App\Services\AI\Privacy\GuidelineIndex;
use App\Services\AI\Privacy\GuidelineQuestion;
use App\Services\AI\Privacy\PatientIdentifiers;
use App\Services\AI\Privacy\PhotoFile;
use App\Services\AI\Privacy\ScheduleEntries;
use App\Services\AI\Privacy\ScrubbedParts;
use App\Services\AI\Privacy\ScrubbingFailedException;
use App\Services\AI\Results\AiResult;
use App\Services\AI\Results\GuidelineReport;
use App\Services\AI\Results\MedicationReport;
use App\Services\AI\Results\PhotoReport;
use App\Services\AI\Results\ScheduleReport;

/** Sends one of the five invented examples to the AI service, with the same payloads and the same checks of the answer as the real tasks.
 It works with AI_ENABLED alone, so it takes nothing but the name of an example: no text, no id, no file and nothing of the database.
 The classes in Tasks/ keep asking for AI_CLINICAL_CHECKS, and nothing here may be used for the data of a clinic **/
class InspectorRunner
{
    // A clinic would choose these for each passage
    private const FIELDS_OF_A_PASSAGE = [ 'section' => null , 'language' => 'en' , 'kind' => 'dose' , 'population' => 'adult' , 'guideline_population' => 'all' , 'trust_level' => 1 ] ;

    private array $sent = [] ;

    public function __construct(private AiClient $client)
    {
    }

    /** @param string $key one of Scenarios::KEYS **/
    public function run(string $key) : AiResult
    {
        $input      = Scenarios::of($key)['input'] ;
        $this->sent = [] ;
        try
        {
            return match ($key)
            {
                'medication'               => $this->checkMedication($input) ,
                'schedule'                 => $this->checkSchedule($input) ,
                'injection' , 'guidelines' => $this->askGuidelines($input) ,
                'photo'                    => $this->checkPhoto(Scenarios::picture()) ,
            } ;
        }
        catch (ScrubbingFailedException $exception)
        {
            LogTypes::runExceptionLog($exception) ;
            return AiResult::unavailable(AiResult::NOT_SCRUBBED) ;
        }
    }

    private function checkMedication(array $input) : AiResult
    {
        $patient = new PatientIdentifiers(first_name: $input['patient']['first_name'] , last_name: $input['patient']['last_name']) ;
        $parts   = ScrubbedParts::of($input['prescription'] , $input['texts'] , $patient , $input['age']) ;
        $answer  = $this->ask('medication-safety' , $parts) ;
        return $this->reportOf($answer , static fn (array $data) => MedicationReport::of($data , $parts) , ExampleReport::ofMedication(...)) ;
    }

    private function checkSchedule(array $input) : AiResult
    {
        $steps = [] ;
        foreach ($input['steps'] as $number => $step)
        {
            foreach (array_intersect_key($step , [ 'starts_at' => '' , 'ends_at' => '' ]) as $name => $time)
            {
                $step[$name] = ScheduleEntries::minutesOf('0' , $time) ;
            }
            $steps[$number] = $step ;
        }
        $entries = ScheduleEntries::of($input['date'] , $input['time'] , $steps , $input['relations']) ;
        $answer  = $this->ask('schedule-check' , $entries) ;
        return $this->reportOf($answer , static fn (array $data) => ScheduleReport::of($data , $entries) , ExampleReport::ofSchedule(...)) ;
    }

    /** The service keeps the invented passages in the place of the real ones of this clinic until the next real question, which sends the real ones again.
     Their versions are different, so neither can be taken for the other **/
    private function askGuidelines(array $input) : AiResult
    {
        $index    = GuidelineIndex::of(array_map(static fn (array $passage) => $passage + self::FIELDS_OF_A_PASSAGE , $input['passages'])) ;
        $question = GuidelineQuestion::of($input['question'] , $index->version()) ;
        $answer   = $this->ask('guideline-ask' , $question) ;
        if( ($answer->data()['result']['outcome'] ?? null) === 'index_missing' )
        {
            $answer = $this->ask('guideline-index' , $index) ;
            $result = $answer->data()['result'] ?? [] ;
            if( $answer->isAvailable() )
            {
                $is_ours = ($result['outcome'] ?? null) === 'indexed' && ($result['index_version'] ?? null) === $index->version() && ($result['entries'] ?? null) === $index->count() ;
                $answer  = $is_ours ? $this->ask('guideline-ask' , $question) : $this->refuse() ;
            }
        }
        // Passages that are missing for the second time are no answer
        return $this->reportOf($answer ,
            static fn (array $data) => ($data['result']['outcome'] ?? null) === 'index_missing' ? null : GuidelineReport::of($data , $index , $question->text()) ,
            static fn (array $report) => ExampleReport::ofGuidelines($report , $index)) ;
    }

    // Without photos to compare with, and the numbers of this picture are never saved
    private function checkPhoto(string $picture) : AiResult
    {
        $answer = $this->ask('photo-check' , new PhotoFile($picture , [])) ;
        return $this->reportOf($answer , static fn (array $data) => PhotoReport::of($data , $picture , []) , ExampleReport::ofPhoto(...)) ;
    }

    private function ask(string $task , AiPayload $payload) : AiResult
    {
        $content = $payload->toArray() ;
        if( isset($content['content_base64']) )
        {
            $content['content_base64'] = '... ('.strlen(base64_decode($content['content_base64'])).' bytes)' ;
        }
        $this->sent[] = [ 'address' => 'POST /v1/'.$task , 'payload' => $content ] ;
        return $this->client->runTask($task , $payload) ;
    }

    private function reportOf(AiResult $answer , callable $verify , callable $prepare) : AiResult
    {
        if( !$answer->isAvailable() )
        {
            return $answer ;
        }
        $report = $verify($answer->data()) ;
        return $report === null ? $this->refuse() : AiResult::available($prepare($report) + [ 'steps' => $report['steps'] , 'sent' => $this->sent ]) ;
    }

    private function refuse() : AiResult
    {
        LogTypes::runNormalLog('AI Service Unavailable' , [ 'Reason' => AiResult::INVALID_ANSWER ]) ;
        return AiResult::unavailable(AiResult::INVALID_ANSWER) ;
    }
}
