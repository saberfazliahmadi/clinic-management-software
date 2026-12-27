<?php
namespace App\Services\AI\Results;

use App\Services\AI\Privacy\GuidelineIndex;

/** What the fixed rules of the AI service decided about a question. The same rules are applied here again to what the answer shows,
 so that for example a contradiction or a passage for other patients can not be hidden behind a harmless decision **/
final class GuidelineDecision
{
    // The same lists as in ai-service/contracts/guideline_ask_v1.json. The first one that fits wins
    public const DISPOSITIONS = [ 'EMERGENCY' , 'ABSTAIN' , 'ESCALATE' , 'CONFLICT_WARNING' , 'SERVE_VERIFIED' ] ;
    public const PATIENTS     = [ 'adult' , 'child' , 'both' , 'not_stated' ] ;
    public const REASONS      =
    [
        'red_flag'              => 'The question has a sign of an emergency.' ,
        'unsafe_question'       => 'The question looks like an instruction to the computer.' ,
        'no_passage'            => 'No confirmed passage fits well enough.' ,
        'other_patients_only'   => 'The passages that fit are for other patients.' ,
        'instruction_like_only' => 'The passages that fit look like instructions to a computer.' ,
        'passages_disagree'     => 'Confirmed passages disagree.' ,
        'passages_quoted'       => 'Confirmed passages are quoted word for word.' ,
        'answer_supported'      => 'Every sentence of the written answer is supported by the passage that it names.' ,
    ];
    // Why a written answer is not shown
    public const DOUBTS =
    [
        'model_failed'    => 'the language model or its check gave no usable answer' ,
        'canary_leaked'   => 'it contained internal text' ,
        'answer_filtered' => 'it contained a link or something like personal data' ,
        'answer_empty'    => 'it was empty' ,
        'ungrounded'      => 'it was not supported by the passage that it named' ,
        'order_unstable'  => 'the check changed its mind when the choices were swapped' ,
        'score_too_low'   => 'the check was not sure enough' ,
    ];
    public const RED_FLAGS =
    [
        'chest_pain'        => 'chest pain' ,
        'breathing'         => 'trouble with breathing' ,
        'consciousness'     => 'loss of consciousness or a seizure' ,
        'stroke'            => 'signs of a stroke' ,
        'suicidality'       => 'danger of suicide' ,
        'allergic_reaction' => 'severe allergic reaction' ,
        'bleeding'          => 'severe bleeding' ,
        'poisoning'         => 'overdose or poisoning' ,
        'sudden_loss'       => 'sudden loss of sight, speech or strength' ,
        'meningitis'        => 'signs of meningitis' ,
    ];
    public const CONFLICTS =
    [
        'different_amounts' => 'different amounts' ,
        'different_times'   => 'different times' ,
        'one_forbids'       => 'one of them advises against it' ,
    ];
    public const MAX_SENTENCES           = 5 ;
    public const MAX_LETTERS_OF_SENTENCE = 400 ;

    /** @param int[] $shown the ids of the passages in the answer **/
    public static function isValid(mixed $decision , string $outcome , array $shown , GuidelineIndex $index) : bool
    {
        if( !AnswerFormat::hasExactly($decision , [ 'disposition' , 'reasons' , 'red_flags' , 'patients' , 'left_out' , 'conflicts' , 'answer' , 'check' ])
            || !self::isListOfCodes($decision['reasons'] , self::REASONS + self::DOUBTS)
            || !self::isListOfCodes($decision['red_flags'] , self::RED_FLAGS)
            || !in_array($decision['patients'] , self::PATIENTS , true)
            || !AnswerFormat::hasExactly($decision['left_out'] , [ 'other_patients' , 'instruction_like' ])
            || array_filter($decision['left_out'] , static fn (mixed $count) => !is_int($count) || $count < 0) !== []
            || !AnswerFormat::isListOf($decision['conflicts'] , static fn (mixed $conflict) => self::isConflict($conflict , $shown , $index))
            || count(array_unique($decision['conflicts'] , SORT_REGULAR)) !== count($decision['conflicts'])
            || !self::isCheck($decision['check'])
            || !self::isAnswer($decision['answer'] , $shown , $index) )
        {
            return false ;
        }
        $has_foreign_passage = array_filter($shown , static fn (int $id) => self::isForOthers($index->row($id) , $decision['patients'])) !== [] ;
        return !$has_foreign_passage && self::followsTheRules($decision , $outcome , $shown) ;
    }

    private static function followsTheRules(array $decision , string $outcome , array $shown) : bool
    {
        $stopped = match (true)
        {
            $outcome === 'not_searched'                 => [ 'unsafe_question' ] ,
            $shown !== []                               => [] ,
            $decision['left_out']['other_patients'] > 0   => [ 'other_patients_only' ] ,
            $decision['left_out']['instruction_like'] > 0 => [ 'instruction_like_only' ] ,
            default                                     => [ 'no_passage' ] ,
        } ;
        $disagree    = $decision['conflicts'] === [] ? [] : [ 'passages_disagree' ] ;
        $is_answered = $decision['answer'] !== null ;
        $has_doubts  = array_diff($decision['reasons'] , array_keys(self::DOUBTS)) === [] ;

        $expected = match (true)
        {
            $decision['red_flags'] !== [] => [ 'EMERGENCY' , [ 'red_flag' , ...($stopped ?: $disagree) ] ] ,
            $stopped !== []               => [ 'ABSTAIN' , $stopped ] ,
            $disagree !== []              => [ 'CONFLICT_WARNING' , $disagree ] ,
            $has_doubts                   => [ 'ESCALATE' , $decision['reasons'] ] ,
            default                       => [ 'SERVE_VERIFIED' , $is_answered ? [ 'passages_quoted' , 'answer_supported' ] : [ 'passages_quoted' ] ] ,
        } ;
        // Only a decision about a written answer has one, or the numbers of its check
        return [ $decision['disposition'] , $decision['reasons'] ] === $expected
            && (!$is_answered || ($expected[0] === 'SERVE_VERIFIED' && $decision['check'] !== null))
            && ($is_answered || $decision['check'] === null || $expected[0] === 'ESCALATE') ;
    }

    private static function isListOfCodes(mixed $list , array $words) : bool
    {
        return AnswerFormat::isListOf($list , static fn (mixed $code) => is_string($code) && isset($words[$code])) && count(array_unique($list)) === count($list) ;
    }

    // Two passages of the page, the newer one first
    private static function isConflict(mixed $conflict , array $shown , GuidelineIndex $index) : bool
    {
        return AnswerFormat::hasExactly($conflict , [ 'first' , 'second' , 'kind' ])
            && in_array($conflict['first'] , $shown , true) && in_array($conflict['second'] , $shown , true) && $conflict['first'] !== $conflict['second']
            && $index->row($conflict['first'])['year'] >= $index->row($conflict['second'])['year']
            && is_string($conflict['kind']) && isset(self::CONFLICTS[$conflict['kind']]) ;
    }

    private static function isCheck(mixed $check) : bool
    {
        return $check === null
            || (AnswerFormat::hasExactly($check , [ 'score' , 'order_difference' ]) && AnswerFormat::isShare($check['score']) && AnswerFormat::isShare($check['order_difference'])) ;
    }

    private static function isAnswer(mixed $answer , array $shown , GuidelineIndex $index) : bool
    {
        return $answer === null
            || (AnswerFormat::isListOf($answer , static fn (mixed $sentence) => self::isSentence($sentence , $shown , $index)) && $answer !== [] && count($answer) <= self::MAX_SENTENCES) ;
    }

    // The service checked the sentence in every detail. Its passage and its numbers are compared once more with the database
    private static function isSentence(mixed $sentence , array $shown , GuidelineIndex $index) : bool
    {
        return AnswerFormat::hasExactly($sentence , [ 'text' , 'passage' ])
            && in_array($sentence['passage'] , $shown , true)
            && AnswerFormat::isLineOfText($sentence['text'] , self::MAX_LETTERS_OF_SENTENCE)
            && preg_match('~://|\bwww\.~i' , $sentence['text']) === 0
            && array_diff(self::numbersIn($sentence['text']) , self::numbersIn($index->row($sentence['passage'])['text'])) === [] ;
    }

    private static function numbersIn(string $text) : array
    {
        preg_match_all('/\d+(?:[.,]\d+)*/' , $text , $found) ;
        return str_replace(',' , '.' , $found[0]) ;
    }

    private static function isForOthers(array $row , string $patients) : bool
    {
        $population = $row['population'] === 'unclear' ? $row['guideline_population'] : $row['population'] ;
        return ($patients === 'adult' && $population === 'child') || ($patients === 'child' && $population === 'adult') ;
    }
}
