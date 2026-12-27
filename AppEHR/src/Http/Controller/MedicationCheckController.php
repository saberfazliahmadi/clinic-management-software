<?php
namespace AppEHR\Http\Controller ;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\patients_general_info;
use App\Responses\Responses;
use App\Services\AI\AiNotice;
use App\Services\AI\Results\AiResult;
use AppEHR\Http\Requests\MedicationDraftRequest;
use AppEHR\Services\MedicationCheckService;
use AppEHR\Services\PatientsEHRDocumentsService;
use Illuminate\Database\QueryException;

/** The medication check only advises. It runs when somebody presses its button, shows the result and changes nothing.
 The ids are parameters of the methods, because $request->encrypted_patient_id reads the fields of the form before the address **/
class MedicationCheckController extends Controller
{
    private const REASONS =
    [
        AiResult::DISABLED       => 'The medication check is turned off on this server.' ,
        AiResult::REFUSED        => 'The AI service did not accept this record. It can have too many names for one check. If this happens with every record, please tell the person who runs this server.' ,
        AiResult::INVALID_ANSWER => 'The answer of the AI service could not be used, because it does not fit to this record.' ,
        AiResult::NO_MEDICATION  => 'There is no medication to check.' ,
        AiResult::TOO_LARGE      => 'This record is too long for one check.' ,
        AiResult::NOT_SCRUBBED   => 'The texts of this record could not be prepared, so they were not sent.' ,
    ];

    public function __construct(private PatientsEHRDocumentsService $PatientsEHRDocumentsService , private MedicationCheckService $MedicationCheckService)
    {
    }

    public function checkDraft(MedicationDraftRequest $request , string $encrypted_patient_id)
    {
        try
        {
            $patient = $this->PatientsEHRDocumentsService->fetchInfoOfThisPatientId(encryptDecrypt('decrypt' , $encrypted_patient_id)) ;
            if( $patient === null )
            {
                return Responses::failed( 'home' , '' , 'The Requested Patient Does Not Exist!' ) ;
            }

            $result = $this->MedicationCheckService->checkDraft($patient , $request->validated()) ;
            return $this->showResult($result , $patient , 'the health record that you are writing, as it was when you pressed the button. It was not saved' , 'ehr.check_draft' , $patient->patient_id) ;
        }
        catch (QueryException $exception)
        {
            return Responses::failedWithException( 'home' , '' , 'Can not check this prescription!' , $exception ) ;
        }
    }

    public function checkSaved(string $encrypted_ehr_id)
    {
        try
        {
            $ehr_document = $this->PatientsEHRDocumentsService->resultOfShowNewSavedEHR($encrypted_ehr_id) ;
            if( $ehr_document === null )
            {
                return Responses::failed( 'home' , '' , 'The Requested EHR Document Does Not Exist!' ) ;
            }
            $patient = $this->PatientsEHRDocumentsService->fetchInfoOfThisPatientId($ehr_document->EHR_document_patient_related_id) ;
            if( $patient === null )
            {
                return Responses::failed( 'home' , '' , 'The Patient of This EHR Does Not Exist!' ) ;
            }

            $result = $this->MedicationCheckService->checkSaved($patient , $ehr_document) ;
            return $this->showResult($result , $patient , 'the medications of this saved health record, with the history of the patient as it is saved now' , 'ehr.check_saved' , $ehr_document->EHR_document_id) ;
        }
        catch (QueryException $exception)
        {
            return Responses::failedWithException( 'home' , '' , 'Can not check this prescription!' , $exception ) ;
        }
    }

    private function showResult(AiResult $result , patients_general_info $patient , string $what_was_checked , string $action , int $entity_id)
    {
        if( $result->isAvailable() )
        {
            ActivityLog::record($action , $entity_id) ;
        }

        return Responses::view('EHR::medication_check' ,
        [
            'title_of_page'    => 'Medication Check' ,
            'notice'           => AiNotice::TEXT ,
            'patient_name'     => $patient->patient_first_name.' '.$patient->patient_last_name ,
            'what_was_checked' => $what_was_checked ,
            'explanation'      => $result->isAvailable() ? null : AiNotice::explain($result , self::REASONS) ,
            'report'           => $result->isAvailable() ? $result->data() : null ,
        ]) ;
    }
}
