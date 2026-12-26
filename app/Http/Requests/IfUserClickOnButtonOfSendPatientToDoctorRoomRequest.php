<?php
namespace App\Http\Requests;

use App\Rules\CheckValidityOfAppointmentIDRule;
use Illuminate\Foundation\Http\FormRequest;

class IfUserClickOnButtonOfSendPatientToDoctorRoomRequest extends FormRequest
{
    public function authorize() : bool
    {
        return true;
    }

    public function rules() : array
    {
        return [
        'appointment_id'               => [ 'required' , 'integer' , app(CheckValidityOfAppointmentIDRule::class) ] ,
        // The amounts are grouped by appointment_id, because every patient of the form has a list of services
        'money_receive'                => 'sometimes|min:1|array'            ,
        'money_receive.*'              => 'required|array'                   ,
        'money_receive.*.*'            => 'required|integer|min:0'           ,
        'send_patient_to_doctors_room' => 'required|in:true'
        ];
    }

    public function messages()
    {
        $invalid_amount_message = 'The patient was not sent, because the amount of a selected service is not a whole positive number. Please correct the amount of this service in the settings.' ;
        return [
        'appointment_id.required' => 'Send patient to doctor\'s room was not successfully done!<br>Please select one of the patient from list and then click on "Send Patient to doctor\'s room" Button' ,
        'money_receive.*.required'     => 'The patient was not sent, because the selected amount was not readable. Please reload the page and try again.' ,
        'money_receive.*.array'        => 'The patient was not sent, because the selected amount was not readable. Please reload the page and try again.' ,
        'money_receive.*.*.required'   => $invalid_amount_message ,
        'money_receive.*.*.integer'    => $invalid_amount_message ,
        'money_receive.*.*.min'        => $invalid_amount_message ,
        ];
    }
}