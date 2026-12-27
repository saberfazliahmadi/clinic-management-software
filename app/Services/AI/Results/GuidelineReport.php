<?php
namespace App\Services\AI\Results;

use App\Services\AI\Privacy\GuidelineIndex;

/** The ids of the passages that the AI service found, the numbers behind them and the decision about them. The page prints the passages
 from the database. The only text is the answer of an optional language model, see GuidelineDecision. An answer with another field, or that does not fit in every detail to the passages that were sent, is not used at all **/
final class GuidelineReport
{
    // The same lists as in ai-service/contracts/guideline_ask_v1.json
    public const OUTCOMES = [ 'ranked' , 'nothing_found' , 'index_missing' , 'not_searched' ] ;
    public const STAGES   =
    [
        'bm25'       => 'Words (BM25)' ,
        'vectors'    => 'Pieces of words and concepts' ,
        'embeddings' => 'Language model for embeddings' ,
        'fusion'     => 'Combined' ,
        'rerank'     => 'Second look' ,
        'trust'      => 'Shown, after a small step for a second confirmation' ,
    ];
    public const FEATURES =
    [
        'words'      => 'words of the question' ,
        'subject'    => 'drug or name of the question' ,
        'concepts'   => 'concepts of the question' ,
        'similarity' => 'similar pieces of words' ,
        'fusion'     => 'place in the first lists' ,
        'kind'       => 'kind of passage' ,
        'population' => 'group of patients' ,
    ];
    public const MAX_PASSAGES   = 5 ;
    public const MAX_CANDIDATES = 30 ;

    private function __construct(private GuidelineIndex $index , private string $question)
    {
    }

    /** @param string $question as it was sent
     @return array|null what the search found, or nothing if the answer does not fit **/
    public static function of(array $answer , GuidelineIndex $index , string $question) : ?array
    {
        $report = new self($index , $question) ;
        $result = $answer['result'] ?? null ;
        $steps  = $answer['trace']['steps'] ?? null ;
        if( !AnswerFormat::hasExactly($result , [ 'outcome' , 'index_version' , 'passages' , 'retrieval' , 'decision' ]) || $result['index_version'] !== $index->version() || !AnswerFormat::isListOf($steps , AnswerFormat::isStepOfTrace(...)) )
        {
            return null ;
        }

        $is_valid = match ($result['outcome'])
        {
            'ranked'        => $report->arePassagesValid($result['passages']) && $result['passages'] !== [] && $report->isRetrievalValid($result['retrieval'] , $result['passages']) ,
            'nothing_found' => $result['passages'] === [] && $report->isRetrievalValid($result['retrieval'] , []) ,
            'index_missing' => $result['passages'] === [] && $result['retrieval'] === null && $result['decision'] === null ,
            'not_searched'  => $result['passages'] === [] && $result['retrieval'] === null ,
            default         => false ,
        } ;
        if( !$is_valid || ($result['outcome'] !== 'index_missing' && !GuidelineDecision::isValid($result['decision'] , $result['outcome'] , array_column($result['passages'] , 'id') , $index)) )
        {
            return null ;
        }
        return [ 'outcome' => $result['outcome'] , 'passages' => $result['passages'] , 'retrieval' => $result['retrieval'] , 'decision' => $result['decision'] , 'steps' => $steps ] ;
    }

    private function arePassagesValid(mixed $passages) : bool
    {
        return AnswerFormat::isListOf($passages , $this->isPassageValid(...)) && count($passages) <= self::MAX_PASSAGES ;
    }

    private function isPassageValid(mixed $passage) : bool
    {
        return AnswerFormat::hasExactly($passage , [ 'id' , 'sha256' , 'score' , 'features' ])
            && $this->index->has($passage['id'] , $passage['sha256'])
            && AnswerFormat::isShare($passage['score'])
            && AnswerFormat::hasExactly($passage['features'] , array_keys(self::FEATURES))
            && array_filter($passage['features'] , static fn (mixed $value) => !AnswerFormat::isShare($value)) === [] ;
    }

    private function isRetrievalValid(mixed $retrieval , array $passages) : bool
    {
        if( !AnswerFormat::hasExactly($retrieval , [ 'words' , 'compounds' , 'concepts' , 'unknown_words' , 'reranker' , 'stages' ])
            || !is_int($retrieval['words']) || !is_int($retrieval['compounds']) || $retrieval['compounds'] < 0 || $retrieval['compounds'] > $retrieval['words']
            || !AnswerFormat::isListOf($retrieval['concepts'] , AnswerFormat::isCode(...))
            || !AnswerFormat::isListOf($retrieval['unknown_words'] , $this->isPlaceInQuestion(...))
            || !AnswerFormat::isCode($retrieval['reranker'])
            || !AnswerFormat::isListOf($retrieval['stages'] , $this->isStageValid(...)) )
        {
            return false ;
        }

        $names = array_column($retrieval['stages'] , 'name') ;
        $all   = array_keys(self::STAGES) ;
        if( $names !== $all && $names !== array_values(array_diff($all , [ 'embeddings' ])) )
        {
            return false ;
        }
        // The last list is what is shown
        $shown = array_map(static fn (array $hit) => [ $hit['id'] , (float) $hit['score'] ] , end($retrieval['stages'])['hits']) ;
        return $shown === array_map(static fn (array $passage) => [ $passage['id'] , (float) $passage['score'] ] , $passages) ;
    }

    private function isPlaceInQuestion(mixed $place) : bool
    {
        return is_array($place) && array_is_list($place) && count($place) === 2 && is_int($place[0]) && is_int($place[1])
            && 0 <= $place[0] && $place[0] < $place[1] && $place[1] <= mb_strlen($this->question) ;
    }

    // Every passage at most once, with places from 1 and without a better one further down
    private function isStageValid(mixed $stage) : bool
    {
        if( !AnswerFormat::hasExactly($stage , [ 'name' , 'duration_ms' , 'hits' ]) || !is_string($stage['name']) || !AnswerFormat::isNumber($stage['duration_ms']) || !AnswerFormat::isListOf($stage['hits'] , $this->isHitValid(...)) )
        {
            return false ;
        }
        $scores = array_column($stage['hits'] , 'score') ;
        $sorted = $scores ;
        rsort($sorted) ;
        $ids    = array_column($stage['hits'] , 'id') ;
        return count($ids) <= self::MAX_CANDIDATES
            && count(array_unique($ids)) === count($ids)
            && array_column($stage['hits'] , 'rank') === array_keys(array_fill(1 , count($ids) , null))
            && $scores == $sorted ;
    }

    private function isHitValid(mixed $hit) : bool
    {
        return AnswerFormat::hasExactly($hit , [ 'rank' , 'id' , 'score' ]) && is_int($hit['rank']) && $this->index->hasId($hit['id']) && AnswerFormat::isNumber($hit['score']) ;
    }
}
