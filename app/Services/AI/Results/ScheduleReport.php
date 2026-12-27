<?php
namespace App\Services\AI\Results;

use App\Services\AI\Privacy\ScheduleEntries;
use App\Services\AI\Tasks\ScheduleWords;

/** Turns the numbers of the schedule check into the texts of the page. A schedule is compared again here with every entry of the
 clinic, so a wrong one is never shown. An answer that does not fit in every detail to what was sent is not used at all **/
final class ScheduleReport
{
    // The same lists as in ai-service/contracts/schedule_v1.json
    public const OUTCOMES  = [ 'schedule_found' , 'conflict' , 'undecided' ] ;
    public const DURATIONS = [ 'long_enough' => 'long enough' , 'too_short' => 'too short' , 'not_checked' => 'duration not checked' ] ;
    public const ENTRIES   = [ 'relation' , 'starts_at' , 'ends_at' , 'minimum_minutes' ] ;
    public const FOUND_BY  = [ 'path_consistency' , 'search' ] ;

    // All steps of the form together are shorter than this
    private const FARTHEST_MINUTE = 30 * 24 * 60 ;

    private function __construct(private ScheduleEntries $entries)
    {
    }

    /** @return array|null what the page shows, or nothing if the answer does not fit **/
    public static function of(array $answer , ScheduleEntries $entries) : ?array
    {
        $report = new self($entries) ;
        $result = $answer['result'] ?? null ;
        $steps  = $answer['trace']['steps'] ?? null ;
        if( !is_array($result) || !AnswerFormat::isListOf($steps , AnswerFormat::isStepOfTrace(...)) )
        {
            return null ;
        }

        $outcome  = $result['outcome'] ?? null ;
        $schedule = $result['schedule'] ?? null ;
        $conflict = $result['conflict'] ?? null ;
        $is_valid = match ($outcome)
        {
            'schedule_found' => $conflict === null && $report->isScheduleValid($schedule) ,
            'conflict'       => $schedule === null && $report->isConflictValid($conflict) ,
            'undecided'      => $schedule === null && $conflict === null ,
            default          => false ,
        } ;
        if( !$is_valid || !$report->areDurationsValid($result['durations'] ?? null , $outcome , $conflict['entries'] ?? []) )
        {
            return null ;
        }

        return [
            'outcome'   => $outcome ,
            'schedule'  => $schedule === null ? null : $report->prepareSchedule($schedule) ,
            'conflict'  => $conflict === null ? null : $report->prepareConflict($conflict) ,
            'durations' => array_map($report->prepareDuration(...) , $result['durations']) ,
            'steps'     => $steps ,
        ] ;
    }

    // Every step once, in the order that was sent, and every entry of the clinic is true in it
    private function isScheduleValid(mixed $schedule) : bool
    {
        if( !AnswerFormat::isListOf($schedule , self::isPlaceValid(...)) || array_column($schedule , 'step') !== array_keys($this->entries->steps()) )
        {
            return false ;
        }

        $places = [] ;
        foreach ($schedule as $place)
        {
            $places[$place['step']] = [ $place['starts_at'] , $place['ends_at'] ] ;
        }
        foreach ($this->entries->steps() as $number => $step)
        {
            [ $start , $end ] = $places[$number] ;
            if( $start !== ($step['starts_at'] ?? $start) || $end !== ($step['ends_at'] ?? $end) || $end - $start < ($step['minimum_minutes'] ?? 1) )
            {
                return false ;
            }
        }
        foreach ($this->entries->relations() as $relation)
        {
            $relation_now = ScheduleWords::relationBetween($places[$relation['first']] , $places[$relation['second']]) ;
            if( !in_array($relation_now , ScheduleWords::PHRASES[$relation['phrase']][1] , true) )
            {
                return false ;
            }
        }
        return true ;
    }

    private static function isPlaceValid(mixed $place) : bool
    {
        return is_array($place) && is_int($place['step'] ?? null) && is_int($place['starts_at'] ?? null) && is_int($place['ends_at'] ?? null)
            && $place['starts_at'] < $place['ends_at'] && $place['starts_at'] > -self::FARTHEST_MINUTE && $place['ends_at'] < self::FARTHEST_MINUTE ;
    }

    // One entry alone is always possible
    private function isConflictValid(mixed $conflict) : bool
    {
        return is_array($conflict)
            && is_bool($conflict['is_minimal'] ?? null)
            && in_array($conflict['found_by'] ?? null , self::FOUND_BY , true)
            && AnswerFormat::isListOf($conflict['entries'] ?? null , $this->isEntryOfTheClinic(...))
            && count($conflict['entries']) >= 2
            && count(array_unique(array_map(static fn (array $entry) => $entry['kind'].$entry['number'] , $conflict['entries']))) === count($conflict['entries'])
            && AnswerFormat::isListOf($conflict['reasons'] ?? null , $this->isReasonValid(...))
            && ($conflict['found_by'] === 'path_consistency' || $conflict['reasons'] === []) ;
    }

    private function isEntryOfTheClinic(mixed $entry) : bool
    {
        if( !is_array($entry) || !in_array($entry['kind'] ?? null , self::ENTRIES , true) || !is_int($entry['number'] ?? null) )
        {
            return false ;
        }
        return $entry['kind'] === 'relation' ? isset($this->entries->relations()[$entry['number']]) : isset($this->entries->steps()[$entry['number']][$entry['kind']]) ;
    }

    private function isReasonValid(mixed $reason) : bool
    {
        if( !is_array($reason) || !AnswerFormat::isListOf($reason['allowed'] ?? null , static fn (mixed $name) => is_string($name) && isset(ScheduleWords::RELATIONS[$name])) )
        {
            return false ;
        }
        $steps = [ $reason['first'] ?? null , $reason['via'] ?? null , $reason['second'] ?? null ] ;
        return array_filter($steps , fn (mixed $step) => !is_int($step) || !isset($this->entries->steps()[$step])) === [] && count(array_unique($steps)) === 3 ;
    }

    // Every step with a minimum length once. What the entries themselves say about a length has to be in the answer
    private function areDurationsValid(mixed $durations , string $outcome , array $conflict_entries) : bool
    {
        $is_valid = static fn (mixed $entry) => is_array($entry) && is_int($entry['step'] ?? null) && is_string($entry['status'] ?? null) && isset(self::DURATIONS[$entry['status']]) ;
        $lengths  = array_filter($this->entries->steps() , static fn (array $step) => $step['minimum_minutes'] !== null) ;
        $too_long = array_column(array_filter($conflict_entries , static fn (array $entry) => $entry['kind'] === 'minimum_minutes') , 'number') ;
        if( !AnswerFormat::isListOf($durations , $is_valid) || array_column($durations , 'step') !== array_keys($lengths) )
        {
            return false ;
        }

        foreach ($durations as [ 'step' => $number , 'status' => $status ])
        {
            $step     = $lengths[$number] ;
            $possible = match (true)
            {
                isset($step['starts_at'] , $step['ends_at']) => [ $step['ends_at'] - $step['starts_at'] >= $step['minimum_minutes'] ? 'long_enough' : 'too_short' ] ,
                in_array($number , $too_long , true)         => [ 'too_short' ] ,
                $outcome === 'schedule_found'                => [ 'long_enough' , 'not_checked' ] ,
                default                                      => [ 'not_checked' ] ,
            } ;
            if( !in_array($status , $possible , true) )
            {
                return false ;
            }
        }
        return true ;
    }

    private function prepareSchedule(array $schedule) : array
    {
        // In the order of the day
        usort($schedule , static fn (array $first , array $second) => [ $first['starts_at'] , $first['ends_at'] , $first['step'] ] <=> [ $second['starts_at'] , $second['ends_at'] , $second['step'] ]) ;
        return array_map(fn (array $place) =>
        [
            'step'               => $this->entries->nameOf($place['step']) ,
            'starts_at'          => $this->entries->dateAndTimeOf($place['starts_at']) ,
            'is_start_given'     => $this->entries->steps()[$place['step']]['starts_at'] !== null ,
            'ends_at'            => $this->entries->dateAndTimeOf($place['ends_at']) ,
            'is_end_given'       => $this->entries->steps()[$place['step']]['ends_at'] !== null ,
        ] , $schedule) ;
    }

    private function prepareConflict(array $conflict) : array
    {
        return [
            'entries'    => array_map($this->prepareEntry(...) , $conflict['entries']) ,
            'is_minimal' => $conflict['is_minimal'] ,
            'reasons'    => array_map($this->prepareReason(...) , $conflict['reasons']) ,
        ] ;
    }

    private function prepareEntry(array $entry) : string
    {
        if( $entry['kind'] === 'relation' )
        {
            $relation = $this->entries->relations()[$entry['number']] ;
            return $this->entries->nameOf($relation['first']).' '.ScheduleWords::PHRASES[$relation['phrase']][0].' '.$this->entries->nameOf($relation['second']) ;
        }

        $value = $this->entries->steps()[$entry['number']][$entry['kind']] ;
        return $this->entries->nameOf($entry['number']).' '.match ($entry['kind'])
        {
            'starts_at'       => 'starts at '.$this->entries->dateAndTimeOf($value) ,
            'ends_at'         => 'ends at '.$this->entries->dateAndTimeOf($value) ,
            'minimum_minutes' => 'takes at least '.ScheduleWords::lengthOf($value) ,
        } ;
    }

    private function prepareReason(array $reason) : string
    {
        [ $first , $via , $second ] = array_map($this->entries->nameOf(...) , [ $reason['first'] , $reason['via'] , $reason['second'] ]) ;
        return 'Because of '.$via.': '.($reason['allowed'] === []
            ? 'no order of '.$first.' and '.$second.' is possible'
            : $first.' '.ScheduleWords::describe($reason['allowed']).' '.$second) ;
    }

    private function prepareDuration(array $duration) : string
    {
        return $this->prepareEntry([ 'kind' => 'minimum_minutes' , 'number' => $duration['step'] ]).': '.self::DURATIONS[$duration['status']] ;
    }
}
