<?php
namespace AppEHR\Services;

use App\Models\patients_general_info;
use App\Services\AI\Privacy\PatientIdentifiers;
use App\Services\AI\Results\AiResult;
use App\Services\AI\Tasks\MedicationSafetyCheck;
use AppEHR\Http\PrepareData;
use AppEHR\Models\PatientsEHRDocument;
use Illuminate\Support\Carbon;

/** Collects the texts for the medication check. A draft gets the same text of the drugs that saving would give it **/
class MedicationCheckService
{
    private const HISTORY = [ 'patient_surgery_history' , 'patient_disease_background' , 'patient_medication_history' , 'patient_allergies_history' , 'patient_more_description' ] ;

    public function __construct(private PrepareData $PrepareData , private MedicationSafetyCheck $medication_safety_check)
    {
    }

    /** A tab that the clinic has hidden sends no fields. Then the saved history of the patient counts **/
    public function checkDraft(patients_general_info $patient , array $request_validated) : AiResult
    {
        return $this->check($patient , $this->PrepareData->prepareCommonDrugVariable($request_validated) , $this->PrepareData->prepareHistoryOfPatient($request_validated)) ;
    }

    public function checkSaved(patients_general_info $patient , PatientsEHRDocument $ehr_document) : AiResult
    {
        return $this->check($patient , $ehr_document->EHR_document_prescribed_common_drug) ;
    }

    private function check(patients_general_info $patient , ?string $prescription , array $history = []) : AiResult
    {
        $history += $patient->only(self::HISTORY) ;
        $texts    =
        [
            'allergies'          => (string) $history['patient_allergies_history'] ,
            'conditions'         => $history['patient_disease_background']."\n".$history['patient_surgery_history'] ,
            'note'               => (string) $history['patient_more_description'] ,
            'medication_history' => (string) $history['patient_medication_history'] ,
        ] ;
        $identifiers = new PatientIdentifiers(
            first_name:      $patient->patient_first_name ,
            last_name:       $patient->patient_last_name ,
            mobile_number:   $patient->patient_mobile_number ,
            phone_number:    $patient->patient_phone_number ,
            email:           $patient->patient_email_address ,
            address:         $patient->patient_address ,
            national_number: $patient->patient_nationality_number ,
            external_id:     $patient->patient_from_external_platform_id ,
        ) ;
        return $this->medication_safety_check->run((string) $prescription , $texts , $identifiers , $this->prepareAge($patient->patient_birth_day)) ;
    }

    /** The rules need only this and not the date of birth. A date before 1900 belongs to another calendar or is a mistake **/
    private function prepareAge(?string $birth_day) : string
    {
        if( !preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/' , (string) $birth_day , $date) || $date[1] < 1900 || !checkdate((int) $date[2] , (int) $date[3] , (int) $date[1]) )
        {
            return 'unknown' ;
        }

        $birth_day = Carbon::parse($birth_day) ;
        if( $birth_day->isFuture() )
        {
            return 'unknown' ;
        }
        return $birth_day->age >= 18 ? 'adult' : 'child' ;
    }
}
