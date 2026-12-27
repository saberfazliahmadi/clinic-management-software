<?php
namespace AppEHR\Http\Requests;

/** The fields of the EHR form that the medication check needs, with the same rules as for saving **/
class MedicationDraftRequest extends PatientsEHRDocumentStoreRequest
{
    private const FIELDS =
    [
        'common_drug' , 'common_drug.*.name' , 'common_drug.*.usage' , 'keyboard_medications_picker' ,
        'patient_surgery_history' , 'patient_disease_background' , 'patient_medication_history' , 'patient_allergies_history' ,
        'patient_more_description' , 'common_hypersensitivity_2311' , 'typed_keyboard_savabegh' ,
    ];

    public function rules() : array
    {
        return array_intersect_key(parent::rules() , array_flip(self::FIELDS)) + [ 'common_hypersensitivity_2311.*' => 'nullable|string' ] ;
    }
}
