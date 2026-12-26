<?php
namespace App\Http\Controllers;

use App\Models\patients_photo;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Storage;

/** The photos are medical records. They are stored outside the public folder
and the show() method, which checks the clinic of the user, is the only way to open them **/
class PatientsPhotoController extends Controller
{
    private const DISK = 'ehr_photos' ;

    public function show($encrypted_photo_id)
    {
        $photo = patients_photo::findPhotoOfThisClinic(encryptDecrypt('decrypt', $encrypted_photo_id)) ;
        $disk  = Storage::disk(self::DISK) ;
        if( $photo === null || !$disk->exists($photo->pathOfFile()) )
        {
            abort(404) ;
        }

        // SVG photos were accepted before, and an opened SVG file can run scripts
        $is_safe_to_open = in_array($disk->mimeType($photo->pathOfFile()) , [ 'image/jpeg' , 'image/png' , 'image/gif' ] , true) ;

        return $disk->response($photo->pathOfFile() , null , [
            'X-Content-Type-Options' => 'nosniff' ,
            'Cache-Control'          => 'no-store, private' ,
        ] , $is_safe_to_open ? 'inline' : 'attachment') ;
    }

    public function PrepareKeyboardParaClinic($request_keyboard_paraclinic_file_title)
    {
        $keyboard_para_clinic_file_title_trick = NULL ;
        if( $request_keyboard_paraclinic_file_title !== '')
        {
            $keyboard_para_clinic_file_title_trick = $request_keyboard_paraclinic_file_title ;
        }
        return $keyboard_para_clinic_file_title_trick ;
    }

    public function preparationFileProcessAndUploadImage($request , $decrypted_request_patient_id)
    {
        $file     = $request->file('image') ;
        // A random name with the extension of the real content. Nothing of the name on the computer of the user is kept
        $fileName = $file->hashName() ;

        // The file is stored after its row, so a failed row leaves no file behind
        $photo = patients_photo::store_patient_photo_from_ehr_page(
        $fileName ,
        $this->PrepareKeyboardParaClinic($request->keyboard_paraclinic_file_title) ,
        $decrypted_request_patient_id );

        if( !$this->storeFile($file , $photo) )
        {
            $photo->forceDelete() ;
        }
        return $photo ;
    }

    private function storeFile($file , patients_photo $photo)
    {
        try
        {
            return $file->storeAs(dirname($photo->pathOfFile()) , basename($photo->pathOfFile()) , self::DISK) !== false ;
        }
        catch (\Exception $exception)
        {
            report($exception) ;
            return false ;
        }
    }
}
