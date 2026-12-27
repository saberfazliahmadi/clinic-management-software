<?php
namespace AppEHR\Http\Controller ;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Responses\Responses;
use App\Services\AI\AiSettings;
use AppEHR\Exceptions\MessageRefusedException;
use AppEHR\Http\Requests\PatientsEHRDocumentStoreRequest;
use AppEHR\Http\Requests\SendMessageRequest;
use AppEHR\MessageSender;
use AppEHR\Services\PatientMessagesService;
use AppEHR\Services\PatientsEHRDocumentsService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

/** In this controller, according to the Single Responsibility and Open-Closed Principles of SOLID
 we use DB::transaction via middleware for some methods like store().
 In addition, to have a cleaner controller, all logic is transferred into the Service Layer.

 Remember that, when in a controller using a method from a Service class, you should pass all the required variable parameters one by one
 It means you should never use Illuminate\Http\Request; in your Service class,
 Because if you do not do this, you will face some problems when you want to write a PHPUnitTest/Job/Que/ArtisanCommand and call a method of this Service class from anywhere else in the future.
 In fact, your Service's methods should be callable from wherever you will need them in the future.
 By definition, a service should take some variables from wherever they come, apply some logic to them, and finally return them.
 So, imagine that your service class is a separate unit, which should be able to deal with variables in the future that will be passed into that form everywhere. */
class PatientsEHRDocumentController extends Controller
{
    private $PatientsEHRDocumentsService ;
    private $PatientMessagesService ;
    public function __construct(PatientsEHRDocumentsService $PatientsEHRDocumentsService , PatientMessagesService $PatientMessagesService)
    {
        $this->PatientsEHRDocumentsService = $PatientsEHRDocumentsService ;
        $this->PatientMessagesService      = $PatientMessagesService ;
    }

    public function create(Request $request)
    {
        try
        {
            $decrypted_request_patient_id    = encryptDecrypt('decrypt',$request->encrypted_patient_id) ;
            $result_of_patients_photo        = $this->PatientsEHRDocumentsService->resultOfPatientsEHRPhoto($decrypted_request_patient_id)    ;
            $result_of_patients_ehr_document = $this->PatientsEHRDocumentsService->resultOfPatientsEHRDocument($decrypted_request_patient_id) ;
            ActivityLog::record('ehr.open' , (int) $decrypted_request_patient_id) ;

            return Responses::view('EHR::ehr_create' ,
            [
                'title_of_page'                             => 'EHR of Patient'                          ,
                'has_clinical_checks'                       => AiSettings::fromConfig()->allowsClinicalChecks() ,
                'has_photo_checks'                          => AiSettings::fromConfig()->allowsPhotoChecks() ,
                'EHR_document_patient_related_id_encrypted' => $request->encrypted_patient_id            ,
                'EHR_document_dr_related_id'                => findAdminIdFromUsersTable()               ,
                'EHR_document_related_appointment_id'       => $request->appointment_id                  ,
                'EHR_document_related_clinic_doctor_name'   => $request->child_dr_related_name           ,
                'result_of_patients_photo'                  => $result_of_patients_photo                 ,
                'count_result_of_patients_photo'            => $result_of_patients_photo->count()        ,
                'result_of_patients_ehr_document'           => $result_of_patients_ehr_document          ,
                'count_result_of_patients_ehr_document'     => $result_of_patients_ehr_document->count() ,
                'result_of_patients_general_infos'          => $this->PatientsEHRDocumentsService->fetchInfoOfThisPatientId($decrypted_request_patient_id)
            ]) ;
        }
        catch (QueryException $exception)
        {
            return Responses::failedWithException( 'home' , '' , 'Can not display this EHR!' , $exception ) ;
        }
    }

    public function store(PatientsEHRDocumentStoreRequest $request)
    {
        try
        {
            $request_validated            = $request->validated() ;
            $decrypted_request_patient_id = encryptDecrypt('decrypt', $request->encrypted_patient_id ) ;

            if ( ! $this->PatientsEHRDocumentsService->updateThisPatientGeneralInfoFromEHRPage($decrypted_request_patient_id , $request_validated) )
            {
                return Responses::failed( 'home', '' , "New personal information of patient DOES NOT updated!\nSo, the New Photo and new EHR document information of patient DID NOT save!" ) ;
            }

            $result_store_new_ehr_doc = $this->PatientsEHRDocumentsService->storeNewEHRDoc($request_validated , $decrypted_request_patient_id) ;
            if ( ! $result_store_new_ehr_doc->exists() )
            {
                return Responses::Failed( 'home' , '' , "New EHR document information and Photo of patient DID NOT save!\nBut New personal information of patient UPDATED successfully!" ) ;
            }

            ActivityLog::record('ehr.create' , $result_store_new_ehr_doc->EHR_document_id) ;

            $is_photo_uploaded = '';
            // If an image was sent from the user's form
            if ( $request->hasFile('image') )
            {
                if($this->PatientsEHRDocumentsService->storePatientPhotoFromEHRPage( $request , $decrypted_request_patient_id )->exists)
                {
                    $is_photo_uploaded = 'true';
                }
                else
                {
                    return Responses::Failed('home', '', "New Photo of patient DID NOT save!\nBut the new EHR document information and New personal information have been saved successfully!");
                }
            }
            return Responses::Success('ehr.show' , [ 'encrypted_ehr_id' => encryptDecrypt('encrypt', $result_store_new_ehr_doc->EHR_document_id ) , 'encrypted_patient_name' => $request_validated['encrypted_patient_name'] , 'is_photo_uploaded' => $is_photo_uploaded ] , '' ) ;
        }
        catch (QueryException $exception)
        {
            return Responses::failedWithException('home', '' , "Because of an error, we CAN NOT save :\nthe new EHR information\nand new personal information\nand new photo of this patient!" , $exception) ;
        }
    }

    public function show(Request $request)
    {
        try
        {
            $result_show_new_saved_ehr = $this->PatientsEHRDocumentsService->resultOfShowNewSavedEHR($request->encrypted_ehr_id) ;
            ActivityLog::record('ehr.view' , $result_show_new_saved_ehr->EHR_document_id) ;
            // Saved and read in the time zone of the clinic (APP_TIMEZONE). A record that was imported can have no date
            $saved_at = $result_show_new_saved_ehr->created_at ;

            return Responses::view('EHR::ehr_show' ,
            [
                'title_of_page'                            => 'The new EHR information for '.encryptDecrypt('decrypt', $request->encrypted_patient_name)."\nwas successfully saved".($saved_at === null ? '' : ' on the date '.$saved_at->format('Y/m/d')) ,
                'EHR_document_patient_related_id'          => $result_show_new_saved_ehr->EHR_document_patient_related_id ,
                'EHR_document_prescribed_common_drug'      => $result_show_new_saved_ehr->EHR_document_prescribed_common_drug ,
                'EHR_document_prescribed_common_diet'      => $result_show_new_saved_ehr->EHR_document_prescribed_common_diet ,
                'EHR_document_prescribed_next_appointment' => $result_show_new_saved_ehr->EHR_document_prescribed_next_appointment ,
                'EHR_document_related_clinic_doctor_name'  => $result_show_new_saved_ehr->EHR_document_related_clinic_doctor_name ,
                'EHR_document_charts'                      => $result_show_new_saved_ehr->chartsWithTitles(explode(',' , Auth::user()->cms_menu_title)) ,
                'EHR_document_dr_related_id'               => findAdminIdFromUsersTable() ,
                'is_photo_uploaded'                        => $request->is_photo_uploaded ,
                'has_clinical_checks'                      => AiSettings::fromConfig()->allowsClinicalChecks() ,
                'encrypted_ehr_id'                         => encryptDecrypt('encrypt' , $result_show_new_saved_ehr->EHR_document_id)
            ] + $this->PatientMessagesService->resultOfPreview($result_show_new_saved_ehr) ) ;
        }
        catch (QueryException $exception)
        {
            return Responses::failedWithException( 'home' , '' , 'Can not show new saved EHR!' , $exception);
        }
    }

    // The id is a parameter, because $request->encrypted_ehr_id reads the fields of the form before the address
    public function sendMessage(SendMessageRequest $request , string $encrypted_ehr_id)
    {
        $channel          = $request->validated('channel') ;
        $about_sms_credit = $channel === 'sms' ? ' No SMS credit was used.' : '' ;
        $page_of_ehr      = [] ;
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

            $page_of_ehr = [ 'encrypted_ehr_id' => $encrypted_ehr_id , 'encrypted_patient_name' => encryptDecrypt('encrypt' , $patient->patient_first_name.' '.$patient->patient_last_name) ] ;
            $reason      = $this->PatientMessagesService->send($ehr_document , $channel , $request->boolean('include_medications')) ;
            if( $reason !== null )
            {
                return Responses::failed( 'ehr.show' , $page_of_ehr , 'The Message WAS NOT Sent: '.$reason ) ;
            }

            ActivityLog::record('ehr.send_message' , $ehr_document->EHR_document_id) ;
            return Responses::success( 'ehr.show' , $page_of_ehr , 'The Message Was Sent By '.MessageSender::CHANNELS[$channel] ) ;
        }
        catch (QueryException $exception)
        {
            return Responses::failedWithException( 'home' , '' , 'The Message WAS NOT Sent: We have an error in the database.' , $exception ) ;
        }
        catch (MessageRefusedException $exception)
        {
            return Responses::failedWithException( 'ehr.show' , $page_of_ehr , 'The Message WAS NOT Sent: The provider refused it.'.$about_sms_credit , $exception ) ;
        }
        catch (Throwable $exception)
        {
            return Responses::failedWithException( 'ehr.show' , $page_of_ehr , 'We Do Not Know If The Message Was Sent: The provider did not answer as expected. Ask the patient before you send it again.'.$about_sms_credit , $exception ) ;
        }
    }
}