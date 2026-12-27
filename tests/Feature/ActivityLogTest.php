<?php
namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\financial_transaction;
use App\Models\patients_photo;
use App\Models\User;
use AppEHR\Models\PatientsEHRDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FakesAiService;
use Tests\GuidelineFixtures;
use Tests\TestCase;

/**
 * Every record has its own id, so that an entry with the id of another record is noticed.
 */
class ActivityLogTest extends TestCase
{
    use FakesAiService;
    use GuidelineFixtures;

    // Of the user factory
    private const PASSWORD = '12345678' ;
    private const PATIENT  = [
        'patient_first_name'         => 'Wolfgang' ,
        'patient_last_name'          => 'Zimmermann' ,
        'patient_mobile_number'      => '09359998877' ,
        'patient_nationality_number' => '5512345678' ,
        'patient_address'            => 'Lindenstrasse 12' ,
        'patient_email_address'      => 'wolfgang@example.com' ,
        'patient_disease_background' => 'Multiple sclerosis' ,
    ];
    private const BOOKING = [ 'choose_time_for_this_patient_id' => '{patient}' , 'choose_time_for_this_date' => '2027-01-15' , 'appointment_time' => '10:30' , 'appointment_child_dr_related_name' => 'Dr Keller' , 'appointment_service_type' => 'Visit' ];
    private const SEND    = [ 'send_patient_to_doctors_room' => 'true' , 'appointment_id' => '201' , 'money_receive' => [ '201' => [ '5000' ] ] ];
    private const PAYMENT = [ 'amount_of_payment' => '7000' , 'financial_transaction_date' => '2026-12-26' , 'financial_transaction_type' => '+' , 'title_of_payment' => 'Laser of Zimmermann' , 'medical_document_number' => '101' , 'financial_transaction_child_dr_related_name' => 'Dr Keller' , 'financial_transaction_time' => '10:30' ];
    private const EHR     = [
        'encrypted_patient_id'                    => '{patient}' ,
        'encrypted_patient_name'                  => '{name}' ,
        'patient_more_description'                => 'Smokes since 1999' ,
        'typed_keyboard_savabegh'                 => '' ,
        'patient_surgery_history'                 => 'Appendix' ,
        'patient_disease_background'              => 'Multiple sclerosis' ,
        'patient_medication_history'              => 'Avonex' ,
        'patient_allergies_history'               => 'Penicillin' ,
        'keyboard_medications_picker'             => 'Rebif' ,
        'keyboard_common_diet'                    => 'No salt' ,
        'keyboard_common_return_date'             => 'Two weeks' ,
        'EHR_document_related_appointment_id'     => '' ,
        'EHR_document_related_clinic_doctor_name' => 'Dr Keller' ,
    ];
    private const STAFF          = [ 'name' => 'Ali Karimi' , 'email' => 'ali@example.com' , 'phone' => '+989121112233' , 'level_of_user' => '1' , 'password' => 'a-long-password' , 'password_confirmation' => 'a-long-password' ];
    private const STAFF_SETTINGS = [ 'name_of_user' => 'Shirin Admin' , 'id_of_user' => '{admin}' , 'status_of_user' => 'activated' , 'level_of_user' => '2' ];
    private const NEW_PASSWORD   = [ 'password' => self::PASSWORD , 'new_password' => 'another-password' , 're_type_new_password' => 'another-password' ];
    private const SCHEDULE       = [ 'steps' => [ 2 => [ 'kind' => 'fasting' , 'minimum_minutes' => '480' ] ] ];
    private const PASSAGE        = [ 'review_round' => '1' , 'text' => 'Rebif for Zimmermann' , 'kind' => 'dose' , 'population' => 'adult' ];
    private const PERSONAL_DATA  = [ 'Wolfgang' , 'Zimmermann' , '09359998877' , '5512345678' , 'Lindenstrasse' , 'wolfgang@example.com' , 'sclerosis' , 'Laser' , 'Keller' , '2027-01-15' , '7000' , 'Rebif' , 'Avonex' , 'Ali Karimi' , 'ali@example.com' , '989121112233' , 'Shirin' , 'shirin@example.com' , 'Leila' , 'Sibelius' , 'password' , '127.0.0.1' , 'http' ];

    /** @var User */
    private $clinic_owner ;
    /** @var User */
    private $admin ;
    /** @var string */
    private $working_directory ;
    /** @var MessageLogged[] */
    private $errors = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->working_directory = getcwd();
        chdir(public_path());
        Storage::fake('ehr_photos' , config('filesystems.disks.ehr_photos'));
        $this->fakeGuidelineDisk();
        Http::fake([ 'api.kavenegar.com/*' => Http::response([ 'return' => [ 'status' => 200 ] ]) ]);
        config([ 'services.kavenegar.api_key' => 'sms-key-55555' , 'services.bale.bot_token' => null ]);
        $this->turnClinicalChecksOn();
        $this->fakeAiService();

        $this->createClinic([ 'id' => 10 ] , 100);
        $money_is_on        = [ 'options_for_user' => serialize([ 't' ]) , 'financial_management' => 'Visit: 5000' ];
        $this->clinic_owner = $this->createClinic([ 'id' => 11 , 'name' => 'Leila Owner' ] + $money_is_on , 101);
        // Without passages, so it was not read yet
        $this->createGuidelineOf($this->clinic_owner , [ 'id' => 503 ]);
        $this->admin        = $this->createClinicOwner([ 'id' => 12 , 'name' => 'Shirin Admin' , 'email' => 'shirin@example.com' , 'parent_id' => 11 , 'user_level' => '2' ] + $money_is_on);

        Event::listen(MessageLogged::class , function (MessageLogged $log)
        {
            $log->level !== 'error' ?: $this->errors[] = $log;
        });
    }

    public function tearDown(): void
    {
        chdir($this->working_directory);
        File::deleteDirectory(storage_path('framework/testing/disks/ehr_photos'));

        parent::tearDown();
    }

    #[DataProvider('actions')]
    public function test_an_action_is_recorded_once_and_without_patient_data(string $actor , string $method , string $address , array $fields , array $expected_entry , ?array $saved_row)
    {
        $this->travelTo(now()->setTime(1 , 30));

        $this->send($actor , $method , $address , $fields);

        $this->assertActionSucceeded($saved_row);
        [$route_name , $action , $entity_type , $entity_id] = $expected_entry;
        $this->assertSame([ [
            'id'            => 1 ,
            'clinic_id'     => 11 ,
            'actor_user_id' => $actor === 'owner' ? 11 : 12 ,
            'action'        => $action ,
            'route_name'    => $route_name ,
            'method'        => $method ,
            'entity_type'   => $entity_type ,
            'entity_id'     => $entity_id ,
            // In the time zone of the clinic, as all other times
            'created_at'    => now()->format('Y-m-d H:i:s') ,
        ] ] , $this->entries());
        $this->assertNoPersonalData(json_encode(array_map(function ($entry) { return array_diff_key($entry , [ 'route_name' => '' , 'action' => '' ]); } , $this->entries())));
        $this->assertSame([] , $this->errors);
    }

    #[DataProvider('actions')]
    public function test_an_action_succeeds_when_its_entry_can_not_be_saved(string $actor , string $method , string $address , array $fields , array $expected_entry , ?array $saved_row)
    {
        $this->refuse('INSERT' , 'activity_logs');

        $response = $this->send($actor , $method , $address , $fields);

        $this->assertActionSucceeded($saved_row);
        $this->assertNull($response->baseResponse->exception ?? null);
        $this->assertSame([] , $this->entries());
        $this->assertCount(1 , $this->errors);
        $this->assertSame('Illuminate\Database\QueryException' , $this->errors[0]->context['Exception']);
        $this->assertNoPersonalData(json_encode(array_diff_key($this->errors[0]->context , [ 'Route Name' => '' , 'Action Name' => '' ])));
    }

    /**
     * The last value is a table row that exists after the action, or with "false" one that does not exist any more.
     */
    public static function actions(): array
    {
        $patient = self::patientForm(self::PATIENT);

        return [
            'add a patient'          => [ 'admin' , 'POST'   , '/patients'                    , $patient , [ 'patients.store' , 'patient.create' , 'Patient' , 102 ] , [ 'patients_general_infos' , [ 'patient_id' => 102 , 'patient_last_name' => 'Zimmermann' ] ] ] ,
            'change a patient'       => [ 'admin' , 'PUT'    , '/patients/{patient}'          , $patient , [ 'patients.update' , 'patient.update' , 'Patient' , 101 ] , [ 'patients_general_infos' , [ 'patient_id' => 101 , 'patient_last_name' => 'Zimmermann' ] ] ] ,
            'delete a patient'       => [ 'admin' , 'DELETE' , '/patients/{patient}'          , [] , [ 'patients.destroy' , 'patient.delete' , 'Patient' , 101 ] , [ 'patients_general_infos' , [ 'patient_id' => 101 , 'deleted_at' => null ] , false ] ] ,
            'book an appointment'    => [ 'admin' , 'POST'   , '/appointments'                , self::BOOKING , [ 'appointments.store' , 'appointment.create' , 'Appointment' , 203 ] , [ 'patients_appointments' , [ 'appointment_id' => 203 , 'appointment_date' => '2027-01-15' ] ] ] ,
            'delete an appointment'  => [ 'admin' , 'DELETE' , '/appointments/201'            , [] , [ 'appointments.destroy' , 'appointment.delete' , 'Appointment' , 201 ] , [ 'patients_appointments' , [ 'appointment_id' => 201 , 'deleted_at' => null ] , false ] ] ,
            'cancel an appointment'  => [ 'admin' , 'PATCH'  , '/appointments/201/cancel'     , [] , [ 'appointments.cancel' , 'appointment.cancel' , 'Appointment' , 201 ] , [ 'patients_appointments' , [ 'appointment_id' => 201 , 'appointment_canceling_status' => 't' ] ] ] ,
            'restore an appointment' => [ 'admin' , 'PATCH'  , '/appointments/202/restore'    , [] , [ 'appointments.restore' , 'appointment.restore' , 'Appointment' , 202 ] , [ 'patients_appointments' , [ 'appointment_id' => 202 , 'appointment_canceling_status' => 't' ] , false ] ] ,
            'send and record money'  => [ 'admin' , 'POST'   , '/send_patient_to_doctor_room' , self::SEND , [ 'send_patient_to_doctor_room' , 'appointment.send' , 'Appointment' , 201 ] , [ 'financial_transactions' , [ 'financial_transaction_id' => 302 , 'financial_transaction_amount' => '5000' ] ] ] ,
            'send without money'     => [ 'admin' , 'POST'   , '/send_patient_to_doctor_room' , array_diff_key(self::SEND , [ 'money_receive' => '' ]) , [ 'send_patient_to_doctor_room' , 'appointment.send' , 'Appointment' , 201 ] , [ 'patients_appointments' , [ 'appointment_id' => 201 , 'appointment_status' => '1' ] , false ] ] ,
            'add a payment'          => [ 'admin' , 'POST'   , '/financial'                   , self::PAYMENT , [ 'financial.store' , 'payment.create' , 'Payment' , 302 ] , [ 'financial_transactions' , [ 'financial_transaction_id' => 302 , 'financial_transaction_amount' => '7000' ] ] ] ,
            'delete a payment'       => [ 'admin' , 'DELETE' , '/financial/301'               , [] , [ 'financial.destroy' , 'payment.delete' , 'Payment' , 301 ] , [ 'financial_transactions' , [ 'financial_transaction_id' => 301 , 'deleted_at' => null ] , false ] ] ,
            'open the EHR form'      => [ 'admin' , 'GET'    , '/ehr/create/{patient}'        , [] , [ 'ehr.create' , 'ehr.open' , 'Patient' , 101 ] , null ] ,
            'save an EHR'            => [ 'admin' , 'POST'   , '/ehr/{patient}/store'         , self::EHR , [ 'ehr.store' , 'ehr.create' , 'EHR' , 402 ] , [ 'patients_e_h_r_documents' , [ 'EHR_document_id' => 402 , 'EHR_document_patient_related_id' => 101 ] ] ] ,
            'open a saved EHR'       => [ 'admin' , 'GET'    , '/ehr/{ehr}/{name}'            , [] , [ 'ehr.show' , 'ehr.view' , 'EHR' , 401 ] , null ] ,
            // The SMS uses one of the 100 credits of the clinic
            'send a message'         => [ 'admin' , 'POST'   , '/ehr/{ehr}/send_message'      , [ 'channel' => 'sms' ] , [ 'ehr.send_message' , 'ehr.send_message' , 'EHR' , 401 ] , [ 'users' , [ 'id' => 11 , 'notif_sms_credit' => 99 ] ] ] ,
            'check a draft'          => [ 'admin' , 'POST'   , '/ehr/{patient}/check_draft'   , [ 'keyboard_medications_picker' => 'Rebif' ] , [ 'ehr.check_draft' , 'ehr.check_draft' , 'Patient' , 101 ] , null ] ,
            'check a saved EHR'      => [ 'admin' , 'POST'   , '/ehr/{ehr}/check_saved'       , [] , [ 'ehr.check_saved' , 'ehr.check_saved' , 'EHR' , 401 ] , null ] ,
            'check a photo'          => [ 'admin' , 'POST'   , '/ehr/photo/{photo}/check'     , [] , [ 'ehr.check_photo' , 'ehr.check_photo' , 'Photo' , 701 ] , null ] ,
            'check a schedule'       => [ 'admin' , 'POST'   , '/appointments/201/schedule_check' , self::SCHEDULE , [ 'appointments.schedule_check.run' , 'appointment.check_schedule' , 'Appointment' , 201 ] , null ] ,
            'upload a guideline'     => [ 'admin' , 'POST'   , '/guidelines'                  , self::guidelineForm([ 'title' => 'Zimmermann' ]) , [ 'guidelines.store' , 'guideline.upload' , 'Guideline' , 504 ] , [ 'guidelines' , [ 'id' => 504 , 'clinic_id' => 11 , 'uploader_user_id' => 12 ] ] ] ,
            'read a guideline'       => [ 'admin' , 'POST'   , '/guidelines/503/extract'      , [] , [ 'guidelines.extract' , 'guideline.extract' , 'Guideline' , 503 ] , [ 'guidelines' , [ 'id' => 503 , 'status' => 'extracted' ] ] ] ,
            'download a guideline'   => [ 'admin' , 'GET'    , '/guidelines/501/file'         , [] , [ 'guidelines.file' , 'guideline.view_file' , 'Guideline' , 501 ] , null ] ,
            'ask the guidelines'     => [ 'admin' , 'POST'   , '/guidelines/ask'              , [ 'question' => 'Zimmermann Quelvatrin?' ] , [ 'guidelines.ask.run' , 'guideline.ask' , 'User' , 12 ] , null ] ,
            'delete a guideline'     => [ 'admin' , 'DELETE' , '/guidelines/501'              , [] , [ 'guidelines.destroy' , 'guideline.delete' , 'Guideline' , 501 ] , [ 'guidelines' , [ 'id' => 501 ] , false ] ] ,
            'confirm a passage'      => [ 'admin' , 'PATCH'  , '/guidelines/501/entries/601/confirm' , [ 'review_round' => '1' ] , [ 'guidelines.entries.confirm' , 'guideline_entry.confirm' , 'Guideline passage' , 601 ] , [ 'guideline_reviews' , [ 'guideline_entry_id' => 601 , 'reviewer_user_id' => 12 , 'decision' => 'confirm' ] ] ] ,
            'change a passage'       => [ 'admin' , 'PATCH'  , '/guidelines/501/entries/601/refine' , self::PASSAGE , [ 'guidelines.entries.refine' , 'guideline_entry.refine' , 'Guideline passage' , 601 ] , [ 'guideline_entries' , [ 'id' => 601 , 'refined_text' => 'Rebif for Zimmermann' ] ] ] ,
            'reject a passage'       => [ 'admin' , 'PATCH'  , '/guidelines/501/entries/601/reject' , [ 'review_round' => '1' ] , [ 'guidelines.entries.reject' , 'guideline_entry.reject' , 'Guideline passage' , 601 ] , [ 'guideline_entries' , [ 'id' => 601 , 'status' => 'rejected' ] ] ] ,
            'add a staff member'     => [ 'owner' , 'POST'   , '/users'                       , self::STAFF , [ 'users.store' , 'staff.create' , 'User' , 13 ] , [ 'users' , [ 'id' => 13 , 'email' => 'ali@example.com' ] ] ] ,
            'change a staff member'  => [ 'owner' , 'PUT'    , '/users/update_group'          , self::STAFF_SETTINGS + self::settingsForm() , [ 'users.update.group' , 'staff.update' , 'User' , 12 ] , [ 'users' , [ 'id' => 12 , 'common_drug' => 'Rebif' ] ] ] ,
            'change own settings'    => [ 'admin' , 'PUT'    , '/users/update'                , self::settingsForm() , [ 'users.update' , 'settings.update' , 'User' , 12 ] , [ 'users' , [ 'id' => 12 , 'common_drug' => 'Rebif' ] ] ] ,
            'run an AI example'      => [ 'owner' , 'POST'   , '/ai/inspector/injection'     , [ 'question' => 'Zimmermann Quelvatrin?' ] , [ 'ai.inspector.run' , 'ai.inspect' , 'User' , 11 ] , null ] ,
            'test the AI connection' => [ 'owner' , 'POST'   , '/ai/connection-test'          , [] , [ 'ai.connection_test' , 'ai.connection_test' , 'User' , 11 ] , [ 'users' , [ 'id' => 11 ] ] ] ,
            'change own password'    => [ 'admin' , 'PUT'    , '/users/update_password'       , self::NEW_PASSWORD , [ 'users.update.password' , 'password.change' , 'User' , 12 ] , [ 'users' , [ 'id' => 12 , 'password' => '{old password}' ] , false ] ] ,
        ];
    }

    /**
     * @param string $refusal part of the message, or the name of the field with the error
     * @param array $failing_query the kind of query and the table for which the database reports an error
     */
    #[DataProvider('refusedActions')]
    public function test_an_action_that_changed_nothing_is_not_recorded(string $actor , string $method , string $address , array $fields , string $refusal , array $failing_query = [])
    {
        $failing_query === [] ?: $this->refuse(...$failing_query);

        $this->send($actor , $method , $address , $fields);

        $this->assertStringContainsString($refusal , session('errors') ? implode(' ' , session('errors')->keys()) : (string) session('success_message'));
        $this->assertSame([] , $this->entries());
    }

    public static function refusedActions(): array
    {
        $patient = self::patientForm(self::PATIENT);

        return [
            'patient without a name'                     => [ 'admin' , 'POST'   , '/patients' , [ 'patient_first_name' => '' ] + $patient , 'patient_first_name' ] ,
            'patient, error of the database'             => [ 'admin' , 'POST'   , '/patients' , $patient , 'NOT Successfully Submitted' , [ 'INSERT' , 'patients_general_infos' ] ] ,
            'changed patient, error of the database'     => [ 'admin' , 'PUT'    , '/patients/{patient}' , $patient , 'WAS NOT Updated' , [ 'UPDATE' , 'patients_general_infos' ] ] ,
            'changed patient of another clinic'          => [ 'admin' , 'PUT'    , '/patients/{other patient}' , $patient , 'Does Not Exist' ] ,
            'deleted patient, error of the database'     => [ 'admin' , 'DELETE' , '/patients/{patient}' , [] , 'We have an error to delete' , [ 'UPDATE' , 'patients_general_infos' ] ] ,
            'deleted patient of another clinic'          => [ 'admin' , 'DELETE' , '/patients/{other patient}' , [] , 'Does Not Exist' ] ,
            'appointment without a time'                 => [ 'admin' , 'POST'   , '/appointments' , [ 'appointment_time' => '' ] + self::BOOKING , 'appointment_time' ] ,
            'appointment that was rolled back'           => [ 'admin' , 'POST'   , '/appointments' , self::BOOKING , 'NOT Successfully Submitted' , [ 'UPDATE' , 'patients_general_infos' ] ] ,
            'deleted appointment, error of the database' => [ 'admin' , 'DELETE' , '/appointments/201' , [] , 'WAS NOT Deleted' , [ 'UPDATE' , 'patients_appointments' ] ] ,
            'deleted appointment of another clinic'      => [ 'admin' , 'DELETE' , '/appointments/200' , [] , 'Does Not Exist' ] ,
            'appointment that is already canceled'       => [ 'admin' , 'PATCH'  , '/appointments/202/cancel' , [] , 'Already Canceled' ] ,
            'canceled appointment, error of the database' => [ 'admin' , 'PATCH' , '/appointments/201/cancel' , [] , 'error to cancel' , [ 'UPDATE' , 'patients_appointments' ] ] ,
            'canceled appointment of another clinic'     => [ 'admin' , 'PATCH'  , '/appointments/200/cancel' , [] , 'Does Not Exist' ] ,
            'restored appointment that is not canceled'  => [ 'admin' , 'PATCH'  , '/appointments/201/restore' , [] , 'WAS NOT Restored' ] ,
            'sent appointment that is canceled'          => [ 'admin' , 'POST'   , '/send_patient_to_doctor_room' , [ 'appointment_id' => '202' ] + self::SEND , 'Is Canceled' ] ,
            'sent appointment that was rolled back'      => [ 'admin' , 'POST'   , '/send_patient_to_doctor_room' , self::SEND , 'error to send' , [ 'INSERT' , 'financial_transactions' ] ] ,
            'payment without an amount'                  => [ 'admin' , 'POST'   , '/financial' , [ 'amount_of_payment' => '' ] + self::PAYMENT , 'amount_of_payment' ] ,
            'payment, error of the database'             => [ 'admin' , 'POST'   , '/financial' , self::PAYMENT , 'We Have an Error To Save' , [ 'INSERT' , 'financial_transactions' ] ] ,
            'deleted payment of another clinic'          => [ 'admin' , 'DELETE' , '/financial/300' , [] , 'Does Not Exist' ] ,
            'EHR form of another clinic'                 => [ 'admin' , 'GET'    , '/ehr/create/{other patient}' , [] , 'Does Not Exist' ] ,
            'EHR that was rolled back'                   => [ 'admin' , 'POST'   , '/ehr/{patient}/store' , self::EHR , 'CAN NOT save' , [ 'INSERT' , 'patients_e_h_r_documents' ] ] ,
            'saved EHR of another clinic'                => [ 'admin' , 'GET'    , '/ehr/{other ehr}/{name}' , [] , 'Does Not Exist' ] ,
            'message of another clinic'                  => [ 'admin' , 'POST'   , '/ehr/{other ehr}/send_message' , [ 'channel' => 'sms' ] , 'Does Not Exist' ] ,
            'message by a channel that is not set up'    => [ 'admin' , 'POST'   , '/ehr/{ehr}/send_message' , [ 'channel' => 'bale' ] , 'WAS NOT Sent' ] ,
            'message, error of the database'             => [ 'admin' , 'POST'   , '/ehr/{ehr}/send_message' , [ 'channel' => 'sms' ] , 'WAS NOT Sent' , [ 'UPDATE' , 'users' ] ] ,
            'checked draft of another clinic'            => [ 'admin' , 'POST'   , '/ehr/{other patient}/check_draft' , [ 'keyboard_medications_picker' => 'Rebif' ] , 'Does Not Exist' ] ,
            'checked EHR of another clinic'              => [ 'admin' , 'POST'   , '/ehr/{other ehr}/check_saved' , [] , 'Does Not Exist' ] ,
            'checked schedule of another clinic'         => [ 'admin' , 'POST'   , '/appointments/200/schedule_check' , self::SCHEDULE , 'Does Not Exist' ] ,
            'checked schedule without a question'        => [ 'admin' , 'POST'   , '/appointments/201/schedule_check' , [] , 'relations' ] ,
            'guideline without a title'                  => [ 'admin' , 'POST'   , '/guidelines' , self::guidelineForm([ 'title' => '' ]) , 'title' ] ,
            'guideline, error of the database'           => [ 'admin' , 'POST'   , '/guidelines' , self::guidelineForm() , 'WAS NOT uploaded' , [ 'INSERT' , 'guidelines' ] ] ,
            'question that is empty'                     => [ 'admin' , 'POST'   , '/guidelines/ask' , [ 'question' => ' ' ] , 'question' ] ,
            'read guideline of another clinic'           => [ 'admin' , 'POST'   , '/guidelines/500/extract' , [] , 'does not exist' ] ,
            'read guideline that was rolled back'        => [ 'admin' , 'POST'   , '/guidelines/503/extract' , [] , 'error to read' , [ 'INSERT' , 'guideline_entries' ] ] ,
            'deleted guideline of another clinic'        => [ 'admin' , 'DELETE' , '/guidelines/500' , [] , 'does not exist' ] ,
            'deleted guideline, error of the database'   => [ 'admin' , 'DELETE' , '/guidelines/501' , [] , 'WAS NOT deleted' , [ 'DELETE' , 'guidelines' ] ] ,
            'confirmed passage of another clinic'        => [ 'admin' , 'PATCH'  , '/guidelines/500/entries/600/confirm' , [ 'review_round' => '1' ] , 'does not exist' ] ,
            'confirmed passage with another text'        => [ 'admin' , 'PATCH'  , '/guidelines/501/entries/601/confirm' , [ 'review_round' => '2' ] , 'in the meantime' ] ,
            'changed passage, error of the database'     => [ 'admin' , 'PATCH'  , '/guidelines/501/entries/601/refine' , self::PASSAGE , 'error to save' , [ 'UPDATE' , 'guideline_entries' ] ] ,
            'staff with a used email'                    => [ 'owner' , 'POST'   , '/users' , [ 'email' => 'shirin@example.com' ] + self::STAFF , 'email' ] ,
            'staff, error of the database'               => [ 'owner' , 'POST'   , '/users' , self::STAFF , 'error to add' , [ 'INSERT' , 'users' ] ] ,
            'settings of staff with the name of another' => [ 'owner' , 'PUT'    , '/users/update_group' , [ 'name_of_user' => 'Leila Owner' ] + self::STAFF_SETTINGS + self::settingsForm() , 'error to update' ] ,
            'settings of staff, error of the database'   => [ 'owner' , 'PUT'    , '/users/update_group' , self::STAFF_SETTINGS + self::settingsForm() , 'error to update' , [ 'UPDATE' , 'users' ] ] ,
            'settings without prices'                    => [ 'admin' , 'PUT'    , '/users/update' , [ 'financial_management' => '' ] + self::settingsForm() , 'financial_management' ] ,
            'settings, error of the database'            => [ 'admin' , 'PUT'    , '/users/update' , self::settingsForm() , 'error to update' , [ 'UPDATE' , 'users' ] ] ,
            'wrong current password'                     => [ 'admin' , 'PUT'    , '/users/update_password' , [ 'password' => 'not-the-password' ] + self::NEW_PASSWORD , 'password' ] ,
            'password, error of the database'            => [ 'admin' , 'PUT'    , '/users/update_password' , self::NEW_PASSWORD , 'error to update' , [ 'UPDATE' , 'users' ] ] ,
            'wrong password at sign-in'                  => [ 'guest' , 'POST'   , '/login' , [ 'email' => 'shirin@example.com' , 'password' => 'not-the-password' ] , 'email' ] ,
        ];
    }

    public function test_an_action_above_the_level_is_not_recorded()
    {
        $this->send('admin' , 'POST' , '/users' , self::STAFF)->assertForbidden();

        $this->assertSame([] , $this->entries());
    }

    #[DataProvider('pagesThatAreNotRecorded')]
    public function test_opening_another_page_is_not_recorded(string $address)
    {
        $this->send('owner' , 'GET' , $address)->assertOk();

        $this->assertSame([] , $this->entries());
    }

    public static function pagesThatAreNotRecorded(): array
    {
        return [
            'home'         => [ '/home' ] ,
            'patient'      => [ '/patients/{patient}/edit' ] ,
            'settings'     => [ '/users/edit' ] ,
            'activity log' => [ '/users/activities_logs' ] ,
            'AI status'    => [ '/ai/status' ] ,
            'AI inspector' => [ '/ai/inspector' ] ,
            'schedule'     => [ '/appointments/201/schedule_check' ] ,
            'guidelines'   => [ '/guidelines' ] ,
            'guideline'    => [ '/guidelines/501' ] ,
            'question'     => [ '/guidelines/ask' ] ,
        ];
    }

    public function test_an_ehr_with_a_photo_is_one_entry_and_opening_the_photo_is_none()
    {
        $this->send('admin' , 'POST' , '/ehr/{patient}/store' , self::EHR + [ 'image' => $this->photo() ]);
        $this->assertSame([ [ 'ehr.create' , 402 ] ] , $this->actionsAndIds());

        $photo_id = DB::table('patients_photos')->value('patients_photos_id');
        $this->get('/ehr/photo/'.encryptDecrypt('encrypt' , $photo_id))->assertOk();

        $this->assertCount(1 , $this->entries());
    }

    public function test_an_ehr_that_was_rolled_back_after_it_was_saved_is_not_recorded()
    {
        // The document is saved first, then the photo fails
        $this->refuse('INSERT' , 'patients_photos');

        $this->send('admin' , 'POST' , '/ehr/{patient}/store' , self::EHR + [ 'image' => $this->photo() ]);

        $this->assertStringContainsString('CAN NOT save' , session('success_message'));
        $this->assertDatabaseMissing('patients_e_h_r_documents' , [ 'EHR_document_id' => 402 ]);
        $this->assertSame([] , $this->entries());
    }

    public function test_an_ehr_that_was_saved_without_its_photo_is_recorded()
    {
        // A file is in the place of the folder of the clinic
        Storage::disk('ehr_photos')->put('11' , '');

        $this->send('admin' , 'POST' , '/ehr/{patient}/store' , self::EHR + [ 'image' => $this->photo() ]);

        $this->assertStringContainsString('Photo of patient DID NOT save' , session('success_message'));
        $this->assertDatabaseHas('patients_e_h_r_documents' , [ 'EHR_document_id' => 402 ]);
        $this->assertSame([ [ 'ehr.create' , 402 ] ] , $this->actionsAndIds());
    }

    /**
     * An error inside the transaction could take the change of the clinic with it, for example a deadlock on MySQL.
     */
    #[DataProvider('actionsWithATransaction')]
    public function test_the_entry_is_saved_after_the_transaction_of_the_action(string $address , array $fields)
    {
        $level_before = DB::transactionLevel();
        $level        = null;
        ActivityLog::creating(function () use (&$level) { $level = DB::transactionLevel(); });

        $this->send('admin' , 'POST' , $address , $fields);

        $this->assertCount(1 , $this->entries());
        $this->assertSame($level_before , $level);
    }

    public static function actionsWithATransaction(): array
    {
        return [
            'appointment' => [ '/appointments' , self::BOOKING ] ,
            'send'        => [ '/send_patient_to_doctor_room' , self::SEND ] ,
            'EHR'         => [ '/ehr/{patient}/store' , self::EHR ] ,
        ];
    }

    #[DataProvider('forgedIds')]
    public function test_the_deleted_record_is_the_recorded_one_even_when_the_form_names_another(string $address , string $field , string $forged_id , string $table , string $key , int $deleted_id)
    {
        $this->send('admin' , 'DELETE' , $address , [ $field => $forged_id ]);

        $this->assertSame([ $deleted_id ] , DB::table($table)->whereNotNull('deleted_at')->pluck($key)->all());
        $this->assertSame([ $deleted_id ] , array_column($this->entries() , 'entity_id'));
    }

    public static function forgedIds(): array
    {
        return [
            'appointment' => [ '/appointments/201' , 'appointment_id' , '202' , 'patients_appointments' , 'appointment_id' , 201 ] ,
            'payment'     => [ '/financial/301' , 'financial_id' , '300' , 'financial_transactions' , 'financial_transaction_id' , 301 ] ,
        ];
    }

    public function test_signing_in_is_recorded()
    {
        $this->send('guest' , 'POST' , '/login' , [ 'email' => 'shirin@example.com' , 'password' => self::PASSWORD ])->assertRedirect('/home');

        $this->assertAuthenticatedAs($this->admin);
        $this->assertSame([ [ 'user.sign_in' , 12 ] ] , $this->actionsAndIds());
        $this->assertSame([ 11 , 12 , 'POST' , 'User' ] , array_values(array_intersect_key($this->entries()[0] , array_flip([ 'clinic_id' , 'actor_user_id' , 'entity_type' , 'method' ]))));
    }

    public function test_signing_in_works_without_the_table()
    {
        // The new version is on the server, but the migration did not run yet
        Schema::drop('activity_logs');

        $this->send('guest' , 'POST' , '/login' , [ 'email' => 'shirin@example.com' , 'password' => self::PASSWORD ])->assertRedirect('/home');

        $this->assertAuthenticatedAs($this->admin);
        $this->assertCount(1 , $this->errors);
    }

    public function test_a_new_clinic_starts_with_the_sign_in_of_its_owner()
    {
        $this->send('guest' , 'POST' , '/register' , [ 'name' => 'Jean Sibelius' , 'dob' => '1990-01-01' , 'gender' => 'male' , 'phone' => '09121112233' , 'email' => 'jean@example.com' , 'password' => self::PASSWORD , 'password_confirmation' => self::PASSWORD ])->assertRedirect('/home');

        $this->assertSame([ [ 'user.sign_in' , 13 ] ] , $this->actionsAndIds());
        $this->assertSame([ 13 ] , array_column($this->entries() , 'clinic_id'));
    }

    public function test_a_password_that_is_reset_by_email_is_recorded_with_the_sign_in()
    {
        $reset = [ 'token' => Password::createToken($this->admin) , 'email' => 'shirin@example.com' , 'password' => 'another-password' , 'password_confirmation' => 'another-password' ];

        $this->send('guest' , 'POST' , '/password/reset' , [ 'token' => 'wrong' ] + $reset);
        $this->assertSame([] , $this->entries());

        $this->send('guest' , 'POST' , '/password/reset' , $reset)->assertRedirect('/home');
        $this->assertSame([ [ 'password.change' , 12 ] , [ 'user.sign_in' , 12 ] ] , $this->actionsAndIds());
        $this->assertSame([ 11 , 11 ] , array_column($this->entries() , 'clinic_id'));
    }

    public function test_only_actions_of_the_list_can_be_recorded()
    {
        $this->actingAs($this->admin);

        ActivityLog::record('Wolfgang Zimmermann' , 101);

        $this->assertSame([] , $this->entries());
        $this->assertCount(1 , $this->errors);
        $this->assertNoPersonalData(json_encode($this->errors[0]->context));
    }

    public function test_the_table_has_no_column_for_text_of_a_patient()
    {
        $this->assertSame([ 'id' , 'clinic_id' , 'actor_user_id' , 'action' , 'route_name' , 'method' , 'entity_type' , 'entity_id' , 'created_at' ] , Schema::getColumnListing('activity_logs'));
        $this->assertContains([ 'clinic_id' , 'id' ] , array_column(Schema::getIndexes('activity_logs') , 'columns'));
    }

    /**
     * One patient, two appointments (the second is canceled), one payment and one EHR document.
     */
    private function createClinic(array $owner , int $patient_id): User
    {
        $clinic_owner = $this->createClinicOwner($owner);
        $patient      = $this->createPatientOf($clinic_owner , [ 'patient_id' => $patient_id , 'patient_mobile_number' => '09350000'.$patient_id ] + self::PATIENT);
        $this->createAppointmentOf($patient , [ 'appointment_id' => $patient_id + 100 ]);
        if( $patient_id === 101 )
        {
            $this->createAppointmentOf($patient , [ 'appointment_id' => 202 , 'appointment_canceling_status' => 't' ]);
        }
        financial_transaction::forceCreate([
            'financial_transaction_id'                    => $patient_id + 200 ,
            'financial_dr_related_id'                     => $clinic_owner->id ,
            'financial_patient_related_id'                => $patient_id ,
            'financial_transaction_type'                  => '+' ,
            'financial_transaction_date'                  => '2026-12-26' ,
            'financial_transaction_time'                  => '10:00' ,
            'financial_transaction_title'                 => 'Visit' ,
            'financial_transaction_amount'                => 5000 ,
            'financial_transaction_child_dr_related_name' => 'Dr Keller' ,
        ]);
        PatientsEHRDocument::forceCreate([
            'EHR_document_id'                         => $patient_id + 300 ,
            'EHR_document_patient_related_id'         => $patient_id ,
            'EHR_document_dr_related_id'              => $clinic_owner->id ,
            'EHR_document_related_clinic_doctor_name' => 'Dr Keller' ,
            'EHR_document_prescribed_next_appointment' => 'Two weeks,' ,
        ]);

        $guideline = $this->createGuidelineOf($clinic_owner , [ 'id' => $patient_id + 400 , 'title' => 'Zimmermann' ]);
        $this->createEntryOf($guideline , [ 'id' => $patient_id + 500 ]);
        $this->createEntryOf($guideline , [ 'id' => $patient_id + 600 , 'status' => 'confirmed' , 'trust_level' => 1 ]);

        return $clinic_owner;
    }

    private static function settingsForm(): array
    {
        $empty_fields = array_merge([ 'clinic_doctors_name' , 'common_hypersensitivity' , 'common_diet' , 'common_return_date' , 'gap_time_between_appointments' , 'phone_number' , 'college_branch' , 'contact_address' , 'money_console_status' ] , array_map(function ($position) { return 'cms_menu_title_'.$position; } , array_diff(range(0 , 28) , [ 6 ])));

        return [ '_method' => 'put' , 'common_drug' => 'Rebif' , 'financial_management' => 'Visit: 5000' ] + array_fill_keys($empty_fields , '');
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('Zimmermann.png' , base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    }

    private function send(string $actor , string $method , string $address , array $fields = []): TestResponse
    {
        $actor === 'guest' ?: $this->actingAs($actor === 'owner' ? $this->clinic_owner : $this->admin);
        $values = [
            '{patient}'       => encryptDecrypt('encrypt' , 101) ,
            '{other patient}' => encryptDecrypt('encrypt' , 100) ,
            '{ehr}'           => encryptDecrypt('encrypt' , 401) ,
            '{other ehr}'     => encryptDecrypt('encrypt' , 400) ,
            '{name}'          => encryptDecrypt('encrypt' , 'Wolfgang Zimmermann') ,
            '{admin}'         => encryptDecrypt('encrypt' , 12) ,
        ];
        if( str_contains($address , '{photo}') )
        {
            $photo = patients_photo::forceCreate([ 'patients_photos_id' => 701 , 'patients_photos_file_name' => 'Zimmermann.jpg' , 'patients_photos_file_description' => 'Laser' , 'patients_photos_patient_related_id' => 101 , 'patients_photos_dr_related_id' => 11 ]);
            Storage::disk('ehr_photos')->put($photo->pathOfFile() , file_get_contents(self::inventedPhoto('spot.jpg')));
            $values['{photo}'] = encryptDecrypt('encrypt' , 701);
        }
        array_walk_recursive($fields , function (&$field) use ($values) { $field = is_string($field) ? strtr($field , $values) : $field; });

        return $this->from('/home')->call($method , strtr($address , $values) , $fields);
    }

    /**
     * From now on the database reports an error for these queries.
     */
    private function refuse(string $kind_of_query , string $table): void
    {
        DB::unprepared("CREATE TRIGGER refuse_queries BEFORE $kind_of_query ON $table BEGIN SELECT RAISE(ABORT, 'refused'); END");
    }

    private function assertActionSucceeded(?array $saved_row): void
    {
        $this->assertNull(session('errors'));
        if( $saved_row === null )
        {
            // The page is shown. A refusal would redirect with a message
            $this->assertNull(session('success_message'));
            return;
        }
        [$table , $values , $exists] = $saved_row + [ 2 => true ];
        $values = str_replace('{old password}' , $this->admin->password , $values);
        // str_replace() makes texts of NULL
        $values = array_key_exists('deleted_at' , $values) ? [ 'deleted_at' => null ] + $values : $values;
        $exists ? $this->assertDatabaseHas($table , $values) : $this->assertDatabaseMissing($table , $values);
    }

    private function assertNoPersonalData(string $text): void
    {
        $this->assertNotSame('' , $text);
        foreach ( self::PERSONAL_DATA as $personal_data )
        {
            $this->assertStringNotContainsStringIgnoringCase($personal_data , $text);
        }
        $this->assertStringNotContainsString(encryptDecrypt('encrypt' , 'Wolfgang Zimmermann') , $text);
    }

    private function entries(): array
    {
        return DB::table('activity_logs')->orderBy('id')->get()->map(function ($entry) { return (array) $entry; })->all();
    }

    private function actionsAndIds(): array
    {
        return array_map(function ($entry) { return [ $entry['action'] , $entry['entity_id'] ]; } , $this->entries());
    }
}
