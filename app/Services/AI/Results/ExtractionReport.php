<?php
namespace App\Services\AI\Results;

use App\Services\AI\Tasks\GuidelineWords;

/** Checks the passages of a guideline before they are saved. An answer that does not fit in every detail is not used at all **/
final class ExtractionReport
{
    private const COUNTS = [ 'sentences_without_cue' , 'sentences_too_long' , 'entries_left_out' ] ;

    /** @return array|null the result, or nothing if it does not fit **/
    public static function of(array $answer , string $file_type) : ?array
    {
        $result = $answer['result'] ?? null ;
        if( !is_array($result) || !AnswerFormat::isListOf($answer['trace']['steps'] ?? null , AnswerFormat::isStepOfTrace(...)) || !self::hasValidCounts($result) )
        {
            return null ;
        }

        $is_valid = match ($result['outcome'] ?? null)
        {
            'extracted' => ($result['problem'] ?? null) === null && self::hasValidEntries($result , $file_type) ,
            'refused'   => is_string($result['problem'] ?? null) && isset(GuidelineWords::PROBLEMS[$result['problem']])
                           && ($result['page_count'] ?? null) === null && ($result['entries'] ?? null) === [] && ($result['pages_not_read'] ?? null) === [] && ($result['parts_not_read'] ?? null) === [] ,
            default     => false ,
        } ;
        $fields   = array_fill_keys([ 'outcome' , 'problem' , 'page_count' , 'pages_not_read' , 'parts_not_read' , 'entries' , ...self::COUNTS ] , null) ;
        return $is_valid ? array_replace($fields , array_intersect_key($result , $fields)) : null ;
    }

    private static function hasValidCounts(array $result) : bool
    {
        foreach ( self::COUNTS as $count )
        {
            // The columns of the table end there
            if( !self::isNumberBetween($result[$count] ?? null , 0 , 4294967295) )
            {
                return false ;
            }
        }
        return true ;
    }

    private static function hasValidEntries(array $result , string $file_type) : bool
    {
        // Word and text files have no fixed pages
        $page_count = $result['page_count'] ?? null ;
        if( $file_type === 'pdf' ? !self::isNumberBetween($page_count , 1 , GuidelineWords::MAX_PAGES) : $page_count !== null )
        {
            return false ;
        }
        $is_page = static fn (mixed $page) => $page_count === null ? $page === null : self::isNumberBetween($page , 1 , $page_count) ;

        if( !self::isListWithoutRepetition($result['pages_not_read'] ?? null , static fn (mixed $page) => $page !== null && $is_page($page))
            || !self::isListWithoutRepetition($result['parts_not_read'] ?? null , static fn (mixed $part) => is_string($part) && isset(GuidelineWords::PARTS_NOT_READ[$part]))
            || !AnswerFormat::isListOf($result['entries'] ?? null , static fn (mixed $entry) => is_array($entry) && self::isEntry($entry) && $is_page($entry['page'] ?? null))
            || count($result['entries']) > GuidelineWords::MAX_ENTRIES )
        {
            return false ;
        }
        return array_column($result['entries'] , 'position') === ($result['entries'] === [] ? [] : range(1 , count($result['entries']))) ;
    }

    private static function isEntry(array $entry) : bool
    {
        return self::isText($entry['quote'] ?? null , GuidelineWords::MAX_LETTERS)
            && (($entry['section'] ?? null) === null || self::isText($entry['section'] , GuidelineWords::MAX_LETTERS_OF_SECTION))
            && is_string($entry['kind'] ?? null) && isset(GuidelineWords::KINDS[$entry['kind']])
            && is_string($entry['population'] ?? null) && isset(GuidelineWords::POPULATIONS[$entry['population']])
            && in_array($entry['source'] ?? null , [ 'text' , 'table' ] , true)
            && is_bool($entry['has_negation'] ?? null) ;
    }

    // One line without signs that nobody can see or that the database can not save
    private static function isText(mixed $text , int $max_letters) : bool
    {
        return is_string($text) && trim($text) !== '' && mb_check_encoding($text , 'UTF-8') && mb_strlen($text) <= $max_letters
            && preg_match('/[\p{Cc}\p{Cf}]/u' , $text) === 0 && preg_match(GuidelineWords::SIGNS_THAT_CAN_NOT_BE_SAVED , $text) === 0 ;
    }

    private static function isNumberBetween(mixed $number , int $first , int $last) : bool
    {
        return is_int($number) && $number >= $first && $number <= $last ;
    }

    private static function isListWithoutRepetition(mixed $list , callable $is_valid) : bool
    {
        return AnswerFormat::isListOf($list , $is_valid) && count(array_unique($list)) === count($list) ;
    }
}
