<?php
namespace AppEHR\Http\Requests;

use App\Rules\CheckUploadedPhotoRule;
use App\Rules\CheckValidityOfAppointmentIDRule;
use Illuminate\Foundation\Http\FormRequest;

class PatientsEHRDocumentStoreRequest extends FormRequest
{
    public function authorize() : bool
    {
        return true;
    }

    public function rules() : array
    {
        return [
            "_method"                                 => 'sometimes|in:post',
            "common_hypersensitivity_2311"            => 'sometimes|nullable|array',
            "typed_keyboard_savabegh"                 => 'sometimes|nullable|string',
            "patient_surgery_history"                 => 'sometimes|nullable|string',
            "patient_disease_background"              => 'sometimes|nullable|string',
            "patient_medication_history"              => 'sometimes|nullable|string',
            "patient_allergies_history"               => 'sometimes|nullable|string',
            "common_drug"                             => 'sometimes|nullable|array',
            "common_drug.*.name"                      => 'sometimes|nullable|string',
            "common_drug.*.usage"                     => 'sometimes|nullable|string',
            "keyboard_medications_picker"             => 'sometimes|nullable|string',
            "common_diet"                             => 'sometimes|nullable|array' ,
            "keyboard_common_diet"                    => 'sometimes|nullable|string',
            "common_return_date"                      => 'sometimes|nullable|array',
            "keyboard_common_return_date"             => 'sometimes|nullable|string',
            "image"                                   => [ 'bail' , 'sometimes' , 'nullable' , 'file' , 'mimes:jpeg,png,jpg,gif' , 'max:10048' , new CheckUploadedPhotoRule() ],
            "keyboard_paraclinic_file_title"          => 'sometimes|nullable|string',
            "keyboard_chart_1"                        => 'sometimes|nullable|string|max:255',
            "keyboard_chart_2"                        => 'sometimes|nullable|string|max:255',
            "keyboard_chart_3"                        => 'sometimes|nullable|string|max:255',
            "keyboard_chart_4"                        => 'sometimes|nullable|string|max:255',
            "doc_date_created"                        => 'sometimes|nullable|date|min:10|date_format:Y-m-d' ,
            "encrypted_patient_id"                    => 'required',
            "encrypted_patient_name"                  => 'required',
            "EHR_document_related_appointment_id"     => [ 'sometimes' , 'nullable' , 'integer' , app(CheckValidityOfAppointmentIDRule::class) ] ,
            "EHR_document_related_clinic_doctor_name" => 'sometimes|nullable|string',
            "patient_more_description"                => 'sometimes|nullable|string'
        ];
    }
}
