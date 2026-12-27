<?php
namespace Tests\Feature;

use App\Models\financial_transaction;
use App\Models\patients_general_info;
use App\Responses\HtmlResponses\HtmlResponses;
use App\Responses\JsonResponses\JsonResponses;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FailedSaveTest extends TestCase
{
    /** @var patients_general_info */
    private $patient ;

    public function setUp(): void
    {
        parent::setUp();

        $clinic_owner  = $this->createClinicOwner();
        $this->patient = $this->createPatientOf($clinic_owner , [ 'patient_last_appointment_date' => '2026-01-01' , 'patient_more_description' => 'Original description' ]);
        $this->actingAs($clinic_owner);
    }

    #[DataProvider('clients')]
    public function test_a_failed_booking_leaves_nothing_behind(array $client)
    {
        // The appointment is saved first, then the change of the patient fails
        DB::unprepared("CREATE TRIGGER refuse_changes BEFORE UPDATE ON patients_general_infos BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $response = $this->post(route('appointments.store') , $client + [
            'choose_time_for_this_patient_id'   => encryptDecrypt('encrypt' , $this->patient->patient_id) ,
            'choose_time_for_this_date'         => '2027-01-15' ,
            'appointment_time'                  => '10:30' ,
            'appointment_child_dr_related_name' => '' ,
            'appointment_service_type'          => '' ,
        ]);

        $this->assertDatabaseCount('patients_appointments' , 0);
        $this->assertSame('2026-01-01' , $this->patient->fresh()->patient_last_appointment_date);
        $this->assertFailedWithoutDetails($response , $client);
    }

    #[DataProvider('clients')]
    public function test_a_failed_ehr_save_leaves_nothing_behind(array $client)
    {
        // The information of the patient is changed first, then the EHR document fails
        DB::unprepared("CREATE TRIGGER refuse_documents BEFORE INSERT ON patients_e_h_r_documents BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $encrypted_patient_id = encryptDecrypt('encrypt' , $this->patient->patient_id);

        $response = $this->post(route('ehr.store' , $encrypted_patient_id) , $client + [
            'encrypted_patient_id'                    => $encrypted_patient_id ,
            'encrypted_patient_name'                  => encryptDecrypt('encrypt' , 'Mary Smith') ,
            'patient_more_description'                => 'Changed description' ,
            'typed_keyboard_savabegh'                 => '' ,
            'patient_surgery_history'                 => '' ,
            'patient_disease_background'              => '' ,
            'patient_medication_history'              => '' ,
            'patient_allergies_history'               => '' ,
            'keyboard_medications_picker'             => '' ,
            'keyboard_common_diet'                    => '' ,
            'keyboard_common_return_date'             => '' ,
            'EHR_document_related_appointment_id'     => '' ,
            'EHR_document_related_clinic_doctor_name' => '' ,
        ]);

        $this->assertDatabaseCount('patients_e_h_r_documents' , 0);
        $this->assertSame('Original description' , $this->patient->fresh()->patient_more_description);
        $this->assertFailedWithoutDetails($response , $client);
    }

    public static function clients(): array
    {
        return [
            'html' => [ [] ] ,
            'json' => [ [ 'client' => 'json' ] ] ,
        ];
    }

    /**
     * The user reads the same message either way, but the log file has to call it a failure.
     */
    #[DataProvider('failures')]
    public function test_a_failure_is_not_logged_as_a_success(string $method , string $address , array $fields , ?string $trigger , string $page , string $message , array $client)
    {
        $trigger === null ?: DB::unprepared($trigger);
        // A model that refuses to be saved, without an error of the database
        financial_transaction::creating(function () { return false; });
        $logged = [];
        Log::listen(function ($entry) use (&$logged) { $logged[] = $entry->message; });

        $response = $this->from('/financial/create')->call($method , str_replace('{patient}' , encryptDecrypt('encrypt' , $this->patient->patient_id) , $address) , $client + $fields);

        $this->assertSame([ 'Failed Action' ] , $logged);
        if( $client === [] || $page === '/financial/create' )
        {
            $response->assertRedirect(str_replace('{patient}' , encryptDecrypt('encrypt' , $this->patient->patient_id) , $page))->assertSessionHas('success_message' , $message);
        }
        else
        {
            $response->assertOk()->assertExactJson([ 'Message' => $message ]);
        }
    }

    public static function failures(): array
    {
        $payment  = [ 'financial_transaction_type' => '+' , 'financial_transaction_date' => '2027-01-15' , 'financial_transaction_time' => '10:30' , 'title_of_payment' => 'Visit' , 'amount_of_payment' => '5000' , 'medical_document_number' => '' , 'financial_transaction_child_dr_related_name' => '' ];
        $failures = [
            'patient, nothing was changed'   => [ 'PUT'    , '/patients/{patient}' , self::patientForm() , "CREATE TRIGGER skip_changes BEFORE UPDATE ON patients_general_infos BEGIN SELECT RAISE(IGNORE); END" , '/patients/{patient}/edit' , "Mary Smith's Information WAS NOT Updated" ] ,
            'patient, error of the database' => [ 'PUT'    , '/patients/{patient}' , self::patientForm() , "CREATE TRIGGER refuse_changes BEFORE UPDATE ON patients_general_infos BEGIN SELECT RAISE(ABORT, 'refused'); END" , '/patients/{patient}/edit' , "Mary Smith's Information WAS NOT Updated" ] ,
            'payment that does not exist'    => [ 'DELETE' , '/financial/999999'   , [] , null , '/home' , 'The selected financial transaction that you want to destroy Does Not Exist!' ] ,
            'payment that was not saved'     => [ 'POST'   , '/financial'          , $payment , null , '/financial/create' , 'We Have an Error To Save This New Financial Transaction' ] ,
        ];

        $cases = [];
        foreach ( $failures as $name => $failure )
        {
            foreach ( self::clients() as $client => $fields )
            {
                $cases[$name.', '.$client] = array_merge($failure , $fields);
            }
        }

        return $cases;
    }

    /**
     * The transaction middleware rolls back only when the response carries the exception.
     */
    #[DataProvider('responsesOfClients')]
    public function test_every_failed_response_carries_its_exception(string $responses_of_client , string $route_name)
    {
        $exception = new Exception('SQL text');

        $response = $responses_of_client::failedWithException($route_name , '' , 'It was not saved' , $exception);

        $this->assertSame($exception , $response->exception);
        $this->assertStringNotContainsString('SQL text' , $response->getContent());
    }

    public static function responsesOfClients(): array
    {
        return [
            'html, named page'    => [ HtmlResponses::class , 'home' ] ,
            'html, previous page' => [ HtmlResponses::class , 'back_to_previous_page' ] ,
            'json, named page'    => [ JsonResponses::class , 'home' ] ,
            'json, previous page' => [ JsonResponses::class , 'back_to_previous_page' ] ,
        ];
    }

    private function assertFailedWithoutDetails(TestResponse $response , array $client): void
    {
        if( $client === [] )
        {
            $response->assertRedirect();
            $this->assertStringContainsStringIgnoringCase('not' , session('success_message'));
        }
        else
        {
            $response->assertStatus(500);
            $this->assertSame([ 'Message' ] , array_keys($response->json()));
        }

        foreach ( [ 'refused' , 'SQLSTATE' , 'insert into' , 'errorInfo' , 'Exception' ] as $detail )
        {
            $this->assertStringNotContainsStringIgnoringCase($detail , $response->getContent().session('success_message'));
        }
    }
}
