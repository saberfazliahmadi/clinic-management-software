<?php
use App\Http\Controllers\PatientsPhotoController;
use AppEHR\Http\Controller\MedicationCheckController;
use AppEHR\Http\Controller\PatientsEHRDocumentController;
use AppEHR\Http\Controller\PhotoCheckController;
use Illuminate\Support\Facades\Route;

// The photos of patients. There is no 'auth' here, because it sends guests to the login page and the level check answers them with 403
Route::middleware([ 'web' , 'CheckPageAccessibilityBasedOnLevelOfUser:Admin' , 'PreventBannedUsers' , 'throttle:100,1,ehr_photo' ])
->get('/ehr/photo/{encrypted_photo_id}' , [ PatientsPhotoController::class , 'show' ])->name('ehr.photo')->whereAlphaNumeric('encrypted_photo_id') ;

// Protected routes which are accessible for Authenticated Admin/SuperAdmin
// All Routes related to patients_e_h_r_documents model
Route::middleware([ 'web' , 'auth' , 'PreventBannedUsers' , 'CheckPageAccessibilityBasedOnLevelOfUser:Admin' , 'throttle:100,1' , 'ProvideHeaderData' ])->prefix('/ehr')->group(function()
{
    //Route::get(''                                                                           , [ PatientsEHRDocumentController::class , 'index'  ] )->name('ehr.index'       ) ;
    Route::get('/create/{encrypted_patient_id}/{appointment_id?}/{child_dr_related_name?}' , [ PatientsEHRDocumentController::class , 'create' ] )->name('ehr.create')->whereAlphaNumeric('encrypted_patient_id')->whereNumber('appointment_id')->where(['child_dr_related_name' => config('global.regex_rule_of_encrypted_id') ])->middleware([ 'CheckValidityOfPatientID' , 'CheckValidityOfAppointmentID' ]);
    Route::post('/{encrypted_patient_id}/store'                                            , [ PatientsEHRDocumentController::class , 'store'  ] )->name('ehr.store' )->whereAlphaNumeric('encrypted_patient_id')->middleware([ 'CheckValidityOfPatientID' , 'TransactionOnDatabaseToRollbackWhenExceptionsHappen'] ) ;
    Route::get('/{encrypted_ehr_id}/{encrypted_patient_name}/{is_photo_uploaded?}'         , [ PatientsEHRDocumentController::class , 'show'   ] )->name( 'ehr.show' )->whereAlphaNumeric('encrypted_ehr_id')->where( [ 'is_photo_uploaded' => '(?!check$)[a-zA-Z0-9]+' , 'encrypted_patient_name' => '(?!(?:send_message|check_saved|check_draft)$)'.config('global.regex_rule_of_encrypted_id') ] )->middleware('CheckValidityOfEHRID') ;
    // The last parts of the route above can not be one of the actions below, so opening their addresses in the browser does nothing and shows no EHR
    Route::post('/{encrypted_ehr_id}/send_message'                                         , [ PatientsEHRDocumentController::class , 'sendMessage' ] )->name('ehr.send_message')->whereAlphaNumeric('encrypted_ehr_id')->middleware([ 'throttle:10,1,ehr_message' , 'CheckValidityOfEHRID' ]) ;
    // Advice about the medications from the AI service. Both only read, and both count for the same limit
    Route::post('/{encrypted_patient_id}/check_draft'                                      , [ MedicationCheckController::class , 'checkDraft' ] )->name('ehr.check_draft')->whereAlphaNumeric('encrypted_patient_id')->middleware([ 'throttle:10,1,medication_check' , 'CheckValidityOfPatientID' ]) ;
    Route::post('/{encrypted_ehr_id}/check_saved'                                          , [ MedicationCheckController::class , 'checkSaved' ] )->name('ehr.check_saved')->whereAlphaNumeric('encrypted_ehr_id')->middleware([ 'throttle:10,1,medication_check' , 'CheckValidityOfEHRID' ]) ;
    // Advice about the quality of a saved photo, also only from its button
    Route::post('/photo/{encrypted_photo_id}/check'                                        , [ PhotoCheckController::class , 'check' ] )->name('ehr.check_photo')->whereAlphaNumeric('encrypted_photo_id')->middleware('throttle:10,1,photo_check') ;
    //Route::get('/{encrypted_ehr_id}/edit'                                                    , [ PatientsEHRDocumentController::class , 'edit'   ] )->name('ehr.edit'       )->whereAlphaNumeric('encrypted_ehr_id')->middleware('CheckValidityOfEHRID');
    //Route::put('/{encrypted_ehr_id}'                                                         , [ PatientsEHRDocumentController::class , 'update' ] )->name('ehr.update'     )->whereAlphaNumeric('encrypted_ehr_id')->middleware('CheckValidityOfEHRID');
    //Route::get('/{encrypted_ehr_id}/destroy'                                                 , [ PatientsEHRDocumentController::class , 'destroy'] )->name('ehr.destroy'    )->whereAlphaNumeric('encrypted_ehr_id')->middleware('CheckValidityOfEHRID');
});