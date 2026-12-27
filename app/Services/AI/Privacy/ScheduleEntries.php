<?php
namespace App\Services\AI\Privacy;

use App\Services\AI\Tasks\ScheduleWords;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** The entries of the schedule check. Only numbers and the names of relations are sent: no date, no kind of a step and nothing
 about the patient. The dates and the kinds stay here for the page. The times are minutes from midnight at the start of the day
 of the appointment, as on a clock on the wall, without a change to summer time **/
final class ScheduleEntries implements AiPayload
{
    public const APPOINTMENT = 1 ;

    /** @param array<int , array{kind: string , starts_at: ?int , ends_at: ?int , minimum_minutes: ?int}> $steps
     @param array<int , array{first: int , phrase: string , second: int}> $relations **/
    private function __construct(private DateTimeImmutable $midnight , private array $steps , private array $relations)
    {
    }

    /** @param array $steps by their number. The start of step 1 is always the time of the appointment
     @param array $relations by their number **/
    public static function of(string $date , string $time , array $steps , array $relations) : self
    {
        if( !self::isDateAndTime($date , $time) )
        {
            throw new InvalidArgumentException('An appointment without a date and a time') ;
        }

        $nothing = [ 'starts_at' => null , 'ends_at' => null , 'minimum_minutes' => null ] ;
        $steps   = [ self::APPOINTMENT => [ 'kind' => 'appointment' , 'starts_at' => self::minutesOf('0' , $time) ] + ($steps[self::APPOINTMENT] ?? []) ] + $steps ;
        $steps   = array_map(static fn (array $step) => $step + $nothing , $steps) ;
        ksort($steps) ;
        ksort($relations) ;
        foreach ($steps as $step)
        {
            if( !isset(ScheduleWords::KINDS[$step['kind']]) )
            {
                throw new InvalidArgumentException('An unknown kind of a step') ;
            }
        }
        foreach ($relations as $relation)
        {
            if( !isset(ScheduleWords::PHRASES[$relation['phrase']] , $steps[$relation['first']] , $steps[$relation['second']]) )
            {
                throw new InvalidArgumentException('An unknown phrase or step of a relation') ;
            }
        }
        return new self(new DateTimeImmutable($date , new DateTimeZone('UTC')) , $steps , $relations) ;
    }

    // Older appointments can be without a time, and both columns are texts
    public static function isDateAndTime(?string $date , ?string $time) : bool
    {
        return preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/' , (string) $date , $parts) === 1
            && checkdate((int) $parts[2] , (int) $parts[3] , (int) $parts[1])
            && preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/' , (string) $time) === 1 ;
    }

    /** @param string $day -1 for the day before the appointment, 0 for the same day, 1 for the day after it **/
    public static function minutesOf(string $day , string $time) : int
    {
        [ $hours , $minutes ] = explode(':' , $time) ;
        return ((int) $day * 24 + (int) $hours) * 60 + (int) $minutes ;
    }

    public function toArray() : array
    {
        $payload = [ 'steps' => [] , 'relations' => [] ] ;
        foreach ($this->steps as $number => $step)
        {
            $payload['steps'][] = [ 'id' => $number , 'starts_at' => $step['starts_at'] , 'ends_at' => $step['ends_at'] , 'minimum_minutes' => $step['minimum_minutes'] ] ;
        }
        foreach ($this->relations as $number => $relation)
        {
            $payload['relations'][] = [ 'id' => $number , 'first' => $relation['first'] , 'second' => $relation['second'] , 'allowed' => ScheduleWords::PHRASES[$relation['phrase']][1] ] ;
        }
        return $payload ;
    }

    /** @return array<int , array{kind: string , starts_at: ?int , ends_at: ?int , minimum_minutes: ?int}> **/
    public function steps() : array
    {
        return $this->steps ;
    }

    /** @return array<int , array{first: int , phrase: string , second: int}> **/
    public function relations() : array
    {
        return $this->relations ;
    }

    public function nameOf(int $step) : string
    {
        return 'Step '.$step.' ('.ScheduleWords::KINDS[$this->steps[$step]['kind']].')' ;
    }

    public function dateAndTimeOf(int $minute) : string
    {
        return $this->midnight->modify(sprintf('%+d minutes' , $minute))->format('Y-m-d H:i') ;
    }
}
