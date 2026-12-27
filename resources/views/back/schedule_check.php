<?php
use App\Services\AI\Tasks\ScheduleWords ;

// Add your custom css files here. (will located in header)
$extra_links_header = '' ;

// Add your custom js files here. (will located in footer)
$extra_links_footer = '' ;

// call the header include.
include 'layout/header.php' ;

// After a wrong request a field can hold anything, also a list
$typed_value = static function (string $list , int $number , string $field) use ($typed) : string
{
    $value = $typed[$list][$number][$field] ?? '' ;
    return is_scalar($value) ? (string) $value : '' ;
} ;
$options     = static function (array $choices , string $selected) : string
{
    $html = '' ;
    foreach ( $choices as $value => $text )
    {
        $html .= '<option value="'.e($value).'"'.((string) $value === $selected ? ' selected' : '').' >'.e($text).'</option>' ;
    }
    return $html ;
} ;
// A day and a time. The day does not count without a time
$day_and_time = static function (int $number , string $end , string $label) use ($typed_value , $options) : string
{
    $day = $typed_value('steps' , $number , $end.'_day') ;
    return '
                            <select name="steps['.$number.']['.$end.'_day]" class="form-control" style="display:inline-block;width:auto;" aria-label="'.e($label.' of step '.$number.', day').'" >'.$options([ '-1' => 'Day before' , '0' => 'Same day' , '1' => 'Day after' ] , $day === '' ? '0' : $day).'</select>
                            <input type="time" name="steps['.$number.']['.$end.'_time]" value="'.e($typed_value('steps' , $number , $end.'_time')).'" class="form-control" style="display:inline-block;width:auto;" aria-label="'.e($label.' of step '.$number.', time').'" >' ;
} ;

echo '
<!-- page content -->
<div class="right_col" role="main">

    <center>
        <h3>'.e($title_of_page).'</h3>
        <p>Appointment of <strong>'.e($patient_name).'</strong> on <strong>'.e($appointment_time).'</strong></p>
    </center>

    <div class="col-md-12 col-sm-12 col-xs-12" style="margin-bottom:100px;text-align:left;font-size:16px;overflow-wrap:break-word;" >
        <div class="alert alert-warning" role="note" style="color:#333;text-shadow:none;" >
            '.e($notice).'
        </div>' ;

if( $explanation !== null )
{
    echo '
        <h4 id="check_outcome" >Nothing was checked</h4>
        <p>'.e($explanation).'</p>
        <p>All other pages of the clinic, also booking and canceling appointments, work without this check.</p>' ;
}
elseif( $report !== null )
{
    $headlines =
    [
        'schedule_found' => 'One possible schedule was found' ,
        'conflict'       => 'These entries can not all be true' ,
        'undecided'      => 'The check could not decide' ,
    ] ;
    $meanings  =
    [
        'schedule_found' => 'It shows only that your entries fit together in time. It is not a medical recommendation, and nothing was booked or changed. Times without the word "given" are only examples, there can be many others.' ,
        'conflict'       => 'No times exist that fit to all entries of this list. The check shows one conflict, and there can be others: please check again after you changed something.' ,
        'undecided'      => 'There are too many possible orders to try all of them. This is neither a schedule nor a conflict. With fewer steps, or with more clock times, it can decide.' ,
    ] ;

    echo '
        <h4 id="check_outcome" >'.e($headlines[$report['outcome']]).'</h4>
        <p>'.e($meanings[$report['outcome']]).'</p>' ;

    if( $report['schedule'] !== null )
    {
        echo '
        <div class="table-responsive" >
            <table id="schedule" class="table table-striped table-bordered" style="background-color:white;text-align:left;" >
                <thead>
                    <tr><th>Step</th><th>Start</th><th>End</th></tr>
                </thead>
                <tbody>' ;
                foreach ( $report['schedule'] as $place )
                {
                    echo '
                    <tr>
                        <td>'.e($place['step']).'</td>
                        <td>'.e($place['starts_at']).($place['is_start_given'] ? ' (given)' : '').'</td>
                        <td>'.e($place['ends_at']).($place['is_end_given'] ? ' (given)' : '').'</td>
                    </tr>' ;
                }
                echo '
                </tbody>
            </table>
        </div>' ;
    }

    if( $report['conflict'] !== null )
    {
        echo '
        <ul id="conflict_entries" >' ;
        foreach ( $report['conflict']['entries'] as $entry )
        {
            echo '
            <li>'.e($entry).'</li>' ;
        }
        echo '
        </ul>
        <p>'.($report['conflict']['is_minimal'] ? 'If you leave out any one of them, the others of this list fit together.' : 'Perhaps not all of them are needed for the conflict.').'</p>' ;

        if( $report['conflict']['reasons'] !== [] )
        {
            echo '
        <p>Why, step by step:</p>
        <ol id="conflict_reasons" >' ;
            foreach ( $report['conflict']['reasons'] as $reason )
            {
                echo '
            <li>'.e($reason).'</li>' ;
            }
            echo '
        </ol>' ;
        }
    }

    if( $report['durations'] !== [] )
    {
        echo '
        <h4>Lengths</h4>
        <ul id="durations" >' ;
        foreach ( $report['durations'] as $duration )
        {
            echo '
            <li>'.e($duration).'</li>' ;
        }
        echo '
        </ul>
        <p>"Duration not checked" means that the clock times do not say how long this step really is. Enter its start and its end to check it.</p>' ;
    }

    echo '
        <h4>How this answer was made</h4>
        <p>Fixed rules for times, without a language model. This list is only shown here and not saved.</p>' ;
    $steps_of_trace = $report['steps'] ;
    include 'layout/ai_audit_trace.php' ;
}

if( $why_no_form !== null )
{
    // The result above says the same
    echo $explanation !== null ? '' : '
        <p>'.e($why_no_form).'</p>' ;
}
else
{
    $kinds         = array_diff_key(ScheduleWords::KINDS , [ 'appointment' => '' ]) ;
    $phrases       = array_map(static fn (array $phrase) => $phrase[0] , ScheduleWords::PHRASES) ;
    $names_of_steps = [] ;
    for ( $number = 1 ; $number <= ScheduleWords::STEPS_OF_THE_FORM ; $number++ )
    {
        $names_of_steps[$number] = 'Step '.$number.($number === 1 ? ' (Appointment)' : '') ;
    }

    echo '
        <hr>
        <form id="schedule_form" method="post" action="'.e(route('appointments.schedule_check.run' , [ 'appointment_id' => $appointment_id ])).'" >
            '.csrf_field().'
            <h4>Steps around this appointment</h4>
            <p>Enter only what you know. Clock times and lengths are optional. Only times, lengths and the numbers of the steps are sent to the AI service, not the names of the steps and nothing about the patient. Nothing of this form is saved.</p>
            <div class="table-responsive" >
                <table class="table table-bordered" style="background-color:white;text-align:left;" >
                    <thead>
                        <tr><th>Step</th><th>What is it?</th><th>Starts at</th><th>Ends at</th><th>Takes at least (minutes)</th></tr>
                    </thead>
                    <tbody>' ;
                    foreach ( $names_of_steps as $number => $name )
                    {
                        echo '
                        <tr>
                            <th>'.$number.'</th>
                            <td>'.($number === 1 ? 'Appointment' : '
                                <select name="steps['.$number.'][kind]" class="form-control" aria-label="Kind of step '.$number.'" >'.$options([ '' => 'Not used' ] + $kinds , $typed_value('steps' , $number , 'kind')).'</select>').'
                            </td>
                            <td style="white-space:nowrap;" >'.($number === 1 ? e($appointment_time) : $day_and_time($number , 'start' , 'Start')).'
                            </td>
                            <td style="white-space:nowrap;" >'.$day_and_time($number , 'end' , 'End').'
                            </td>
                            <td>
                                <input type="number" min="1" max="'.ScheduleWords::LONGEST_MINIMUM.'" step="1" name="steps['.$number.'][minimum_minutes]" value="'.e($typed_value('steps' , $number , 'minimum_minutes')).'" class="form-control" style="width:110px;" aria-label="Shortest length of step '.$number.' in minutes" >
                            </td>
                        </tr>' ;
                    }
                    echo '
                    </tbody>
                </table>
            </div>

            <h4>How the steps belong together</h4>
            <div class="table-responsive" >
                <table class="table table-bordered" style="background-color:white;text-align:left;" >
                    <tbody>' ;
                    for ( $number = 1 ; $number <= ScheduleWords::RELATIONS_OF_THE_FORM ; $number++ )
                    {
                        echo '
                        <tr>
                            <td><select name="relations['.$number.'][first]" class="form-control" aria-label="First step in line '.$number.'" >'.$options([ '' => 'Not used' ] + $names_of_steps , $typed_value('relations' , $number , 'first')).'</select></td>
                            <td><select name="relations['.$number.'][phrase]" class="form-control" aria-label="Relation in line '.$number.'" >'.$options([ '' => 'Not used' ] + $phrases , $typed_value('relations' , $number , 'phrase')).'</select></td>
                            <td><select name="relations['.$number.'][second]" class="form-control" aria-label="Second step in line '.$number.'" >'.$options([ '' => 'Not used' ] + $names_of_steps , $typed_value('relations' , $number , 'second')).'</select></td>
                        </tr>' ;
                    }
                    echo '
                    </tbody>
                </table>
            </div>
            <button type="submit" id="check_schedule" class="btn btn-primary" >Check this schedule</button>
        </form>' ;
}

echo '
    </div>
</div>
<!-- /page content -->' ;

include 'layout/footer.php' ;
