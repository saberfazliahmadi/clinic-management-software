<?php
namespace AppEHR\Http\Controller ;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PatientsPhotoController;
use App\Models\ActivityLog;
use App\Models\patients_photo;
use App\Responses\Responses;
use App\Services\AI\AiNotice;
use App\Services\AI\Results\AiResult;
use App\Services\AI\Tasks\PhotoCheck;
use AppEHR\Services\PatientsEHRDocumentsService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;

/** The photo check only advises. It runs when somebody presses its button, shows the result and changes nothing:
 the photo stays as it is, and the small previews exist only in the page **/
class PhotoCheckController extends Controller
{
    private const REASONS =
    [
        AiResult::DISABLED       => 'The photo check is turned off on this server.' ,
        AiResult::NOT_PRIVATE    => 'The AI service is outside of the private network of this server, so no photo is sent to it. Please tell the person who runs this server.' ,
        AiResult::REFUSED        => 'The AI service did not accept this photo. If this happens with every photo, please tell the person who runs this server.' ,
        AiResult::INVALID_ANSWER => 'The answer of the AI service could not be used, because it does not fit to this photo.' ,
        AiResult::BUSY           => 'The AI service checks other photos at the moment. Please try it again in a few seconds.' ,
        AiResult::EMPTY_FILE     => 'The file is empty.' ,
        AiResult::TOO_LARGE      => 'The file is too large for the check.' ,
    ];

    public function __construct(private PatientsEHRDocumentsService $PatientsEHRDocumentsService , private PhotoCheck $PhotoCheck)
    {
    }

    public function check(string $encrypted_photo_id)
    {
        try
        {
            // The same rules as for opening the photo: one of another clinic does not exist
            $photo = patients_photo::findPhotoOfThisClinic(encryptDecrypt('decrypt' , $encrypted_photo_id)) ;
            $disk  = Storage::disk(PatientsPhotoController::DISK) ;
            if( $photo === null || !$disk->exists($photo->pathOfFile()) )
            {
                abort(404) ;
            }

            $patient = $this->PatientsEHRDocumentsService->fetchInfoOfThisPatientId($photo->patients_photos_patient_related_id) ;
            $result  = $this->PhotoCheck->run($disk->get($photo->pathOfFile())) ;
            if( $result->isAvailable() )
            {
                ActivityLog::record('ehr.check_photo' , $photo->patients_photos_id) ;
            }
        }
        catch (QueryException $exception)
        {
            return Responses::failedWithException( 'home' , '' , 'Can not check this photo!' , $exception ) ;
        }

        // The previews are in the page itself, so the browser must not keep it
        return response(Responses::view('EHR::photo_check' ,
        [
            'title_of_page'    => 'Photo Check' ,
            'notice'           => AiNotice::TEXT ,
            'patient_name'     => $patient->patient_first_name.' '.$patient->patient_last_name ,
            'photo_id'         => $photo->patients_photos_id ,
            'address_of_photo' => route('ehr.photo' , encryptDecrypt('encrypt' , $photo->patients_photos_id)) ,
            'explanation'      => $result->isAvailable() ? null : AiNotice::explain($result , self::REASONS) ,
            'report'           => $result->isAvailable() ? $result->data() : null ,
        ]))->header('Cache-Control' , 'no-store, private') ;
    }
}
