<?php
namespace App\Services\AI\Results;

use App\Services\AI\Tasks\GuidelineWords;

/** The checks that every report needs. An answer can hold only codes and numbers where a page expects them **/
final class AnswerFormat
{
    public static function isListOf(mixed $list , callable $is_valid) : bool
    {
        return is_array($list) && array_is_list($list) && array_filter($list , static fn (mixed $entry) => !$is_valid($entry)) === [] ;
    }

    public static function isCode(mixed $value) : bool
    {
        return is_string($value) && preg_match('/\A[a-z0-9_]{1,80}\z/' , $value) === 1 ;
    }

    /** Also refuses a field that nobody expects, because it could hold a text **/
    public static function hasExactly(mixed $value , array $names) : bool
    {
        return is_array($value) && count($value) === count($names) && array_diff($names , array_keys($value)) === [] ;
    }

    public static function isNumber(mixed $value) : bool
    {
        return (is_int($value) || is_float($value)) && $value >= 0 ;
    }

    public static function isShare(mixed $value) : bool
    {
        return self::isNumber($value) && $value <= 1 ;
    }

    /** One line without signs that nobody can see or that the database can not save **/
    public static function isLineOfText(mixed $text , int $max_letters) : bool
    {
        return is_string($text) && trim($text) !== '' && mb_check_encoding($text , 'UTF-8') && mb_strlen($text) <= $max_letters
            && preg_match('/[\p{Cc}\p{Cf}]/u' , $text) === 0 && preg_match(GuidelineWords::SIGNS_THAT_CAN_NOT_BE_SAVED , $text) === 0 ;
    }

    /** A step of the audit trace **/
    public static function isStepOfTrace(mixed $step) : bool
    {
        if( !is_array($step) || !self::isCode($step['name'] ?? null) || !in_array($step['status'] ?? null , [ 'ok' , 'skipped' , 'failed' ] , true) || !is_numeric($step['duration_ms'] ?? null) || !is_array($step['details'] ?? null) )
        {
            return false ;
        }
        foreach ($step['details'] as $name => $value)
        {
            // A name of a class can stand for a problem, but there is never a free text
            if( !preg_match('/\A[A-Za-z0-9_]+\z/' , (string) $name) || !(is_int($value) || is_bool($value) || (is_string($value) && preg_match('/\A[A-Za-z0-9_]{1,80}\z/' , $value))) )
            {
                return false ;
            }
        }
        return true ;
    }
}
