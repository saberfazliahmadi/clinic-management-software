<?php
namespace App\Services\AI\Results;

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
