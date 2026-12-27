<?php
namespace App\Services\AI\Tasks;

/** The words of the schedule check. The service gets only the numbers of the steps and the names of the 13 relations.
 A new relation or phrase needs a line here and in ai-service/contracts/schedule_v1.json **/
final class ScheduleWords
{
    // Step 1 is the appointment itself
    public const STEPS_OF_THE_FORM     = 7 ;
    public const RELATIONS_OF_THE_FORM = 8 ;
    public const LONGEST_MINIMUM       = 2880 ;

    // Fixed names, so nobody can type the name of a patient here
    public const KINDS =
    [
        'appointment' => 'Appointment' ,
        'fasting'     => 'Fasting' ,
        'medication'  => 'Taking a medication' ,
        'blood_test'  => 'Blood test' ,
        'imaging'     => 'Imaging' ,
        'infusion'    => 'Infusion' ,
        'injection'   => 'Injection' ,
        'observation' => 'Observation' ,
        'waiting'     => 'Waiting time' ,
        'staff_shift' => 'Shift of a staff member' ,
        'room'        => 'Room is free' ,
        'other'       => 'Something else' ,
    ];

    // What a clinic can choose between two steps, and the relations that fit to it
    public const PHRASES =
    [
        'before'            => [ 'ends before or exactly at the start of' , [ 'before' , 'meets' ] ] ,
        'before_with_a_gap' => [ 'ends some time before the start of' , [ 'before' ] ] ,
        'directly_before'   => [ 'ends exactly at the start of' , [ 'meets' ] ] ,
        'after'             => [ 'starts after or exactly at the end of' , [ 'met_by' , 'after' ] ] ,
        'within'            => [ 'is completely within' , [ 'starts' , 'equals' , 'during' , 'finishes' ] ] ,
        'apart'             => [ 'does not overlap' , [ 'before' , 'meets' , 'met_by' , 'after' ] ] ,
        'sharing_time'      => [ 'overlaps for some time with' , [ 'overlaps' , 'finished_by' , 'contains' , 'starts' , 'equals' , 'started_by' , 'during' , 'finishes' , 'overlapped_by' ] ] ,
        'starting_together' => [ 'starts at the same time as' , [ 'starts' , 'equals' , 'started_by' ] ] ,
        'ending_together'   => [ 'ends at the same time as' , [ 'finished_by' , 'equals' , 'finishes' ] ] ,
        'same_time'         => [ 'starts and ends at the same time as' , [ 'equals' ] ] ,
    ];

    // The relations of Allen in the words of the page
    public const RELATIONS =
    [
        'before'        => 'ends some time before the start of' ,
        'meets'         => 'ends exactly at the start of' ,
        'overlaps'      => 'starts first and ends during' ,
        'finished_by'   => 'starts earlier than and ends together with' ,
        'contains'      => 'starts earlier and ends later than' ,
        'starts'        => 'starts together with and ends earlier than' ,
        'equals'        => 'starts and ends at the same time as' ,
        'started_by'    => 'starts together with and ends later than' ,
        'during'        => 'starts later and ends earlier than' ,
        'finishes'      => 'starts later than and ends together with' ,
        'overlapped_by' => 'starts during and ends later than' ,
        'met_by'        => 'starts exactly at the end of' ,
        'after'         => 'starts some time after the end of' ,
    ];

    /** @param array{int , int} $first start and end
     @param array{int , int} $second start and end **/
    public static function relationBetween(array $first , array $second) : string
    {
        [ $start , $end ]             = $first ;
        [ $other_start , $other_end ] = $second ;
        return match (true)
        {
            $end < $other_start    => 'before' ,
            $end === $other_start  => 'meets' ,
            $start > $other_end    => 'after' ,
            $start === $other_end  => 'met_by' ,
            $start < $other_start  => match ($end <=> $other_end) { -1 => 'overlaps' , 0 => 'finished_by' , 1 => 'contains' } ,
            $start === $other_start => match ($end <=> $other_end) { -1 => 'starts' , 0 => 'equals' , 1 => 'started_by' } ,
            default                => match ($end <=> $other_end) { -1 => 'during' , 0 => 'finishes' , 1 => 'overlapped_by' } ,
        } ;
    }

    /** @param string[] $allowed names of relations, at least one **/
    public static function describe(array $allowed) : string
    {
        foreach (self::PHRASES as [ $phrase , $relations ])
        {
            if( $relations === $allowed )
            {
                return $phrase ;
            }
        }
        return implode(', or ' , array_map(static fn (string $name) => self::RELATIONS[$name] , $allowed)) ;
    }

    public static function lengthOf(int $minutes) : string
    {
        $parts = [ intdiv($minutes , 60) > 0 ? intdiv($minutes , 60).' h' : null , $minutes % 60 > 0 ? ($minutes % 60).' min' : null ] ;
        return implode(' ' , array_filter($parts)) ;
    }
}
