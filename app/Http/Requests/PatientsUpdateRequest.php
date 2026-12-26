<?php
namespace App\Http\Requests;
use App\Rules\CheckMobileNumberDuplicationForUpdatePatientRule;
use App\Rules\CheckMobileNumberLengthRule;
use App\Rules\CheckPatientNameRule;
use Illuminate\Foundation\Http\FormRequest;

class PatientsUpdateRequest extends FormRequest
{
    public function authorize() : bool
    {
        return true;
    }

    public function rules() : array
    {
        return [
            'patient_first_name'            => [ 'required' , 'min:2' , new CheckPatientNameRule() ] ,
            'patient_last_name'             => [ 'required' , 'min:2' , new CheckPatientNameRule() ] ,
            'patient_mobile_number'         => [ 'bail' , 'required' , new CheckMobileNumberLengthRule() , app(CheckMobileNumberDuplicationForUpdatePatientRule::class) ] ,
            'patient_nationality_number'    => 'sometimes|nullable|numeric|min:1' ,
            'patient_last_appointment_date' => 'sometimes|nullable|date|min:10|date_format:Y-m-d' ,
            'patient_birth_day'             => 'sometimes|nullable|date|min:10|date_format:Y-m-d' ,
            'patient_address'               => 'sometimes|nullable|string' ,
            'patient_phone_number'          => 'sometimes|nullable|numeric|min:1' ,
            'patient_email_address'         => 'sometimes|nullable|email|min:1' ,
            'patient_relationship_status'   => 'sometimes|nullable|in:divorced,married,single' ,
            'patient_gender'                => 'sometimes|nullable|in:male,female' ,
            'patient_surgery_history'       => 'sometimes|nullable|string' ,
            'patient_disease_background'    => 'sometimes|nullable|string' ,
            'patient_medication_history'    => 'sometimes|nullable|string' ,
            'patient_allergies_history'     => 'sometimes|nullable|string' ,
            'patient_more_description'      => 'sometimes|nullable|string'
        ];
    }
}
