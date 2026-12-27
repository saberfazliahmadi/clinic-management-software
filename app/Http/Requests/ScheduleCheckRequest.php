<?php

namespace App\Http\Requests;

use App\Services\AI\Privacy\ScheduleEntries;
use App\Services\AI\Tasks\ScheduleWords;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ScheduleCheckRequest extends FormRequest
{
    public function authorize() : bool
    {
        // The controller looks for the appointment only in the clinic of the user
        return true;
    }

    public function rules() : array
    {
        $rules =
        [
            'steps'     => [ 'nullable' , 'array:'.implode(',' , range(1 , ScheduleWords::STEPS_OF_THE_FORM)) ] ,
            'relations' => [ 'nullable' , 'array:'.implode(',' , range(1 , ScheduleWords::RELATIONS_OF_THE_FORM)) ] ,
            // The start of the appointment is saved and not a field of the form
            'steps.1'   => [ 'nullable' , 'array:end_day,end_time,minimum_minutes' ] ,
        ];
        for( $step = 1 ; $step <= ScheduleWords::STEPS_OF_THE_FORM ; $step++ )
        {
            if( $step !== ScheduleEntries::APPOINTMENT )
            {
                $rules["steps.$step"]            = [ 'nullable' , 'array:kind,start_day,start_time,end_day,end_time,minimum_minutes' ] ;
                $rules["steps.$step.kind"]       = [ 'bail' , 'nullable' , 'string' , Rule::in(array_diff(array_keys(ScheduleWords::KINDS) , [ 'appointment' ])) ] ;
                $rules["steps.$step.start_day"]  = [ 'bail' , 'nullable' , 'string' , 'in:-1,0,1' ] ;
                $rules["steps.$step.start_time"] = [ 'bail' , 'nullable' , 'string' , 'date_format:H:i' ] ;
            }
            $rules["steps.$step.end_day"]         = [ 'bail' , 'nullable' , 'string' , 'in:-1,0,1' ] ;
            $rules["steps.$step.end_time"]        = [ 'bail' , 'nullable' , 'string' , 'date_format:H:i' ] ;
            $rules["steps.$step.minimum_minutes"] = [ 'bail' , 'nullable' , 'integer' , 'between:1,'.ScheduleWords::LONGEST_MINIMUM ] ;
        }
        for( $relation = 1 ; $relation <= ScheduleWords::RELATIONS_OF_THE_FORM ; $relation++ )
        {
            $rules["relations.$relation"]        = [ 'nullable' , 'array:first,phrase,second' ] ;
            $rules["relations.$relation.first"]  = [ 'bail' , 'nullable' , 'integer' , 'between:1,'.ScheduleWords::STEPS_OF_THE_FORM ] ;
            $rules["relations.$relation.phrase"] = [ 'bail' , 'nullable' , 'string' , Rule::in(array_keys(ScheduleWords::PHRASES)) ] ;
            $rules["relations.$relation.second"] = [ 'bail' , 'nullable' , 'integer' , 'between:1,'.ScheduleWords::STEPS_OF_THE_FORM ] ;
        }
        return $rules;
    }

    public function attributes() : array
    {
        $names = [] ;
        for( $step = 1 ; $step <= ScheduleWords::STEPS_OF_THE_FORM ; $step++ )
        {
            foreach( [ 'kind' => 'kind' , 'start_day' => 'day of the start' , 'start_time' => 'start time' , 'end_day' => 'day of the end' , 'end_time' => 'end time' , 'minimum_minutes' => 'shortest length' ] as $field => $name )
            {
                $names["steps.$step.$field"] = "$name of step $step" ;
            }
        }
        for( $relation = 1 ; $relation <= ScheduleWords::RELATIONS_OF_THE_FORM ; $relation++ )
        {
            foreach( [ 'first' => 'first step' , 'phrase' => 'relation' , 'second' => 'second step' ] as $field => $name )
            {
                $names["relations.$relation.$field"] = "$name in line $relation" ;
            }
        }
        return $names;
    }

    public function after() : array
    {
        return
        [
            function (Validator $validator)
            {
                if( $validator->errors()->isEmpty() )
                {
                    $this->checkThatTheEntriesBelongTogether($validator) ;
                }
            }
        ];
    }

    private function checkThatTheEntriesBelongTogether(Validator $validator) : void
    {
        $steps         = $this->stepsOfTheForm() ;
        $relations     = $this->relationsOfTheForm() ;
        $has_a_minimum = false ;
        foreach( $steps as $number => $step )
        {
            if( $number !== ScheduleEntries::APPOINTMENT && $step['kind'] === null )
            {
                $validator->errors()->add("steps.$number.kind" , "Please choose what step $number is.") ;
            }
            $has_a_minimum = $has_a_minimum || $step['minimum_minutes'] !== null ;
        }
        foreach( $relations as $number => $relation )
        {
            if( in_array(null , $relation , true) )
            {
                $validator->errors()->add("relations.$number" , "Please choose both steps and the words between them in line $number.") ;
            }
            elseif( $relation['first'] === $relation['second'] )
            {
                $validator->errors()->add("relations.$number" , "Line $number needs two different steps.") ;
            }
            elseif( !isset($steps[$relation['first']] , $steps[$relation['second']]) )
            {
                $validator->errors()->add("relations.$number" , "Line $number names a step that is empty.") ;
            }
        }
        if( $relations === [] && !$has_a_minimum )
        {
            $validator->errors()->add('relations' , 'Please say how at least two steps belong together, or how long a step has to be.') ;
        }
    }

    /** The entries in the form that the check needs. The date and the time are those of the saved appointment **/
    public function entriesFor(string $date , string $time) : ScheduleEntries
    {
        return ScheduleEntries::of($date , $time , $this->stepsOfTheForm() , $this->relationsOfTheForm()) ;
    }

    // Without the lines that were not used. The day alone does not count, because one of its choices is always selected
    private function stepsOfTheForm() : array
    {
        $steps = [ ScheduleEntries::APPOINTMENT => null ] ;
        foreach( (array) $this->input('steps') as $number => $step )
        {
            $steps[$number] = $step ;
        }

        $used = [] ;
        foreach( $steps as $number => $step )
        {
            $entry =
            [
                'kind'            => $step['kind'] ?? null ,
                'starts_at'       => isset($step['start_time']) ? ScheduleEntries::minutesOf($step['start_day'] ?? '0' , $step['start_time']) : null ,
                'ends_at'         => isset($step['end_time']) ? ScheduleEntries::minutesOf($step['end_day'] ?? '0' , $step['end_time']) : null ,
                'minimum_minutes' => isset($step['minimum_minutes']) ? (int) $step['minimum_minutes'] : null ,
            ];
            if( $number === ScheduleEntries::APPOINTMENT || array_filter($entry , static fn ($value) => $value !== null) !== [] )
            {
                $used[$number] = $entry ;
            }
        }
        return $used ;
    }

    private function relationsOfTheForm() : array
    {
        $used = [] ;
        foreach( (array) $this->input('relations') as $number => $relation )
        {
            $entry =
            [
                'first'  => isset($relation['first'])  ? (int) $relation['first']  : null ,
                'phrase' => $relation['phrase'] ?? null ,
                'second' => isset($relation['second']) ? (int) $relation['second'] : null ,
            ];
            if( array_filter($entry , static fn ($value) => $value !== null) !== [] )
            {
                $used[$number] = $entry ;
            }
        }
        return $used ;
    }
}
