<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\AI\AiNotice;
use App\Services\AI\Http\AiClient;
use AppEHR\Models\PatientsEHRDocument;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\FakesAiService;
use Tests\SubmitsPageForms;
use Tests\TestCase;

/**
 * The connection to the AI service. Nothing here may stop the work of a clinic, and only invented texts are sent.
 */
class AiServiceTest extends TestCase
{
    use SubmitsPageForms;
    use FakesAiService;

    private const STATUS = '/ai/status' ;
    private const TEST   = '/ai/connection-test' ;

    /** @var User */
    private $clinic_owner ;
    /** @var string */
    private $working_directory ;
    /** @var array */
    private $log = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->working_directory = getcwd();
        chdir(public_path());
        // The time of a request is compared with the time of the test
        $this->freezeSecond();
        Http::preventStrayRequests();
        $this->clinic_owner = $this->createClinicOwner([ 'id' => 11 , 'name' => 'Leila Owner' ]);
        $this->actingAs($this->clinic_owner);
        Event::listen(MessageLogged::class , function (MessageLogged $log)
        {
            $this->log[] = [ $log->message ] + [ 'context' => $log->context ];
        });
    }

    public function tearDown(): void
    {
        chdir($this->working_directory);

        parent::tearDown();
    }

    public static function accountsWithoutAccess(): array
    {
        return [
            'user'                           => [ '1' ] ,
            'admin'                          => [ '2' ] ,
            // Such an account can exist, but the id of its clinic is not its own
            'staff with the level of owners' => [ '3' ] ,
        ];
    }

    #[DataProvider('accountsWithoutAccess')]
    public function test_only_the_owner_of_the_clinic_can_use_the_page(string $level): void
    {
        $this->turnAiOn();
        $this->fakeAiService();
        $this->actingAs($this->createStaffOf($this->clinic_owner , $level));

        $this->get(self::STATUS)->assertForbidden();
        $this->post(self::TEST)->assertForbidden();

        $this->get('/home')->assertOk()->assertDontSee(self::STATUS);
        $this->assertSame([] , $this->ai_requests);
        $this->assertDatabaseCount('activity_logs' , 0);
    }

    public function test_a_guest_has_to_sign_in(): void
    {
        $this->turnAiOn();
        $this->fakeAiService();
        auth()->logout();

        $this->get(self::STATUS)->assertRedirect(route('login'));
        $this->post(self::TEST)->assertRedirect(route('login'));

        $this->assertSame([] , $this->ai_requests);
    }

    public function test_the_page_shows_the_state_of_the_service(): void
    {
        $this->turnAiOn();
        $this->fakeAiService();

        // A clinic id of the browser is ignored
        $response = $this->get(self::STATUS.'?clinic_id=99');

        $response->assertOk()->assertSee('The AI service is ready')->assertSee('Offline')->assertSee('0.1.0')->assertDontSee(self::AI_SECRET);
        $this->assertCount(1 , $this->ai_requests);
        $this->assertSame('http://127.0.0.1:8100/v1/status' , $this->ai_requests[0]->url());
        $this->assertRequestIsSigned($this->ai_requests[0] , 11);
    }

    public static function modes(): array
    {
        return [
            'local model'      => [ [ 'name' => 'openai_compatible' , 'mode' => 'local' , 'model' => 'gemma:2b' ] , [ 'The AI service is ready' , 'gemma:2b' , 'on a server of the private network' ] ] ,
            'remote model'     => [ [ 'name' => 'openai_compatible' , 'mode' => 'remote' , 'model' => 'big' ] , [ 'The AI service is ready' , 'big' , 'on a server outside of the private network' ] ] ,
            'model is missing' => [ [ 'name' => 'openai_compatible' , 'mode' => 'local' , 'model' => 'gemma:2b' , 'ready' => false , 'problem' => 'model_not_found' ] , [ 'its language model can not be used' ] ] ,
        ];
    }

    public static function switchesOfTheClinicalChecks(): array
    {
        return [
            'on'  => [ true , 'are sent to the AI service, without the known personal data' , 'no data of your patients is sent' ] ,
            'on, for appointments' => [ true , 'The schedule check sends only clock times, lengths and the numbers of the steps' , 'are turned off' ] ,
            'on, for photos' => [ true , 'A photo of a patient is sent without any change when somebody presses its button' , 'are turned off' ] ,
            'off' => [ false , 'no data of your patients is sent' , 'are sent to the AI service' ] ,
            'off, for appointments' => [ false , 'The medication check, the schedule check, the guidelines and the photo check are turned off on this server' , 'The schedule check sends' ] ,
        ];
    }

    #[DataProvider('switchesOfTheClinicalChecks')]
    public function test_the_page_says_if_data_of_patients_is_sent(bool $is_on , string $text , string $wrong_text): void
    {
        $this->turnAiOn([ 'clinical_checks' => $is_on ]);
        $this->fakeAiService();

        $this->get(self::STATUS)->assertOk()->assertSee($text)->assertDontSee($wrong_text);
    }

    #[DataProvider('modes')]
    public function test_the_page_says_where_the_model_runs(array $provider , array $texts): void
    {
        $this->turnAiOn();
        $this->fakeAiService(function (Request $request) use ($provider)
        {
            return $this->signedAnswer($request , $this->contentOfAnswer($request , [ 'provider' => $provider ]));
        });

        $response = $this->get(self::STATUS)->assertOk();

        foreach ( $texts as $text )
        {
            $response->assertSee($text);
        }
    }

    public function test_the_page_escapes_what_the_service_says(): void
    {
        $this->turnAiOn();
        $this->fakeAiService(function (Request $request)
        {
            return $this->signedAnswer($request , $this->contentOfAnswer($request , [ 'service_version' => '<script>1</script>' , 'provider' => [ 'model' => '<img src=x>' ] ]));
        });

        $this->get(self::STATUS)->assertOk()->assertDontSee('<script>1' , false)->assertDontSee('<img src=x>' , false)->assertSee('<img src=x>');
    }

    public static function settingsWithoutService(): array
    {
        return [
            'turned off'         => [ [ 'enabled' => false ] , 'turned off' ] ,
            'no secret'          => [ [ 'secret' => '' ] , 'settings are not complete' ] ,
            'unsafe address'     => [ [ 'url' => 'http://ai.example.com' ] , 'settings are not complete' ] ,
            'malformed key name' => [ [ 'key_id' => "k1\r\nX: 1" ] , 'settings are not complete' ] ,
        ];
    }

    #[DataProvider('settingsWithoutService')]
    public function test_without_complete_settings_no_request_is_sent(array $settings , string $text): void
    {
        $this->turnAiOn($settings);
        $this->fakeAiService();

        $this->get(self::STATUS)->assertOk()->assertSee($text)->assertSee(AiNotice::TEXT);
        $this->followingRedirects()->post(self::TEST)->assertOk()->assertSee($text);

        $this->assertSame([] , $this->ai_requests);
        $this->assertDatabaseCount('activity_logs' , 0);
    }

    public function test_the_default_of_the_application_is_off(): void
    {
        $settings = config('services.ai');

        $this->assertFalse($settings['enabled']);
        $this->assertEmpty($settings['secret']);
        $example = file_get_contents(base_path('.env.example'));
        // Git changes the line breaks on Windows
        $this->assertMatchesRegularExpression('/^AI_ENABLED=false\r?$/m' , $example);
        $this->assertMatchesRegularExpression('/^AI_SERVICE_SECRET=\r?$/m' , $example);
    }

    public function test_the_page_says_that_it_is_no_medical_device(): void
    {
        $this->turnAiOn();
        $this->fakeAiService();

        $this->get(self::STATUS)->assertSee(AiNotice::TEXT);

        $this->assertStringContainsString('not a certified medical device' , AiNotice::TEXT);
        $this->assertStringContainsString('prototype' , AiNotice::TEXT);
    }

    public function test_the_connection_test_sends_an_invented_text_without_its_personal_data(): void
    {
        $this->createPatientOf($this->clinic_owner , [ 'patient_last_name' => 'Zimmermann' , 'patient_disease_background' => 'Multiple sclerosis' ]);
        $this->turnAiOn();
        $this->fakeAiService();
        $this->checkCsrfTokens();

        $response = $this->pressButton($this->get(self::STATUS) , '//*[@role="main"]//form//button' , [ 'clinic_id' => '99' , 'note' => 'Zimmermann' ]);

        $response->assertRedirect(route('ai.status'));
        $this->assertStringContainsString('The connection to the AI service works' , session('success_message'));
        $this->assertCount(2 , $this->ai_requests);
        $request = $this->ai_requests[1];
        $this->assertSame([ 'POST' , 'http://127.0.0.1:8100/v1/connection-test' ] , [ $request->method() , $request->url() ]);
        $this->assertRequestIsSigned($request , 11);
        $content = json_decode($request->body() , true);
        $this->assertSame([ 'contract_version' , 'request_id' , 'payload' ] , array_keys($content));
        $this->assertSame([ 'clinical_texts' ] , array_keys($content['payload']));
        $this->assertSame([ 'note' ] , array_keys($content['payload']['clinical_texts']));
        $note = $content['payload']['clinical_texts']['note'];
        foreach ( [ '[NAME]' , '[PHONE]' , '[EMAIL]' , '[ID]' , '[DATE:' , 'Penicillin' , 'mg' ] as $expected )
        {
            $this->assertStringContainsString($expected , $note);
        }
        $this->assertDoesNotMatchRegularExpression('/[0-9]{5}|@|Zimmermann|sclerosis|Leila/' , $note);
        $this->assertSame([ [ 11 , 11 , 'ai.connection_test' , 'User' , 11 ] ] , \App\Models\ActivityLog::all()->map(static function ($entry)
        {
            return [ (int) $entry->clinic_id , (int) $entry->actor_user_id , $entry->action , $entry->entity_type , (int) $entry->entity_id ];
        })->all());
    }

    public function test_a_request_of_staff_has_the_id_of_the_clinic(): void
    {
        $this->turnAiOn();
        $this->fakeAiService();
        $this->actingAs($this->createStaffOf($this->clinic_owner , '2'));

        app(AiClient::class)->status();

        $this->assertSame([ (string) $this->clinic_owner->id ] , $this->ai_requests[0]->header('X-Matabe-Clinic-Id'));
    }

    public function test_every_request_has_its_own_nonce(): void
    {
        $this->turnAiOn();
        $this->fakeAiService();

        $this->get(self::STATUS);
        $this->get(self::STATUS);

        $this->assertCount(2 , array_unique(array_map(static function (Request $request) { return $request->header('X-Matabe-Nonce')[0]; } , $this->ai_requests)));
    }

    /**
     * The last value says whether the service gets a pause after this answer.
     */
    public static function answersThatAreNotUsed(): array
    {
        $signed = static function (array $changes_of_signature = [] , int $status = 200)
        {
            return static function (self $test , Request $request) use ($changes_of_signature , $status) { return $test->signedAnswer($request , $test->contentOfAnswer($request) , $status , $changes_of_signature); };
        };
        $content = static function (array $changes)
        {
            return static function (self $test , Request $request) use ($changes) { return $test->signedAnswer($request , $test->contentOfAnswer($request , $changes)); };
        };
        $error = static function (int $status , string $code)
        {
            return static function (self $test , Request $request) use ($status , $code) { return $test->signedAnswer($request , [ 'error' => $code ] , $status); };
        };
        $unsigned = static function (string $body , int $status , array $headers = [])
        {
            return static function () use ($body , $status , $headers) { return Http::response($body , $status , $headers); };
        };

        return [
            'service is not running'       => [ static function (self $test , Request $request) { return Http::failedConnection('Failed to connect to 127.0.0.1 port 8100')($request); } , 'unreachable' , true ] ,
            'page of another program'      => [ $unsigned('<html>Zimmermann</html>' , 200) , 'not_authenticated' , true ] ,
            'answer without signature'     => [ $unsigned('{"error":"unauthorized"}' , 401) , 'not_authenticated' , true ] ,
            'redirect'                     => [ $unsigned('' , 302 , [ 'Location' => 'http://example.com' ]) , 'not_authenticated' , true ] ,
            'signed with another secret'   => [ $signed([ 'secret' => str_repeat('b2' , 32) ]) , 'not_authenticated' , true ] ,
            'signed for another request'   => [ $signed([ 'nonce' => str_repeat('0' , 32) ]) , 'not_authenticated' , true ] ,
            'signed for another status'    => [ $signed([ 'status' => 201 ]) , 'not_authenticated' , true ] ,
            'signed with another key name' => [ $signed([ 'key_id' => 'k2' ]) , 'not_authenticated' , true ] ,
            'error of the service'         => [ $error(500 , 'internal_error') , 'failed' , true ] ,
            'provider does not answer'     => [ $error(503 , 'provider_unreachable') , 'failed' , true ] ,
            'clocks differ'                => [ $error(409 , 'clock_difference') , 'refused' , false ] ,
            'request is invalid'           => [ $error(422 , 'invalid_request') , 'refused' , false ] ,
            'service is busy'              => [ $error(429 , 'busy') , 'busy' , false ] ,
            'no JSON'                      => [ static function (self $test , Request $request) { return $test->signedAnswer($request , '<html>'); } , 'invalid_answer' , false ] ,
            'another contract'             => [ $content([ 'contract_version' => '2' ]) , 'invalid_answer' , false ] ,
            'not advisory'                 => [ $content([ 'advisory' => false ]) , 'invalid_answer' , false ] ,
        ];
    }

    #[DataProvider('answersThatAreNotUsed')]
    public function test_a_service_that_fails_gives_no_result_and_the_page_still_works(Closure $answer , string $reason , bool $is_paused): void
    {
        $this->turnAiOn();
        $this->fakeAiService(function (Request $request) use ($answer) { return $answer($this , $request); });

        $response = $this->post(self::TEST);

        $response->assertRedirect(route('ai.status'))->assertSessionMissing('exception');
        $this->assertStringContainsString('did not work' , session('success_message'));
        $this->assertDatabaseCount('activity_logs' , 0);
        $this->assertCount(1 , $this->ai_requests);
        $this->assertSame([ [ 'Reason' => $reason ] ] , $this->reasonsInTheLog());
        $this->assertStringNotContainsString('Zimmermann' , json_encode($this->log));

        // The page of the state asks again only if the service does not have a pause
        $this->get(self::STATUS)->assertOk()->assertDontSee('The AI service is ready');
        $this->assertCount($is_paused ? 1 : 2 , $this->ai_requests);
    }

    public static function wrongResultsOfTheTest(): array
    {
        return [
            'another request'          => [ [ 'request_id' => '00000000-0000-4000-8000-000000000000' ] ] ,
            'another task'             => [ [ 'task' => 'something-else' ] ] ,
            'text did not arrive'      => [ [ 'result' => [ 'texts_sha256' => [ 'note' => str_repeat('0' , 64) ] ] ] ] ,
            'the layers do not agree'  => [ [ 'result' => [ 'second_layer_redactions' => 1 ] ] ] ,
            'provider did not answer'  => [ [ 'result' => [ 'provider_reply' => 'no' ] ] ] ,
            'result is a text'         => [ [ 'result' => 'ready' ] ] ,
        ];
    }

    #[DataProvider('wrongResultsOfTheTest')]
    public function test_a_connection_test_with_a_wrong_result_did_not_work(array $changes): void
    {
        $this->turnAiOn();
        $this->fakeAiService(function (Request $request) use ($changes)
        {
            return $this->signedAnswer($request , array_replace($this->contentOfAnswer($request , is_array($changes['result'] ?? []) ? $changes : []) , array_filter($changes , 'is_string')));
        });

        $this->post(self::TEST)->assertRedirect(route('ai.status'));

        $this->assertStringContainsString('did not work' , session('success_message'));
        $this->assertSame([ [ 'Reason' => 'invalid_answer' ] ] , $this->reasonsInTheLog());
        $this->assertDatabaseCount('activity_logs' , 0);
    }

    public function test_the_service_gets_a_pause_of_30_seconds_after_a_failure(): void
    {
        $is_running = false;
        $this->turnAiOn();
        $this->fakeAiService(function (Request $request) use (&$is_running)
        {
            return $is_running ? $this->signedAnswer($request , $this->contentOfAnswer($request)) : Http::failedConnection()($request);
        });
        $this->travelTo('2026-12-27 10:00:00');
        $this->get(self::STATUS)->assertSee('does not answer');
        $is_running = true;

        $this->travelTo('2026-12-27 10:00:29');
        $this->get(self::STATUS)->assertSee('does not answer');
        $this->post(self::TEST);
        $this->assertStringContainsString('did not work' , session('success_message'));
        $this->assertCount(1 , $this->ai_requests);

        $this->travelTo('2026-12-27 10:00:31');
        $this->get(self::STATUS)->assertSee('The AI service is ready');
        $this->assertCount(2 , $this->ai_requests);
    }

    public function test_an_error_of_the_cache_does_not_break_the_page(): void
    {
        $this->turnAiOn();
        $this->fakeAiService();
        Cache::shouldReceive('has')->andThrow(new RuntimeException('Zimmermann'));

        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class)->get(self::STATUS)->assertOk()->assertSee('does not answer');

        $this->assertStringNotContainsString('Zimmermann' , json_encode($this->log));
    }

    public function test_the_connection_can_be_tested_ten_times_a_minute(): void
    {
        $this->turnAiOn();
        $this->fakeAiService();

        foreach ( range(1 , 10) as $attempt )
        {
            $this->post(self::TEST)->assertRedirect(route('ai.status'));
        }

        $this->post(self::TEST)->assertStatus(429);
        $this->assertCount(10 , $this->ai_requests);
    }

    public function test_a_json_client_gets_the_state_and_the_result(): void
    {
        $this->turnAiOn();
        $this->fakeAiService();

        $state = $this->get(self::STATUS.'?client=json')->assertOk();
        $test  = $this->post(self::TEST , [ 'client' => 'json' ])->assertOk();

        $state->assertJsonPath('data.state' , 'ready')->assertJsonPath('data.notice' , AiNotice::TEXT);
        $this->assertStringNotContainsString(self::AI_SECRET , $state->getContent());
        $this->assertStringContainsString('works' , $test->json('Message'));
    }

    public function test_the_log_holds_neither_the_text_nor_the_signature(): void
    {
        $this->turnAiOn();
        $this->fakeAiService();

        $this->post(self::TEST);

        $log  = json_encode($this->log , JSON_UNESCAPED_UNICODE);
        $sent = $this->ai_requests[0];
        foreach ( [ 'Penicillin' , '[NAME]' , self::AI_SECRET , $sent->header('X-Matabe-Signature')[0] , $sent->header('X-Matabe-Nonce')[0] ] as $private )
        {
            $this->assertStringNotContainsString($private , $log);
        }
        $this->assertStringContainsString('ai.connection_test' , $log);
    }

    public static function clinicPages(): array
    {
        return [
            'home'               => [ '/home' ] ,
            'patients'           => [ '/patients' ] ,
            'new patient'        => [ '/patients/create' ] ,
            'patient'            => [ '/patients/{patient}/edit' ] ,
            'appointments'       => [ '/appointments' ] ,
            'payments'           => [ '/financial' ] ,
            'settings'           => [ '/users/edit' ] ,
            'staff'              => [ '/users/edit_group' ] ,
            'activity log'       => [ '/users/activities_logs' ] ,
            'health records'     => [ '/ehr/create/{patient}' ] ,
            'saved health record' => [ '/ehr/{ehr}/{name}' ] ,
        ];
    }

    #[DataProvider('clinicPages')]
    public function test_no_page_of_the_clinic_needs_the_service(string $address): void
    {
        $patient = $this->createPatientOf($this->clinic_owner);
        $ehr     = PatientsEHRDocument::create([ 'EHR_document_patient_related_id' => $patient->patient_id , 'EHR_document_dr_related_id' => 11 ]);
        $address = strtr($address , [ '{patient}' => encryptDecrypt('encrypt' , $patient->patient_id) , '{ehr}' => encryptDecrypt('encrypt' , $ehr->EHR_document_id) , '{name}' => encryptDecrypt('encrypt' , 'Mary Smith') ]);
        $this->fakeAiService(static function (Request $request) { return Http::failedConnection()($request); });
        $this->turnClinicalChecksOn();

        $this->get($address)->assertOk();

        $this->assertSame([] , $this->ai_requests);
    }

    public static function linksInTheMenu(): array
    {
        return [ 'on' => [ true ] , 'off' => [ false ] ];
    }

    #[DataProvider('linksInTheMenu')]
    public function test_the_menu_of_the_owner_has_the_page_only_when_ai_is_on(bool $is_on): void
    {
        $this->turnAiOn([ 'enabled' => $is_on ]);

        $links = $this->parsePage($this->get('/home'))->query('//a[@href="'.route('ai.status').'"]');

        $this->assertSame($is_on ? 1 : 0 , $links->length);
    }

    private function reasonsInTheLog(): array
    {
        return array_values(array_map(static function ($entry)
        {
            return array_intersect_key($entry['context'] , [ 'Reason' => '' ]);
        } , array_filter($this->log , static function ($entry) { return $entry[0] === 'AI Service Unavailable'; })));
    }
}
