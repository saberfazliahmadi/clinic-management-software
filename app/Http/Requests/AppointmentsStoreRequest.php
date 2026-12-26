<?php
namespace App\Http\Requests;

use App\Rules\CheckPatientBelongsToThisClinicRule;
use Illuminate\Foundation\Http\FormRequest;

class AppointmentsStoreRequest extends FormRequest
{
    public function authorize() : bool
    {
        return true;
    }

    public function rules() : array
    {
        return [
        'choose_time_for_this_patient_id'   => [ 'required' , new CheckPatientBelongsToThisClinicRule(true) ] ,
        'choose_time_for_this_date'         => 'required|min:6|max:10|date_format:Y-m-d' ,
        'appointment_time'                  => 'required|min:4|max:6|date_format:H:i' ,
        'appointment_child_dr_related_name' => 'sometimes|nullable|string' ,
        'appointment_service_type'          => 'sometimes|nullable|string' ,
        ];
    }
}
