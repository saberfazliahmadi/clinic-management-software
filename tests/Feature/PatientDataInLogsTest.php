<?php
namespace Tests\Feature;

use App\Models\User;
use AppEHR\Models\PatientsEHRDocument;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Monolog\Handler\StreamHandler;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class PatientDataInLogsTest extends TestCase
{
    private const FIRST_NAME    = 'Wolfgang' ;
    private const LAST_NAME     = 'Zimmermann' ;
    private const MOBILE_NUMBER = '09359998877' ;
    private const ADDRESS       = 'Lindenstrasse 12' ;

    private $log_stream ;
    /** @var User */
    private $clinic_owner ;

    public function setUp(): void
    {
        parent::setUp();

        // Same line format as storage/logs/laravel.log, kept in memory
        $this->log_stream = fopen('php://memory' , 'w+b');
        config([
            'logging.default'                  => 'patient_data_test' ,
            'logging.channels.patient_data_test' => [ 'driver' => 'monolog' , 'handler' => StreamHandler::class , 'with' => [ 'stream' => $this->log_stream ] ] ,
        ]);

        $this->clinic_owner = $this->createClinicOwner([ 'name' => 'Owner Realname' ]);
        $this->actingAs($this->clinic_owner);
    }

    #[DataProvider('clients')]
    public function test_saving_a_patient_logs_who_did_what_without_patient_data(array $client)
    {
        $this->post(route('patients.store') , $this->patientFormWithPersonalData() + $client);

        $this->assertDatabaseHas('patients_general_infos' , [ 'patient_mobile_number' => self::MOBILE_NUMBER ]);
        $this->assertLogHasNoPersonalData();
        $this->assertStringContainsString('"User Id":'.$this->clinic_owner->id , $this->log());
        $this->assertStringContainsString('"Route Name":"patients.store"' , $this->log());
    }

    #[DataProvider('clients')]
    public function test_opening_a_patient_logs_the_patient_id_without_patient_data(array $client)
    {
        $patient = $this->createPatientOf($this->clinic_owner , [ 'patient_id' => 987654 ] + $this->patientFormWithPersonalData());

        $this->get(route('patients.edit' , [ encryptDecrypt('encrypt' , $patient->patient_id) ] + $client))->assertOk()->assertSee(self::MOBILE_NUMBER);

        $this->assertLogHasNoPersonalData();
        $this->assertStringContainsString('"patient_id":987654' , $this->log());
    }

    #[DataProvider('searches')]
    public function test_searching_logs_neither_the_search_text_nor_the_result(bool $patient_exists , array $client)
    {
        if( $patient_exists )
        {
            $this->createPatientOf($this->clinic_owner , $this->patientFormWithPersonalData());
        }

        $this->get(route('patients.show' , [ 'search_text' => self::LAST_NAME ] + $client));

        $this->assertLogHasNoPersonalData();
        $this->assertStringContainsString('"Route Name":"patients.show"' , $this->log());
    }

    public static function searches(): array
    {
        return [
            'found, html'     => [ true  , [] ] ,
            'found, json'     => [ true  , [ 'client' => 'json' ] ] ,
            'not found, html' => [ false , [] ] ,
            'not found, json' => [ false , [ 'client' => 'json' ] ] ,
        ];
    }

    #[DataProvider('clients')]
    public function test_a_database_error_is_logged_without_the_sql_values(array $client)
    {
        // A real failing insert: the message of its exception holds the SQL with every value in it
        DB::unprepared("CREATE TRIGGER refuse_patients BEFORE INSERT ON patients_general_infos BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $this->post(route('patients.store') , $this->patientFormWithPersonalData() + $client);

        $this->assertDatabaseCount('patients_general_infos' , 0);
        $this->assertLogHasNoPersonalData();
        $this->assertStringContainsString('QueryException' , $this->log());
        $this->assertStringContainsString('patients_general_info.php' , $this->log());
    }

    public static function clients(): array
    {
        return [
            'html' => [ [] ] ,
            'json' => [ [ 'client' => 'json' ] ] ,
        ];
    }

    public function test_an_exception_nobody_catches_is_logged_without_its_message()
    {
        $exception = new QueryException('sqlite' , 'select * from patients where mobile = ?' , [ self::MOBILE_NUMBER ] , new PDOException('Duplicate entry '.self::LAST_NAME));

        $this->app->make(ExceptionHandler::class)->report($exception);

        $this->assertLogHasNoPersonalData();
        $this->assertStringContainsString('QueryException' , $this->log());
        $this->assertStringContainsString(basename(__FILE__) , $this->log());
    }

    public function test_the_encrypted_patient_name_in_the_ehr_address_is_not_logged()
    {
        // The key comes from the clinic id only, so anyone who reads the log could decrypt the name
        $encrypted_patient_name = encryptDecrypt('encrypt' , self::FIRST_NAME.' '.self::LAST_NAME);

        $this->get(route('ehr.show' , [ encryptDecrypt('encrypt' , 987654) , $encrypted_patient_name ]))->assertRedirect(route('home'));

        $this->assertStringContainsString('"Route Name":"ehr.show"' , $this->log());
        $this->assertStringNotContainsString($encrypted_patient_name , $this->log());
    }

    /**
     * The keys of the providers are a part of the address of their requests, and an error of the connection names this address.
     */
    #[DataProvider('messages')]
    public function test_a_message_to_a_patient_is_logged_without_address_text_and_key(string $channel , string $answer , array $client)
    {
        config([ 'mail.from.address' => 'clinic@clinic.test' , 'services.kavenegar.api_key' => 'sms-key-55555' , 'services.bale.bot_token' => '77777:bale-token' ]);
        $this->clinic_owner->update([ 'college_branch' => 'Clinic Realname' ]);
        $patient      = $this->createPatientOf($this->clinic_owner , [ 'patient_email_address' => 'wolfgang@mail.test' , 'patient_from_external_platform_id' => 123456789 ] + $this->patientFormWithPersonalData());
        $ehr_document = PatientsEHRDocument::forceCreate([
            'EHR_document_id'                          => 987654 ,
            'EHR_document_patient_related_id'          => $patient->patient_id ,
            'EHR_document_dr_related_id'               => $this->clinic_owner->id ,
            'EHR_document_prescribed_common_drug'      => encryptDecrypt('encrypt' , 'Rebif,') ,
            'EHR_document_prescribed_next_appointment' => 'After the blood test,' ,
        ]);
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($answer)
        {
            return [
                'accepted'  => Http::response([ 'return' => [ 'status' => 200 , 'message' => 'OK' ] , 'ok' => true , 'entries' => [ [ 'receptor' => self::MOBILE_NUMBER , 'message' => 'Rebif' ] ] ]) ,
                'refused'   => Http::response([ 'return' => [ 'status' => 411 , 'message' => self::MOBILE_NUMBER ] , 'ok' => false , 'description' => self::MOBILE_NUMBER ] , 400) ,
                'no answer' => Http::failedConnection('cURL error 28: Operation timed out for '.$request->url().' '.self::MOBILE_NUMBER) ,
            ][$answer];
        });
        if( $channel === 'email' && $answer !== 'accepted' )
        {
            Mail::shouldReceive('to')->once()->andThrow(new TransportException('550 wolfgang@mail.test: '.$answer));
        }

        $this->post(route('ehr.send_message' , encryptDecrypt('encrypt' , $ehr_document->EHR_document_id)) , [ 'channel' => $channel , 'include_medications' => '1' ] + $client);

        $this->assertSame($answer === 'accepted' ? 1 : 0 , DB::table('activity_logs')->where('action' , 'ehr.send_message')->count());
        $this->assertLogHasNoPersonalData();
        foreach ( [ 'wolfgang@mail.test' , '123456789' , 'Rebif' , 'blood test' , 'sms-key-55555' , 'bale-token' , '77777' , 'https:' ] as $private_text )
        {
            $this->assertStringNotContainsString($private_text , $this->log());
        }
        $this->assertStringContainsString('"Route Name":"ehr.send_message"' , $this->log());
        $this->assertStringContainsString('"ehr_id":987654' , $this->log());
        $answer === 'accepted' ?: $this->assertStringContainsString('"Exception":"' , $this->log());
        // The number of the error helps to find the reason
        $answer !== 'refused' || $channel === 'email' ?: $this->assertStringContainsString($channel === 'sms' ? '"Code":411' : '"Code":400' , $this->log());
    }

    public static function messages(): array
    {
        $messages = [];
        foreach ( [ 'email' , 'sms' , 'bale' ] as $channel )
        {
            foreach ( [ 'accepted' , 'refused' , 'no answer' ] as $answer )
            {
                foreach ( self::clients() as $client => $fields )
                {
                    $messages[$channel.', '.$answer.', '.$client] = [ $channel , $answer , $fields[0] ];
                }
            }
        }

        return $messages;
    }

    public function test_the_activity_log_shows_nothing_of_the_log_file()
    {
        $storage_path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('storage-' , true) ;
        File::makeDirectory($storage_path.'/logs' , 0755 , true);
        File::put($storage_path.'/logs/laravel.log' , 'Record of '.self::LAST_NAME);
        $this->app->useStoragePath($storage_path);

        try
        {
            $this->post(route('patients.store') , $this->patientFormWithPersonalData());
            // Shows the message about the new patient, so that it is not on the next page
            $this->get(route('home'));
            $html_response = $this->get('/users/activities_logs');
            $json_response = $this->get('/users/activities_logs?client=json');
        }
        finally
        {
            File::deleteDirectory($storage_path);
        }

        // laravel.log belongs to the whole server, the page has only the entry of this clinic
        $html_response->assertOk()->assertSee('Added a patient');
        $json_response->assertOk()->assertSee('patient.create');
        foreach ( [ 'Record of' , self::FIRST_NAME , self::LAST_NAME , self::MOBILE_NUMBER , self::ADDRESS , 'laravel.log' ] as $private_text )
        {
            $html_response->assertDontSee($private_text);
            $json_response->assertDontSee($private_text);
        }
    }

    private function patientFormWithPersonalData(): array
    {
        return $this->patientForm([
            'patient_first_name'    => self::FIRST_NAME ,
            'patient_last_name'     => self::LAST_NAME ,
            'patient_mobile_number' => self::MOBILE_NUMBER ,
            'patient_address'       => self::ADDRESS ,
        ]);
    }

    private function assertLogHasNoPersonalData(): void
    {
        $this->assertNotSame('' , $this->log());
        foreach ( [ self::FIRST_NAME , self::LAST_NAME , self::MOBILE_NUMBER , self::ADDRESS , 'Realname' ] as $personal_data )
        {
            $this->assertStringNotContainsString($personal_data , $this->log());
        }
    }

    private function log(): string
    {
        return stream_get_contents($this->log_stream , -1 , 0);
    }
}
