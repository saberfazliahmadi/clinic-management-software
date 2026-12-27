<?php
namespace App\Services\AI\Tasks;

use App\LogTypes\LogTypes;
use App\Models\GuidelineEntry;
use App\Services\AI\AiSettings;
use App\Services\AI\Http\AiClient;
use App\Services\AI\Privacy\GuidelineIndex;
use App\Services\AI\Privacy\GuidelineQuestion;
use App\Services\AI\Privacy\ScrubbingFailedException;
use App\Services\AI\Results\AiResult;
use App\Services\AI\Results\GuidelineReport;

/** Asks the AI service which confirmed passages fit a question. The service gives their ids, and their texts come from the database **/
class GuidelineSearch
{
    private const ASK   = 'guideline-ask' ;
    private const INDEX = 'guideline-index' ;

    public function __construct(private AiClient $client)
    {
    }

    public function run(#[\SensitiveParameter] string $question) : AiResult
    {
        if( !AiSettings::fromConfig()->allowsClinicalChecks() )
        {
            return AiResult::unavailable(AiResult::DISABLED) ;
        }
        $index = GuidelineIndex::ofThisClinic() ;
        if( $index->count() === 0 )
        {
            return AiResult::unavailable(AiResult::NO_PASSAGES) ;
        }
        if( $index->isTooLarge() )
        {
            return AiResult::unavailable(AiResult::TOO_LARGE) ;
        }
        try
        {
            $scrubbed = GuidelineQuestion::of($question , $index->version()) ;
        }
        catch (ScrubbingFailedException $exception)
        {
            LogTypes::runExceptionLog($exception) ;
            return AiResult::unavailable(AiResult::NOT_SCRUBBED) ;
        }

        $answer = $this->ask($scrubbed , $index) ;
        if( $answer->isAvailable() && $answer->data()['outcome'] === 'index_missing' )
        {
            // The first question, a restart of the service or a new review. The passages are sent once and never in a loop
            $sent   = $this->send($index) ;
            $answer = $sent->isAvailable() ? $this->ask($scrubbed , $index) : $sent ;
        }
        if( !$answer->isAvailable() )
        {
            return $answer ;
        }
        if( $answer->data()['outcome'] === 'index_missing' )
        {
            return $this->refuse(AiResult::INDEX_MISSING) ;
        }
        return $this->withTextsOfTheDatabase($answer->data() , $scrubbed) ;
    }

    private function ask(GuidelineQuestion $question , GuidelineIndex $index) : AiResult
    {
        $answer = $this->client->runTask(self::ASK , $question) ;
        if( !$answer->isAvailable() )
        {
            return $answer ;
        }
        $report = GuidelineReport::of($answer->data() , $index , $question->text()) ;
        return $report === null ? $this->refuse(AiResult::INVALID_ANSWER) : AiResult::available($report) ;
    }

    private function send(GuidelineIndex $index) : AiResult
    {
        $answer = $this->client->runTask(self::INDEX , $index) ;
        if( !$answer->isAvailable() )
        {
            return $answer ;
        }
        $result = $answer->data()['result'] ;
        $is_ours = ($result['outcome'] ?? null) === 'indexed' && ($result['index_version'] ?? null) === $index->version() && ($result['entries'] ?? null) === $index->count() ;
        return $is_ours ? $answer : $this->refuse(AiResult::INVALID_ANSWER) ;
    }

    // Read again after the answer, because a doctor can reject or change a passage in the meantime
    private function withTextsOfTheDatabase(array $report , GuidelineQuestion $question) : AiResult
    {
        $entries = GuidelineEntry::searchable()->where('clinic_id' , findAdminIdFromUsersTable())->with([ 'guideline' , 'reviews.reviewer' ])
        ->findMany(array_column($report['passages'] , 'id'))->keyBy('id') ;

        $passages = [] ;
        foreach ($report['passages'] as $found)
        {
            $entry = $entries->get($found['id']) ;
            if( $entry === null || GuidelineIndex::hashOf(GuidelineIndex::rowOf($entry)) !== $found['sha256'] )
            {
                return AiResult::unavailable(AiResult::CHANGED) ;
            }
            $passages[] =
            [
                'id'           => $entry->id ,
                'guideline_id' => $entry->guideline_id ,
                'text'         => $entry->text() ,
                'quote'        => $entry->refined_text === null ? null : $entry->original_text ,
                'title'        => $entry->guideline->title ,
                'year'         => $entry->guideline->publication_year ,
                'page'         => $entry->page ,
                'section'      => $entry->section ,
                'kind'         => $entry->kind ,
                'population'   => $entry->population ,
                'has_negation' => $entry->has_negation ,
                'doctors'      => $entry->namesOfConfirmingDoctors() ,
                'score'        => $found['score'] ,
                'features'     => $found['features'] ,
            ] ;
        }

        return AiResult::available([
            'outcome'       => $report['outcome'] ,
            'passages'      => $passages ,
            'retrieval'     => $report['retrieval'] ,
            'decision'      => $report['decision'] ,
            'steps'         => $report['steps'] ,
            'unknown_words' => array_map(static fn (array $place) => mb_substr($question->text() , $place[0] , $place[1] - $place[0]) , $report['retrieval']['unknown_words'] ?? []) ,
            'removed_parts' => $question->removedParts() ,
        ]) ;
    }

    private function refuse(string $reason) : AiResult
    {
        LogTypes::runNormalLog('AI Service Unavailable' , [ 'Reason' => $reason ]) ;
        return AiResult::unavailable($reason) ;
    }
}
