<?php
namespace App\Http\Controllers;

use App\Http\Requests\ScheduleCheckRequest;
use App\Models\ActivityLog;
use App\Models\patients_appointment;
use App\Responses\Responses;
use App\Services\AI\AiNotice;
use App\Services\AI\AiSettings;
use App\Services\AI\Privacy\ScheduleEntries;
use App\Services\AI\Results\AiResult;
use App\Services\AI\Tasks\ScheduleCheck;
use Illuminate\Database\QueryException;

/** The schedule check only advises. It runs when somebody presses its button, shows the result and books or changes nothing.
 The id is a parameter of the methods, because $request->appointment_id reads the fields of the form before the address **/
class ScheduleCheckController extends Controller
{
    private const NO_TIME = 'This appointment has no valid date and time, so there is nothing to compare the other steps with.' ;
    private const REASONS =
    [
        AiResult::DISABLED       => 'The schedule check is turned off on this server.' ,
        AiResult::REFUSED        => 'The AI service did not accept these entries. If this happens every time, please tell the person who runs this server.' ,
        AiResult::INVALID_ANSWER => 'The answer of the AI service could not be used, because it does not fit to these entries.' ,
    ];

    // Opens the form. This never asks the AI service
    public function show($appointment_id)
    {
        try
        {
            $appointment = patients_appointment::fetchAppointmentWithItsPatient($appointment_id) ;
            return $appointment === null ? $this->answerThatItDoesNotExist() : $this->showPage($appointment , (array) old()) ;
        }
        catch (QueryException $exception)
        {
            return Responses::failedWithException( 'home' , '' , 'Can not open the schedule check!' , $exception ) ;
        }
    }

    public function check(ScheduleCheckRequest $request , ScheduleCheck $schedule_check , $appointment_id)
    {
        try
        {
            $appointment = patients_appointment::fetchAppointmentWithItsPatient($appointment_id) ;
            if( $appointment === null )
            {
                return $this->answerThatItDoesNotExist() ;
            }
            if( !ScheduleEntries::isDateAndTime($appointment->appointment_date , $appointment->appointment_time) )
            {
                return $this->showPage($appointment , $request->validated() , self::NO_TIME) ;
            }

            $result = $schedule_check->run($request->entriesFor($appointment->appointment_date , $appointment->appointment_time)) ;
            if( !$result->isAvailable() )
            {
                return $this->showPage($appointment , $request->validated() , AiNotice::explain($result , self::REASONS)) ;
            }
            ActivityLog::record('appointment.check_schedule' , (int) $appointment_id) ;
            return $this->showPage($appointment , $request->validated() , null , $result->data()) ;
        }
        catch (QueryException $exception)
        {
            return Responses::failedWithException( 'home' , '' , 'Can not check this schedule!' , $exception ) ;
        }
    }

    private function answerThatItDoesNotExist()
    {
        return Responses::failed( 'home' , '' , 'The Requested Appointment of Patient Does Not Exist!' ) ;
    }

    /** @param array $typed what the user entered, also if it is wrong **/
    private function showPage(patients_appointment $appointment , array $typed , ?string $explanation = null , ?array $report = null)
    {
        $why_no_form = match (true)
        {
            !AiSettings::fromConfig()->allowsClinicalChecks()                                                  => self::REASONS[AiResult::DISABLED] ,
            !ScheduleEntries::isDateAndTime($appointment->appointment_date , $appointment->appointment_time) => self::NO_TIME ,
            default                                                                                            => null ,
        } ;

        return Responses::view('back.schedule_check' ,
        [
            'title_of_page'    => 'Schedule Check' ,
            'notice'           => AiNotice::TEXT ,
            'appointment_id'   => $appointment->appointment_id ,
            'patient_name'     => $appointment->patient_first_name.' '.$appointment->patient_last_name ,
            'appointment_time' => trim($appointment->appointment_date.' '.$appointment->appointment_time) ,
            'why_no_form'      => $why_no_form ,
            'typed'            => [ 'steps' => $typed['steps'] ?? [] , 'relations' => $typed['relations'] ?? [] ] ,
            'explanation'      => $explanation ,
            'report'           => $report ,
        ]) ;
    }
}
