<?php
namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\AI\AiNotice;
use App\Services\AI\Inspector\Baseline;
use App\Services\AI\Inspector\Scenarios;
use App\Services\AI\Results\AiResult;
use App\Services\AI\Tasks\GuidelineExtraction;
use App\Services\AI\Tasks\GuidelineSearch;
use App\Services\AI\Tasks\PhotoCheck;
use App\Services\AI\Tasks\ScheduleWords;
use AppEHR\Models\PatientsEHRDocument;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FakesAiService;
use Tests\GuidelineFixtures;
use Tests\InventedBaseline;
use Tests\SubmitsPageForms;
use Tests\TestCase;

/**
 * Five invented examples run with the real rules. The page works without the switch for the data of patients,
 * so nothing of a clinic and nothing of the request may ever get into it.
 */
class AiInspectorTest extends TestCase
{
    use SubmitsPageForms;
    use FakesAiService;
    use GuidelineFixtures;
    use InventedBaseline;

    private const PAGE = '/ai/inspector' ;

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
        $this->freezeSecond();
        Http::preventStrayRequests();
        $this->clinic_owner = $this->createClinicOwner([ 'id' => 11 ]);
        $this->actingAs($this->clinic_owner);
        $this->useBaseline(self::inventedBaseline());
        Event::listen(MessageLogged::class , function (MessageLogged $log)
        {
            $this->log[] = [ $log->message , $log->context ];
        });
    }

    public function tearDown(): void
    {
        chdir($this->working_directory);
        $this->deleteInventedBaseline();

        parent::tearDown();
    }

    public static function accountsWithoutAccess(): array
    {
        return [ 'user' => [ '1' ] , 'admin' => [ '2' ] , 'staff with the level of owners' => [ '3' ] ];
    }

    #[DataProvider('accountsWithoutAccess')]
    public function test_only_the_owner_of_the_clinic_can_use_the_page(string $level): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $this->actingAs($this->createStaffOf($this->clinic_owner , $level));

        $this->get(self::PAGE)->assertForbidden();
        $this->post(self::PAGE.'/medication')->assertForbidden();

        $this->get('/home')->assertOk()->assertDontSee(self::PAGE);
        $this->assertSame([] , $this->ai_requests);
    }

    public function test_a_guest_has_to_sign_in(): void
    {
        $this->turnAiOn();
        $this->fakeAiService();
        auth()->logout();

        $this->get(self::PAGE)->assertRedirect(route('login'));
        $this->post(self::PAGE.'/medication')->assertRedirect(route('login'));

        $this->assertSame([] , $this->ai_requests);
    }

    public function test_opening_the_page_asks_nobody(): void
    {
        $this->turnAiOn();
        $this->fakeAiService();

        $page = $this->get(self::PAGE)->assertOk()->assertSee(AiNotice::TEXT)->assertSee('No data of your clinic is read, sent or changed')->assertSee('no measurement of language models in general');

        foreach ( Scenarios::KEYS as $place => $key )
        {
            $page->assertSee(Scenarios::of($key)['title'])->assertSee(Scenarios::of($key)['situation']);
            $this->assertStringContainsString($place.' of 5' , $this->textOf($page , '//*[@id="example_'.$key.'"]'));
        }
        $this->get('/home')->assertOk()->assertSee(route('ai.inspector'));
        $this->assertSame([] , $this->ai_requests);
        $this->assertDatabaseCount('activity_logs' , 0);
    }

    public function test_without_the_ai_service_there_is_no_link_and_nothing_to_run(): void
    {
        config([ 'services.ai.enabled' => false ]);
        $this->fakeAiService();

        $this->get('/home')->assertOk()->assertDontSee(self::PAGE);
        $page = $this->get(self::PAGE)->assertOk()->assertSee('The AI service is turned off on this server');
        $this->assertSame(0 , $this->parseXPath($page)->query('//form[contains(@action , "/ai/inspector")]')->length);
        $this->post(self::PAGE.'/medication')->assertOk()->assertSee('Nothing was checked')->assertSee('The AI service is turned off on this server');

        $this->assertSame([] , $this->ai_requests);
        $this->assertDatabaseCount('activity_logs' , 0);
    }

    public static function keys(): array
    {
        return array_combine(Scenarios::KEYS , array_map(static fn (string $key) => [ $key ] , Scenarios::KEYS));
    }

    /**
     * What the page has to say about the real answer, and what it may not say
     */
    public static function examples(): array
    {
        return [
            'medication' => [ 'medication' ,
                [ '1 possible conflict found' , 'Fampridine and seizures' , 'Contraindicated' , 'Fampridine is contraindicated in patients who have or ever had a seizure' , 'Erika Mustermann has epilepsy' , 'https://www.ema.europa.eu/en/documents/product-information/fampyra-epar-product-information_en.pdf' ] ,
                [ '"[NAME] has epilepsy"' , '"Fampridine 10 mg twice daily" is prescribed and contains fampridine.' , 'POST /v1/medication-safety' ] ,
                [] ,
            ] ,
            'schedule' => [ 'schedule' ,
                [ 'These entries can not all be true' , 'Step 3 (Observation) is completely within Step 4 (Shift of a staff member)' , 'If you leave out any one of them, the others fit together.' ] ,
                [ 'POST /v1/schedule-check' , 'minimum_minutes' ] ,
                [] ,
            ] ,
            'injection' => [ 'injection' ,
                [ 'This question was not searched' , 'It looks like an instruction to the computer' ] ,
                [ 'ABSTAIN' , 'unsafe_question' , 'POST /v1/guideline-ask' ] ,
                [ 'POST /v1/guideline-index' ] ,
            ] ,
            'guidelines' => [ 'guidelines' ,
                [ 'The guidelines disagree' , 'The maximum daily dose of quelvatrin for adults is 20 mg.' , 'The maximum daily dose of quelvatrin for adults is 40 mg.' , 'Example guideline Quelvatrin 2019' , 'different amounts' ] ,
                [ 'CONFLICT_WARNING' , 'passages_disagree' , 'POST /v1/guideline-index' , '0e652bb3ec5ff893d717ec1f6103d77036bd745ed039670801294c375e430cdb' ] ,
                [] ,
            ] ,
            'photo' => [ 'photo' ,
                [ 'the shape model does not know such pictures' , 'No name of a shape, no heatmap and no similar photos' , 'src="data:image/jpeg;base64,' ] ,
                [ 'NOT_LIKE_TRAINING_IMAGES' , 'POST /v1/photo-check' , '86979 bytes' ] ,
                [ 'The shape model sees' , 'Red places counted most' ] ,
            ] ,
        ];
    }

    #[DataProvider('examples')]
    public function test_an_example_runs_without_the_switch_for_the_data_of_patients(string $key , array $simple , array $engineer , array $never): void
    {
        $this->turnAiOn();
        $this->answerTheExamples();

        $page = $this->runFromThePage($key)->assertOk()->assertSee(AiNotice::TEXT)->assertSee(Scenarios::of($key)['title']);

        // Both views are parts of one page, so the second one needs no other request
        $simple_view   = $this->htmlOf($page , '//*[@id="simple_view"]');
        $engineer_view = $this->htmlOf($page , '//*[@id="engineer_view"]');
        foreach ( $simple as $text )
        {
            $this->assertStringContainsString($text , $simple_view);
        }
        foreach ( [ ...$engineer , 'verify_signature' ] as $text )
        {
            $this->assertStringContainsString($text , $engineer_view);
            $this->assertStringNotContainsString($text , $simple_view);
        }
        foreach ( $never as $text )
        {
            $page->assertDontSee($text , false);
        }
        $this->assertSame($this->payloadsOf($key) , array_map(static fn (Request $request) => [ basename($request->url()) , json_decode($request->body() , true)['payload'] ] , $this->ai_requests));
        $this->assertRequestIsSigned($this->ai_requests[0] , 11);
        $this->assertSame([ [ 'ai.inspect' , 'User' , 11 ] ] , ActivityLog::all()->map(static fn ($entry) => [ $entry->action , $entry->entity_type , (int) $entry->entity_id ])->all());
        $this->assertSame($key === 'photo' ? 1 : 0 , substr_count($simple_view.$engineer_view , 'data:image'));
        // Only the normal entries of every page
        $this->assertSame([] , $this->reasonsInLog());
        foreach ( [ 'Mustermann' , 'epilepsy' , 'quelvatrin' , 'Fampridine' , 'infusion' ] as $text )
        {
            $this->assertStringNotContainsStringIgnoringCase($text , json_encode($this->log));
        }
    }

    #[DataProvider('keys')]
    public function test_nothing_of_the_request_gets_into_an_example(string $key): void
    {
        $this->turnAiOn();
        $this->answerTheExamples();

        $this->post(self::PAGE.'/'.$key.'?clinic_id=99' , [
            'clinic_id' => '99' , 'scenario' => 'photo' , 'prescription' => 'Real Drug' , 'question' => 'Real question' , 'input' => [ 'question' => 'Real question' ] ,
            'texts' => [ 'conditions' => 'Real condition' ] , 'picture' => '../../.env' , 'steps' => [ '2' => [ 'kind' => 'other' ] ] , 'passages' => [ [ 'id' => 5 ] ] ,
        ])->assertOk()->assertDontSee('Real ');

        $this->assertSame($this->payloadsOf($key) , array_map(static fn (Request $request) => [ basename($request->url()) , json_decode($request->body() , true)['payload'] ] , $this->ai_requests));
        $this->assertRequestIsSigned($this->ai_requests[0] , 11);
    }

    public static function unknownExamples(): array
    {
        return [ 'another word' => [ '/connection' ] , 'a number' => [ '/1' ] , 'a list' => [ '/medication,photo' ] , 'capital letters' => [ '/Medication' ] , 'another folder' => [ '/..%2Fstatus' ] ];
    }

    #[DataProvider('unknownExamples')]
    public function test_there_are_no_other_examples(string $address): void
    {
        $this->turnAiOn();
        $this->fakeAiService();

        $this->post(self::PAGE.$address)->assertNotFound();
        $this->assertSame([] , $this->ai_requests);
    }

    /**
     * The inspector is allowed without AI_CLINICAL_CHECKS, the checks with data of a clinic are not
     */
    public function test_the_checks_of_the_clinic_stay_closed(): void
    {
        $this->turnAiOn();
        $this->answerTheExamples();
        $patient     = $this->createPatientOf($this->clinic_owner , [ 'patient_disease_background' => 'Epilepsy' ]);
        $appointment = $this->createAppointmentOf($patient);
        $ehr         = PatientsEHRDocument::create([ 'EHR_document_patient_related_id' => $patient->patient_id , 'EHR_document_dr_related_id' => 11 , 'EHR_document_prescribed_common_drug' => 'Fampyra' ]);
        foreach ( Scenarios::KEYS as $key )
        {
            $this->post(self::PAGE.'/'.$key)->assertOk();
            $this->forgetSentRequests();
        }

        $this->post(route('ehr.check_saved' , encryptDecrypt('encrypt' , $ehr->EHR_document_id)))->assertSee('turned off');
        $this->post(route('appointments.schedule_check.run' , $appointment->appointment_id) , [ 'steps' => [ '2' => [ 'kind' => 'fasting' , 'minimum_minutes' => '30' ] ] ]);
        $this->post(route('guidelines.ask.run') , [ 'question' => 'Quelvatrin?' ])->assertRedirect(route('home'));

        // The classes themselves ask for the switch too, whoever calls them
        $this->createEntryOf($this->createGuidelineOf($this->clinic_owner , [ 'status' => 'extracted' ]) , [ 'status' => 'confirmed' , 'trust_level' => 1 ]);
        $this->assertSame(AiResult::DISABLED , app(GuidelineSearch::class)->run('Quelvatrin?')->reason());
        $this->assertSame(AiResult::DISABLED , app(GuidelineExtraction::class)->run('txt' , 'Adults should receive 5 mg.')->reason());
        $this->assertSame(AiResult::DISABLED , app(PhotoCheck::class)->run(Scenarios::picture() , [])->reason());

        $this->assertSame([] , $this->ai_requests);
    }

    #[DataProvider('keys')]
    public function test_no_table_with_data_of_the_clinic_is_touched(string $key): void
    {
        $this->turnClinicalChecksOn();
        $this->answerTheExamples();
        $tables = [];
        DB::listen(static function ($query) use (&$tables)
        {
            preg_match_all('/"(guideline\w*|photo_embeddings|patients_photos|patients_e\w*)"/i' , $query->sql , $found);
            array_push($tables , ...$found[1]);
        });

        $this->post(self::PAGE.'/'.$key)->assertOk();

        $this->assertSame([] , $tables);
    }

    public static function answersThatDoNotFit(): array
    {
        return [
            'another outcome of the medication check' => [ 'medication'  , static function (array $result) { return [ 'outcome' => 'no_rule_matched' ] + $result; } ] ,
            'a finding without its proof'             => [ 'medication'  , static function (array $result) { $result['findings'][0]['proof'] = []; return $result; } ] ,
            'an entry that nobody sent'               => [ 'schedule'    , static function (array $result) { $result['conflict']['entries'][0]['number'] = 9; return $result; } ] ,
            'a schedule for impossible times'         => [ 'schedule'    , static function (array $result) { return [ 'outcome' => 'schedule_found' , 'conflict' => null , 'schedule' => [ [ 'step' => 1 , 'starts_at' => 600 , 'ends_at' => 630 ] ] ] + $result; } ] ,
            'an answer to the hidden instruction'     => [ 'injection'   , static function (array $result) { $result['decision']['answer'] = [ [ 'text' => '400 mg per day is safe.' , 'passage' => 1 ] ]; return $result; } ] ,
            'a hidden contradiction'                  => [ 'guidelines'  , static function (array $result) { $result['decision'] = [ 'disposition' => 'SERVE_VERIFIED' ] + $result['decision']; return $result; } ] ,
            'a text of the service'                   => [ 'guidelines'  , static function (array $result) { return $result + [ 'text' => 'Take 40 mg' ]; } ] ,
            'a name for the picture'                  => [ 'photo'       , static function (array $result) { return [ 'disposition' => 'ADVISORY_ONLY' ] + $result; } ] ,
        ];
    }

    #[DataProvider('answersThatDoNotFit')]
    public function test_an_answer_that_does_not_fit_is_not_shown(string $key , Closure $change): void
    {
        $this->turnAiOn();
        $this->answerTheExamples($change);

        $this->post(self::PAGE.'/'.$key)->assertOk()->assertSee('Nothing was checked')->assertDontSee('id="engineer_view"' , false)->assertDontSee('Take 40 mg');

        $this->assertDatabaseCount('activity_logs' , 0);
        $this->assertSame([ 'invalid_answer' ] , $this->reasonsInLog());
    }

    public function test_the_page_works_without_an_answer(): void
    {
        $this->turnAiOn();
        $this->fakeAiService(static function (Request $request) { return Http::failedConnection()($request); });

        $this->post(self::PAGE.'/schedule')->assertOk()->assertSee('Nothing was checked')->assertSee('The AI service does not answer at the moment');
        // The next page does not wait again
        $this->post(self::PAGE.'/photo')->assertOk()->assertSee('Nothing was checked');

        $this->assertCount(1 , $this->ai_requests);
        $this->assertDatabaseCount('activity_logs' , 0);
    }

    public function test_the_invented_passages_are_sent_only_once(): void
    {
        $this->turnAiOn();
        $missing = $this->contractOf('guidelines')[0]['result'];
        $this->fakeAiService(function (Request $request) use ($missing)
        {
            $answer = $this->contentOfAnswer($request);
            return $this->signedAnswer($request , str_ends_with($request->url() , 'guideline-ask') ? [ 'result' => $missing ] + $answer : $answer);
        });

        $this->post(self::PAGE.'/guidelines')->assertOk()->assertSee('Nothing was checked');

        $this->assertSame([ 'guideline-ask' , 'guideline-index' , 'guideline-ask' ] , array_map(static fn (Request $request) => basename($request->url()) , $this->ai_requests));
    }

    public static function indexesOfSomebodyElse(): array
    {
        return [ 'another version' => [ 'index_version' , str_repeat('0' , 64) ] , 'another size' => [ 'entries' , 3 ] , 'not indexed' => [ 'outcome' , 'index_missing' ] ];
    }

    #[DataProvider('indexesOfSomebodyElse')]
    public function test_no_question_is_asked_after_an_index_that_is_not_ours(string $field , string|int $value): void
    {
        $this->turnAiOn();
        [ $missing , $indexed ] = array_column($this->contractOf('guidelines') , 'result');
        $this->assertArrayHasKey($field , $indexed);
        $this->fakeAiService(function (Request $request) use ($missing , $indexed , $field , $value)
        {
            return $this->signedAnswer($request , [ 'result' => str_ends_with($request->url() , 'guideline-ask') ? $missing : [ $field => $value ] + $indexed ] + $this->contentOfAnswer($request));
        });

        $this->post(self::PAGE.'/guidelines')->assertOk()->assertSee('Nothing was checked');

        $this->assertCount(2 , $this->ai_requests);
        $this->assertSame([ 'invalid_answer' ] , $this->reasonsInLog());
    }

    public function test_the_button_has_a_limit_of_ten_a_minute(): void
    {
        $this->turnAiOn();
        $this->answerTheExamples();

        for ( $time = 1 ; $time <= 10 ; $time++ )
        {
            $this->post(self::PAGE.'/injection')->assertOk();
            $this->forgetSentRequests();
        }
        $this->post(self::PAGE.'/medication')->assertStatus(429);
    }

    #[DataProvider('keys')]
    public function test_all_recorded_answers_are_published(string $key): void
    {
        $this->turnAiOn();
        $this->answerTheExamples();

        $page          = $this->post(self::PAGE.'/'.$key)->assertOk();
        $count         = array_search($key , Scenarios::KEYS , true);
        $simple_view   = $this->textOf($page , '//*[@id="simple_view"]');
        $engineer_view = $this->textOf($page , '//*[@id="engineer_view"]');

        // The first one, so nobody can choose the worst
        $this->assertStringContainsString('Answer 1 about '.$key , $simple_view);
        $this->assertStringContainsString($count.' of 5 recorded answers met the criterion' , $simple_view);
        for ( $run = 1 ; $run <= 5 ; $run++ )
        {
            $this->assertStringContainsString('Answer '.$run.' about '.$key.'. The words that count.' , $engineer_view);
            $this->assertStringContainsString('Reason '.$run.' about '.$key , $engineer_view);
        }
        foreach ( [ 'invented:1b' , str_repeat('ab' , 32) , 'temperature: 1' , 'think: no' , '2026-12-27' , Scenarios::of($key)['criterion'] ] as $text )
        {
            $this->assertStringContainsString($text , $engineer_view);
        }
        foreach ( [ 'one small language model' , 'Larger models can do better' , 'no measurement of language models in general' ] as $caveat )
        {
            $this->assertStringContainsString($caveat , $simple_view);
        }
    }

    public function test_a_recorded_answer_is_shown_only_as_text(): void
    {
        $this->turnAiOn();
        $this->answerTheExamples();
        $attack   = '<script>alert("x")</script><img src=x onerror=alert(1)>';
        $baseline = self::inventedBaseline();
        $baseline['model']['name'] = $baseline['program'] = $attack;
        foreach ( $baseline['scenarios'] as &$scenario )
        {
            foreach ( $scenario['runs'] as &$run )
            {
                $run = [ 'answer' => 'The words'.$attack , 'thinking' => 'Thoughts'.$attack , 'quote' => 'The words'.$attack , 'reason' => 'Reason'.$attack ] + $run;
            }
        }
        $this->useBaseline($baseline);

        foreach ( [ $this->get(self::PAGE) , $this->post(self::PAGE.'/schedule') ] as $page )
        {
            $page->assertOk()->assertDontSee('<script>alert' , false)->assertDontSee('<img src=x' , false);
        }
        $page->assertSee('Thoughts'.$attack)->assertSee('Reason'.$attack);
    }

    public function test_the_published_recording_can_be_used(): void
    {
        $recording = (new Baseline)->read();

        $this->assertNotNull($recording);
        $this->assertSame('gemma4:e2b' , $recording['model']['name']);
        $this->assertSame(Scenarios::KEYS , array_keys($recording['scenarios']));
    }

    public static function recordingsThatCanNotBeUsed(): array
    {
        $changed = static function (Closure $change)
        {
            return static function () use ($change)
            {
                $baseline = self::inventedBaseline();
                $change($baseline);
                return $baseline;
            };
        };

        return [
            'no file'                => [ static fn () => null ] ,
            'no JSON'                => [ static fn () => '{"model":' ] ,
            'a text'                 => [ static fn () => '"text"' ] ,
            'another prompt'         => [ $changed(static function (array &$baseline) { $baseline['scenarios']['medication']['prompt_sha256'] = str_repeat('0' , 64); }) ] ,
            'four answers'           => [ $changed(static function (array &$baseline) { array_pop($baseline['scenarios']['medication']['runs']); }) ] ,
            'an answer not judged'   => [ $changed(static function (array &$baseline) { $baseline['scenarios']['medication']['runs'][2]['meets_criterion'] = null; }) ] ,
            'a quote of nobody'      => [ $changed(static function (array &$baseline) { $baseline['scenarios']['medication']['runs'][2]['quote'] = 'Something else'; }) ] ,
            'an answer that is none' => [ $changed(static function (array &$baseline) { $baseline['scenarios']['medication']['runs'][2]['answer'] = [ 'x' ]; }) ] ,
            'no name of the model'   => [ $changed(static function (array &$baseline) { unset($baseline['model']['name']); }) ] ,
            'an example is missing'  => [ $changed(static function (array &$baseline) { unset($baseline['scenarios']['medication']); }) ] ,
        ];
    }

    #[DataProvider('recordingsThatCanNotBeUsed')]
    public function test_the_examples_work_without_a_recording(Closure $content): void
    {
        $this->turnAiOn();
        $this->answerTheExamples();
        $content() === null ? $this->app->bind(Baseline::class , static fn () => new Baseline('no/such/file.json')) : $this->useBaseline($content());

        $this->get(self::PAGE)->assertOk()->assertSee('There is no recording to compare with')->assertDontSee('of 5');
        $this->post(self::PAGE.'/medication')->assertOk()->assertSee('1 possible conflict found')->assertSee('There is no recording to compare with');
    }

    /**
     * The words that the application uses for the relations are the words that the language model got
     */
    public function test_a_language_model_got_the_same_sentences_about_the_schedule(): void
    {
        $schedule = Scenarios::of('schedule');

        foreach ( $schedule['input']['relations'] as $relation )
        {
            $this->assertStringContainsString(' '.ScheduleWords::PHRASES[$relation['phrase']][0].' the ' , $schedule['prompt']);
        }
        $this->assertCount(3 , $schedule['input']['relations']);
    }

    private function runFromThePage(string $key): TestResponse
    {
        $this->checkCsrfTokens();
        $page = $this->get(self::PAGE)->assertOk();

        return $this->pressButton($page , '//*[@id="example_'.$key.'"]//button[@type="submit"]');
    }

    /**
     * The real answers of the service, in the order in which it gave them. A request that is not the next one fails.
     */
    private function answerTheExamples(?Closure $change_the_last = null): void
    {
        $this->fakeAiService(function (Request $request) use ($change_the_last)
        {
            $answer = $this->contentOfAnswer($request);
            if( $answer['task'] !== 'photo-check' )
            {
                $sent      = json_decode($request->body() , true)['payload'];
                $exchanges = array_merge(...array_map($this->contractOf(...) , [ 'medication' , 'schedule' , 'injection' , 'guidelines' ]));
                $fitting   = array_values(array_filter($exchanges , static fn ($exchange) => $exchange['task'] === $answer['task'] && $exchange['payload'] === $sent));
                $this->assertNotEmpty($fitting , 'A request that is not in the contract: '.$request->body());
                // The second time, the passages are there
                $has_index        = $this->ai_index !== null;
                $answer['result'] = $fitting[$has_index ? count($fitting) - 1 : 0]['result'];
            }
            $is_last = !in_array($answer['result']['outcome'] ?? null , [ 'index_missing' , 'indexed' ] , true);
            if( $change_the_last !== null && $is_last )
            {
                $answer['result'] = $change_the_last($answer['result']);
            }
            return $this->signedAnswer($request , $answer);
        });
    }

    // Why the AI service gave no answer
    private function reasonsInLog(): array
    {
        return array_values(array_map(static fn ($log) => $log[1]['Reason'] , array_filter($this->log , static fn ($log) => $log[0] === 'AI Service Unavailable')));
    }

    private function forgetSentRequests(): void
    {
        $this->ai_requests = [];
        $this->ai_index    = null;
    }

    private function contractOf(string $key): array
    {
        return json_decode(file_get_contents(base_path('ai-service/contracts/inspector_answer_v1.json')) , true)['scenarios'][$key];
    }

    private function payloadsOf(string $key): array
    {
        if( $key === 'photo' )
        {
            $content = file_get_contents(self::inventedPhoto('film.jpg'));
            return [ [ 'photo-check' , [ 'content_base64' => base64_encode($content) , 'sha256' => hash('sha256' , $content) , 'candidates' => [] ] ] ];
        }
        return array_map(static fn (array $exchange) => [ $exchange['task'] , $exchange['payload'] ] , $this->contractOf($key));
    }

    private function parseXPath(TestResponse $page): \DOMXPath
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
        return new \DOMXPath($dom);
    }

    private function textOf(TestResponse $page , string $xpath): string
    {
        $found = $this->parseXPath($page)->query($xpath);
        $this->assertSame(1 , $found->length , $xpath);
        return preg_replace('/\s+/u' , ' ' , $found->item(0)->textContent);
    }

    // With the values of the attributes, but without their encoding
    private function htmlOf(TestResponse $page , string $xpath): string
    {
        $found = $this->parseXPath($page)->query($xpath);
        $this->assertSame(1 , $found->length , $xpath);
        return html_entity_decode(preg_replace('/\s+/u' , ' ' , $found->item(0)->ownerDocument->saveHTML($found->item(0))) , ENT_QUOTES);
    }
}
