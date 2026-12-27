<?php
use App\Http\Controllers\AiInspectorController ;
use App\Http\Controllers\AiServiceController ;
use App\Http\Controllers\GuidelineController ;
use App\Http\Controllers\GuidelineQuestionController ;
use App\Http\Controllers\GuidelineReviewController ;
use App\Http\Controllers\HomeController ;
use App\Http\Controllers\HeaderController ;
use App\Http\Controllers\FinancialTransactionController;
use App\Http\Controllers\PatientsAppointmentController;
use App\Http\Controllers\PatientsGeneralInfoController;
use App\Http\Controllers\ScheduleCheckController;
use App\Http\Controllers\UserController;
use App\Services\AI\Inspector\Scenarios;
use AppEHR\Http\Controller\PatientsEHRDocumentController;
use Illuminate\Support\Facades\Route;
/* These routes are loaded by the RouteServiceProvider within a group which contains the "web" middleware group. */
/* Remember, when define a new route you should follow this structure based on default laravel Doc to follow standards
Verb        URI	                    Action	 RouteName
GET	        /photos	                index	 photos.index
GET	        /photos/create	        create	 photos.create
POST        /photos	                store	 photos.store
GET	        /photos/{photo}         show	 photos.show
GET	        /photos/{photo}/edit	edit	 photos.edit
PUT/PATCH	/photos/{photo}	        update	 photos.update
DELETE	    /photos/{photo}	        destroy	 photos.destroy */

Auth::routes();
Route::view('/' , 'auth.login');

Route::middleware([ 'auth' , 'PreventBannedUsers' , 'throttle:100,1' ])->group(function()
{
    // Protected routes which are accessible for Authenticated User/Admin/SuperAdmin
    Route::middleware([ 'CheckPageAccessibilityBasedOnLevelOfUser:User' , 'ProvideHeaderData' ])->group(function()
    {
        // All routes related to header
        Route::post('send_patient_to_doctor_room'       , [ HeaderController::class , 'ifUserClickOnButtonSendPatientToDoctorRoom' ] )->name('send_patient_to_doctor_room')->middleware('TransactionOnDatabaseToRollbackWhenExceptionsHappen') ;

        Route::get('/home'                              , [ HomeController::class   , 'index' ] )->name('home');

        // All Routes related to patients_general_infos model
        Route::prefix('/patients')->group(function()
        {
            Route::get(''                               , [ PatientsGeneralInfoController::class, 'index'  ])->name('patients.index'  );
            Route::get('/create'                        , [ PatientsGeneralInfoController::class, 'create' ])->name('patients.create' );
            Route::post(''                              , [ PatientsGeneralInfoController::class, 'store'  ])->name('patients.store'  );
            Route::get('/show'                          , [ PatientsGeneralInfoController::class, 'show'   ])->name('patients.show'   );
            Route::get('/{encrypted_patient_id}/edit'   , [ PatientsGeneralInfoController::class, 'edit'   ])->name('patients.edit'   )->whereAlphaNumeric('encrypted_patient_id')->middleware('CheckValidityOfPatientID');
            Route::put('/{encrypted_patient_id}'        , [ PatientsGeneralInfoController::class, 'update' ])->name('patients.update' )->whereAlphaNumeric('encrypted_patient_id')->middleware('CheckValidityOfPatientID');
            Route::delete('/{encrypted_patient_id}'     , [ PatientsGeneralInfoController::class, 'destroy'])->name('patients.destroy')->whereAlphaNumeric('encrypted_patient_id')->middleware('CheckValidityOfPatientID');
        });

        // All Routes related to patients_appointments model
        Route::prefix('/appointments')->group(function()
        {
            Route::get(''                                      , [ PatientsAppointmentController::class , 'index'  ])->name('appointments.index'   );
            Route::get('/create/{encrypted_patient_id}/{date}' , [ PatientsAppointmentController::class , 'create' ])->name('appointments.create'  )->whereAlphaNumeric('encrypted_patient_id' )->where(['date' => config('global.regex_rule_of_show_date') ])->middleware('CheckValidityOfPatientID');
            Route::post(''                                     , [ PatientsAppointmentController::class , 'store'  ])->name('appointments.store'   )->middleware('TransactionOnDatabaseToRollbackWhenExceptionsHappen') ;
            Route::get('/show'                                 , [ PatientsAppointmentController::class , 'show'   ])->name('appointments.show'    );
            //Route::get('/{appointment_id}/edit'                 , [ PatientsAppointmentController::class  , 'edit'   ])->name('appointments.edit'         )->whereNumber('appointment_id');
            //Route::put('/{appointment_id}'                      , [ PatientsAppointmentController::class  , 'update' ])->name('appointments.update'       )->whereNumber('appointment_id');
            Route::delete('/{appointment_id}'                  , [ PatientsAppointmentController::class , 'destroy'])->name('appointments.destroy' )->whereNumber('appointment_id')->middleware('CheckValidityOfAppointmentID');
            Route::patch('/{appointment_id}/cancel'            , [ PatientsAppointmentController::class , 'cancel' ])->name('appointments.cancel'  )->whereNumber('appointment_id')->middleware('CheckValidityOfAppointmentID');
            Route::patch('/{appointment_id}/restore'           , [ PatientsAppointmentController::class , 'restore'])->name('appointments.restore' )->whereNumber('appointment_id')->middleware('CheckValidityOfAppointmentID');
            // The schedule check only advises. The page asks the AI service only after its button was pressed
            Route::get('/{appointment_id}/schedule_check'      , [ ScheduleCheckController::class , 'show'  ])->name('appointments.schedule_check'     )->whereNumber('appointment_id')->middleware('CheckValidityOfAppointmentID');
            Route::post('/{appointment_id}/schedule_check'     , [ ScheduleCheckController::class , 'check' ])->name('appointments.schedule_check.run' )->whereNumber('appointment_id')->middleware([ 'CheckValidityOfAppointmentID' , 'throttle:10,1,schedule_check' ]);
        });

        // All Routes related to financial_transactions model
        Route::prefix('/financial')->group(function()
        {
            Route::get(''                                     , [ FinancialTransactionController::class , 'index' ] )->name('financial.index') ;
            Route::get('/create'                              , [ FinancialTransactionController::class , 'create'] )->name('financial.create') ;
            Route::post(''                                    , [ FinancialTransactionController::class , 'store' ] )->name('financial.store') ;
            Route::get('/show'                                , [ FinancialTransactionController::class , 'show'  ] )->name('financial.show') ;
            //Route::get('/{financial_id}/edit'                  , [ FinancialTransactionController::class  , 'edit'  ])->name('financial.edit'   )->whereNumber('financial_id')->middleware('CheckValidityOfFinancialID');
            //Route::put('/{financial_id}'                       , [ FinancialTransactionController::class  , 'update'])->name('financial.update' )->whereNumber('financial_id')->middleware('CheckValidityOfFinancialID');
            Route::delete('/{financial_id}'                   , [ FinancialTransactionController::class , 'destroy'])->name('financial.destroy')->whereNumber('financial_id');
            Route::get('/main_page'                           , [ FinancialTransactionController::class , 'showMainFinancialPage' ] )->name('financial.main.page') ;
        });
    });

    // Protected routes which are accessible for Authenticated Admin/SuperAdmin
    // All Routes related to patients_e_h_r_documents model
    //Route::prefix('/ehr')->middleware([ 'CheckPageAccessibilityBasedOnLevelOfUser:Admin' , 'ProvideHeaderData' ])->group(function()
    //{
    //    //Route::get(''                                                                           , [ PatientsEHRDocumentController::class , 'index'  ] )->name('ehr.index'       ) ;
    //    Route::get('/create/{encrypted_patient_id}/{appointment_id?}/{child_dr_related_name?}' , [ PatientsEHRDocumentController::class , 'create' ] )->name('ehr.create')->whereAlphaNumeric('encrypted_patient_id')->whereNumber('appointment_id')->where(['child_dr_related_name' => config('global.regex_rule_of_encrypted_id') ])->middleware([ 'CheckValidityOfPatientID' , 'CheckValidityOfAppointmentID' ]);
    //    Route::post('/{encrypted_patient_id}/store'                                            , [ PatientsEHRDocumentController::class , 'store'  ] )->name('ehr.store' )->whereAlphaNumeric('encrypted_patient_id')->middleware([ 'CheckValidityOfPatientID' , 'TransactionOnDatabaseToRollbackWhenExceptionsHappen'] ) ;
    //    Route::get('/{encrypted_ehr_id}/{encrypted_patient_name}/{is_photo_uploaded?}'         , [ PatientsEHRDocumentController::class , 'show'   ] )->name( 'ehr.show' )->whereAlphaNumeric(['encrypted_ehr_id' , 'is_photo_uploaded'])->where( [ 'encrypted_patient_name' => config('global.regex_rule_of_encrypted_id') ] )->middleware('CheckValidityOfEHRID') ;
    //    //Route::get('/{encrypted_ehr_id}/edit'                                                    , [ PatientsEHRDocumentController::class , 'edit'   ] )->name('ehr.edit'       )->whereAlphaNumeric('encrypted_ehr_id')->middleware('CheckValidityOfEHRID');
    //    //Route::put('/{encrypted_ehr_id}'                                                         , [ PatientsEHRDocumentController::class , 'update' ] )->name('ehr.update'     )->whereAlphaNumeric('encrypted_ehr_id')->middleware('CheckValidityOfEHRID');
    //    //Route::get('/{encrypted_ehr_id}/destroy'                                                 , [ PatientsEHRDocumentController::class , 'destroy'] )->name('ehr.destroy'    )->whereAlphaNumeric('encrypted_ehr_id')->middleware('CheckValidityOfEHRID');
    //}) ;

    // These routes have different types of accessibility based on user's level field (User, Admin, SuperAdmin),
    // Which will be checked on group middleware
    // All Routes related to users model
    Route::prefix('/users')->group(function()
    {
        Route::middleware([ 'CheckPageAccessibilityBasedOnLevelOfUser:SuperAdmin' , 'ProvideHeaderData' ])->group(function()
        {
            //Route::get(''                   , [ UserController::class , 'index'         ] )->name('users.index'             ) ;
            Route::get('/edit_group'      , [ UserController::class , 'editGroup'      ] )->name('users.edit.group'  ) ;
            Route::put('/update_group'    , [ UserController::class , 'updateGroup'    ] )->name('users.update.group') ;
            Route::get('/create'          , [ UserController::class , 'create'         ] )->name('users.create'      )->middleware('CheckUserIsClinicOwner') ;
            Route::post(''                , [ UserController::class , 'store'          ] )->name('users.store'       )->middleware('CheckUserIsClinicOwner') ;
            //Route::get('/{user_id}/destroy' , [ UserController::class , 'destroy'       ] )->name('users.destroy'           )->whereAlphaNumeric('user_id')->middleware('CheckValidityOfUserID');
            Route::get('/activities_logs' , [ UserController::class , 'showLogs'       ] )->name('users.show.logs'   )->middleware('CheckUserIsClinicOwner') ;
        });

        Route::middleware([ 'CheckPageAccessibilityBasedOnLevelOfUser:Admin' , 'ProvideHeaderData' ])->group(function()
        {
            Route::get('/edit'            , [ UserController::class , 'edit'           ] )->name('users.edit'        ) ;
            Route::put('/update'          , [ UserController::class , 'update'         ] )->name('users.update'      ) ;
        });

        Route::middleware([ 'CheckPageAccessibilityBasedOnLevelOfUser:User' , 'ProvideHeaderData' ])->group(function()
        {
            Route::get('/edit_password'   , [ UserController::class , 'editPassword'   ] )->name('users.edit.password'  );
            Route::put('/update_password' , [ UserController::class , 'updatePassword' ] )->name('users.update.password');
        });
    });

    // The guidelines of the clinic. Keep the addresses with a word before "/{id}"
    Route::prefix('/guidelines')->middleware([ 'CheckPageAccessibilityBasedOnLevelOfUser:Admin' , 'CheckGuidelinesAreTurnedOn' , 'ProvideHeaderData' ])->group(function()
    {
        Route::get(''                               , [ GuidelineController::class , 'index'    ])->name('guidelines.index'  );
        Route::get('/create'                        , [ GuidelineController::class , 'create'   ])->name('guidelines.create' );
        Route::post(''                              , [ GuidelineController::class , 'store'    ])->name('guidelines.store'  );
        Route::get('/ask'                           , [ GuidelineQuestionController::class , 'show' ])->name('guidelines.ask'    );
        Route::post('/ask'                          , [ GuidelineQuestionController::class , 'ask'  ])->name('guidelines.ask.run')->middleware('throttle:10,1,guideline_ask');
        Route::get('/{id}'                          , [ GuidelineController::class , 'show'     ])->name('guidelines.show'   )->whereNumber('id');
        Route::get('/{id}/file'                     , [ GuidelineController::class , 'showFile' ])->name('guidelines.file'   )->whereNumber('id');
        Route::post('/{id}/extract'                 , [ GuidelineController::class , 'extract'  ])->name('guidelines.extract')->whereNumber('id')->middleware('throttle:10,1,guideline_extract');
        Route::delete('/{id}'                       , [ GuidelineController::class , 'destroy'  ])->name('guidelines.destroy')->whereNumber('id');
        Route::patch('/{id}/entries/{entry}/confirm' , [ GuidelineReviewController::class , 'confirm' ])->name('guidelines.entries.confirm')->whereNumber([ 'id' , 'entry' ]);
        Route::patch('/{id}/entries/{entry}/refine'  , [ GuidelineReviewController::class , 'refine'  ])->name('guidelines.entries.refine' )->whereNumber([ 'id' , 'entry' ]);
        Route::patch('/{id}/entries/{entry}/reject'  , [ GuidelineReviewController::class , 'reject'  ])->name('guidelines.entries.reject' )->whereNumber([ 'id' , 'entry' ]);
    });

    // The connection to the AI service, only for the owner of the clinic. No other page needs this service
    Route::prefix('/ai')->middleware([ 'CheckPageAccessibilityBasedOnLevelOfUser:SuperAdmin' , 'CheckUserIsClinicOwner' , 'ProvideHeaderData' ])->group(function()
    {
        Route::get('/status'           , [ AiServiceController::class , 'showStatus'     ] )->name('ai.status'          ) ;
        Route::post('/connection-test' , [ AiServiceController::class , 'testConnection' ] )->name('ai.connection_test' )->middleware('throttle:10,1,ai_test') ;
        // Only five fixed invented examples, so these work without AI_CLINICAL_CHECKS
        Route::get('/inspector'             , [ AiInspectorController::class , 'index' ] )->name('ai.inspector'     ) ;
        Route::post('/inspector/{scenario}' , [ AiInspectorController::class , 'run'   ] )->name('ai.inspector.run' )->whereIn('scenario' , Scenarios::KEYS)->middleware('throttle:10,1,ai_inspector') ;
    });

});