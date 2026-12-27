<?php
namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\patients_general_info;
use App\Models\User;
use App\Services\AI\AiNotice;
use App\Services\AI\Results\MedicationReport;
use AppEHR\Models\PatientsEHRDocument;
use Closure;
use DOMElement;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FakesAiService;
use Tests\SubmitsPageForms;
use Tests\TestCase;

/**
 * The medication check: it advises and nothing more. The tests with the real service are in tests/Bridge.
 */
class MedicationCheckTest extends TestCase
{
    use SubmitsPageForms;
    use FakesAiService;

    private const DRAFT_BUTTON = '//button[@id="check_draft"]' ;
    private const SAVED_BUTTON = '//button[@id="check_saved"]' ;

    /** @var User */
    private $clinic_owner ;
    /** @var User */
    private $admin ;
    /** @var patients_general_info */
    private $patient ;
    /** @var PatientsEHRDocument */
    private $ehr_document ;
    /** @var string */
    private $working_directory ;
    /** @var array */
    private $log = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->working_directory = getcwd();
        chdir(public_path());
        $this->travelTo('2026-12-27 10:00:00');
        Http::preventStrayRequests();
        $this->clinic_owner = $this->createClinicOwner([ 'id' => 11 ]);
        $this->admin        = $this->createStaffOf($this->clinic_owner , '2');
        $this->patient      = $this->createPatientOf($this->clinic_owner , [
            'patient_id'                 => 101 ,
            'patient_first_name'         => 'Greta' ,
            'patient_last_name'          => 'Zimmermann' ,
            'patient_birth_day'          => '1980-05-01' ,
            'patient_allergies_history'  => 'Penicillin' ,
            'patient_disease_background' => 'Zimmermann has epilepsy' ,
            'patient_medication_history' => 'Aspirin' ,
            'patient_surgery_history'    => NULL ,
            'patient_more_description'   => NULL ,
        ]);
        $this->actingAs($this->admin);
        $this->ehr_document = $this->createEhrOf($this->patient , [ 'EHR_document_id' => 401 ]);
        Event::listen(MessageLogged::class , function (MessageLogged $log) { $this->log[] = [ $log->message , $log->context ]; });
    }

    public function tearDown(): void
    {
        chdir($this->working_directory);

        parent::tearDown();
    }

    private function createEhrOf(patients_general_info $patient , array $attributes = []): PatientsEHRDocument
    {
        return PatientsEHRDocument::forceCreate($attributes + [
            'EHR_document_patient_related_id'     => $patient->patient_id ,
            'EHR_document_dr_related_id'          => $patient->patient_dr_related_id ,
            'EHR_document_prescribed_common_drug' => 'Dalfyra = بعد از صبحانه بعد از نهار بعد از شام,Augmentin 875 mg,' ,
        ]);
    }

    private function draftAddress(int $patient_id = 101): string
    {
        return '/ehr/'.encryptDecrypt('encrypt' , $patient_id).'/check_draft';
    }

    private function savedAddress(int $ehr_id = 401): string
    {
        return '/ehr/'.encryptDecrypt('encrypt' , $ehr_id).'/check_saved';
    }

    private function openForm(): TestResponse
    {
        return $this->get(route('ehr.create' , encryptDecrypt('encrypt' , 101)));
    }

    private function sentPayload(): array
    {
        $this->assertCount(1 , $this->ai_requests);

        return json_decode($this->ai_requests[0]->body() , true)['payload'];
    }

    private function sentTexts(): array
    {
        return array_map(static fn (array $part) => [ $part['kind'] , $part['text'] , $part['usage'] , $part['redacted'] ] , $this->sentPayload()['parts']);
    }

    private function finding(array $changes = []): array
    {
        return $changes + [
            'rule' => 'fampridine_with_seizures' , 'severity' => 'contraindicated' , 'title' => 'Fampridine and seizures' ,
            'explanation' => 'Fampridine is contraindicated in patients who have or ever had a seizure.' ,
            'sources' => [ [ 'name' => 'Fampyra, EU product information' , 'url' => 'https://www.ema.europa.eu/en/documents/product-information/fampyra-epar-product-information_en.pdf' ] ] ,
            'parts' => [ 1 , 4 ] , 'only_if_still_taken' => false , 'found_by' => 'rules' , 'daily_milligrams' => null , 'maximum_milligrams' => null ,
            'proof' => [
                [ 'predicate' => 'finding' , 'terms' => [ 'fampridine_with_seizures' , 'part_1' , 'part_4' ] , 'rule' => 'fampridine_with_seizures_1' , 'because' => [ 1 , 2 ] ] ,
                [ 'predicate' => 'takes' , 'terms' => [ 'part_1' , 'fampridine' ] , 'rule' => 'prescribed_now' , 'because' => [ 3 ] ] ,
                [ 'predicate' => 'has' , 'terms' => [ 'part_4' , 'seizures' ] , 'rule' => 'condition_itself' , 'because' => [ 4 ] ] ,
                [ 'predicate' => 'prescribed' , 'terms' => [ 'part_1' , 'fampridine' ] , 'rule' => null , 'because' => [] ] ,
                [ 'predicate' => 'has_condition' , 'terms' => [ 'part_4' , 'seizures' ] , 'rule' => null , 'because' => [] ] ,
            ] ,
        ];
    }

    /** The saved EHR has the parts Dalfyra, Augmentin 875 mg, Penicillin, "Zimmermann has epilepsy" and Aspirin */
    private function answerWith(array $result , array $trace = []): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService(function (Request $request) use ($result , $trace)
        {
            $answer = $this->contentOfAnswer($request);
            $answer['result'] = $result + $answer['result'];
            $answer['trace']  = $trace + $answer['trace'];
            return $this->signedAnswer($request , $answer);
        });
    }

    private static function coverage(string ...$statuses): array
    {
        return array_map(static fn (int $place , string $status) => [ 'part' => $place + 1 , 'status' => $status ] , array_keys($statuses) , $statuses);
    }

    public function test_the_check_is_off_by_default(): void
    {
        $this->assertFalse(config('services.ai.clinical_checks'));
        // Git changes the line breaks on Windows
        $this->assertMatchesRegularExpression('/^AI_CLINICAL_CHECKS=false\r?$/m' , file_get_contents(base_path('.env.example')));
    }

    public static function switchesThatAreOff(): array
    {
        return [
            'only the connection' => [ [] ] ,
            'only the checks'     => [ [ 'enabled' => false , 'clinical_checks' => true ] ] ,
            'an unclear value'    => [ [ 'clinical_checks' => 'maybe' ] ] ,
        ];
    }

    #[DataProvider('switchesThatAreOff')]
    public function test_without_both_switches_no_text_leaves_the_application(array $settings): void
    {
        $this->turnAiOn($settings);
        $this->fakeAiService();

        $this->openForm()->assertOk()->assertDontSee('check_draft');
        $this->get(route('ehr.show' , [ encryptDecrypt('encrypt' , 401) , encryptDecrypt('encrypt' , 'Greta Zimmermann') ]))->assertOk()->assertDontSee('check_saved');
        $this->post($this->draftAddress() , [ 'keyboard_medications_picker' => 'Rebif' ])->assertOk()->assertSee('turned off on this server')->assertSee(AiNotice::TEXT);
        $this->post($this->savedAddress())->assertOk()->assertSee('turned off on this server');

        $this->assertSame([] , $this->ai_requests);
        $this->assertDatabaseMissing('activity_logs' , [ 'action' => 'ehr.check_draft' ]);
        $this->assertDatabaseMissing('activity_logs' , [ 'action' => 'ehr.check_saved' ]);
    }

    public function test_the_draft_button_opens_a_new_tab_and_enter_still_saves(): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();

        $dom     = $this->parsePage($this->openForm());
        $buttons = iterator_to_array($dom->query('//form[@id="medical-file-form"]//button[@type="submit"]'));

        // Enter in a text field presses the first submit button of the form
        $this->assertSame([ 'final' , '' ] , array_map(static fn (DOMElement $button) => $button->getAttribute('name') , $buttons));
        $this->assertSame('_blank' , $buttons[1]->getAttribute('formtarget'));
        $this->assertStringEndsWith($this->draftAddress() , $buttons[1]->getAttribute('formaction'));
        // The photo of the form is not needed for the check
        $this->assertSame('application/x-www-form-urlencoded' , $buttons[1]->getAttribute('formenctype'));
        $this->assertFalse($buttons[1]->hasAttribute('onclick'));
        $this->assertSame([] , $this->ai_requests);
    }

    public function test_the_draft_is_checked_as_it_would_be_saved_and_nothing_is_saved(): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $this->checkCsrfTokens();
        $page   = $this->openForm();
        $before = $this->databaseWithoutActivityLog();

        $response = $this->pressButton($page , self::DRAFT_BUTTON , [
            'common_drug[0][name]'           => 'Dalfyra' ,
            'common_drug[0][usage]'          => 'بعد از صبحانه بعد از نهار بعد از شام' ,
            'keyboard_medications_picker'    => 'Augmentin 875 mg, Aspirin 80' ,
            'patient_disease_background'     => 'Frau Zimmermann has epilepsy' ,
            'patient_allergies_history'      => 'Penicillin' ,
            'patient_medication_history'     => '' ,
            'patient_surgery_history'        => '' ,
            'patient_more_description'       => 'smokes' ,
            'common_hypersensitivity_2311[]' => 'DM' ,
        ]);

        $response->assertOk()->assertSee(AiNotice::TEXT);
        $drugs = array_values(array_filter($this->sentTexts() , static fn (array $part) => $part[0] === 'prescribed' && in_array($part[1] , [ 'Dalfyra' , 'Augmentin 875 mg' , 'Aspirin 80' ] , true)));
        $this->assertSame([ 'prescribed' , 'Dalfyra' , 'after_every_meal' , false ] , $drugs[0]);
        $this->assertSame([ [ 'prescribed' , 'Augmentin 875 mg' , null , false ] , [ 'prescribed' , 'Aspirin 80' , null , false ] ] , array_slice($drugs , -2));
        $this->assertSame([
            [ 'allergies' , 'Penicillin' , null , false ] ,
            [ 'conditions' , 'Frau [NAME] has epilepsy' , null , true ] ,
            [ 'note' , 'smokes, DM' , null , false ] ,
        ] , array_values(array_filter($this->sentTexts() , static fn (array $part) => $part[0] !== 'prescribed')));
        $this->assertSame('adult' , $this->sentPayload()['age']);
        $this->assertRequestIsSigned($this->ai_requests[0] , 11);
        $this->assertDoesNotMatchRegularExpression('/Zimmermann|Greta|1980|medication history/' , $this->ai_requests[0]->body());

        $this->assertSame($before , $this->databaseWithoutActivityLog());
        $this->assertSame([ 'ehr.check_draft' , 'ehr.check_draft' , 'Patient' , 101 , 11 , $this->admin->id ] , $this->lastActivity());
    }

    public function test_a_hidden_tab_is_read_from_the_saved_history(): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();

        // The form without the tab of the history sends none of its fields
        $this->post($this->draftAddress() , [ 'keyboard_medications_picker' => 'Rebif' ])->assertOk();

        $this->assertSame([
            [ 'prescribed' , 'Rebif' , null , false ] ,
            [ 'allergies' , 'Penicillin' , null , false ] ,
            [ 'conditions' , '[NAME] has epilepsy' , null , true ] ,
            [ 'medication_history' , 'Aspirin' , null , false ] ,
        ] , $this->sentTexts());
    }

    public function test_a_saved_ehr_is_read_from_the_database_only(): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $this->checkCsrfTokens();
        $page   = $this->get(route('ehr.show' , [ encryptDecrypt('encrypt' , 401) , encryptDecrypt('encrypt' , 'Greta Zimmermann') ]));
        $before = $this->databaseWithoutActivityLog();
        $this->assertSame([] , $this->ai_requests);

        $response = $this->pressButton($page , self::SAVED_BUTTON , [ 'keyboard_medications_picker' => 'Rebif' , 'patient_allergies_history' => 'none' , 'clinic_id' => '99' ]);

        $response->assertOk()->assertSee(AiNotice::TEXT);
        $this->assertSame([
            [ 'prescribed' , 'Dalfyra' , 'after_every_meal' , false ] ,
            [ 'prescribed' , 'Augmentin 875 mg' , null , false ] ,
            [ 'allergies' , 'Penicillin' , null , false ] ,
            [ 'conditions' , '[NAME] has epilepsy' , null , true ] ,
            [ 'medication_history' , 'Aspirin' , null , false ] ,
        ] , $this->sentTexts());
        $this->assertRequestIsSigned($this->ai_requests[0] , 11);
        $this->assertSame($before , $this->databaseWithoutActivityLog());
        $this->assertSame([ 'ehr.check_saved' , 'ehr.check_saved' , 'EHR' , 401 , 11 , $this->admin->id ] , $this->lastActivity());
    }

    public function test_a_conflict_is_shown_with_the_original_texts_and_its_proof(): void
    {
        $this->answerWith([ 'outcome' => 'conflict' , 'findings' => [ $this->finding([ 'only_if_still_taken' => true , 'found_by' => 'model' ]) ] , 'coverage' => self::coverage('dose_not_checked' , 'checked' , 'checked' , 'redacted' , 'unknown_drug') ]);

        $response = $this->post($this->savedAddress())->assertOk();

        $main = preg_replace('/\s+/u' , ' ' , $this->parsePage($response)->query('//*[@role="main"]')->item(0)->textContent);
        foreach ( [
            AiNotice::TEXT , '1 possible conflict' , 'Fampridine and seizures' , 'Contraindicated' , 'ever had a seizure' ,
            'only if the drug is still taken' , 'found by the language model' ,
            // The service never saw the name of the patient, the page of the clinic does
            '"Zimmermann has epilepsy" names the condition seizures' ,
            'is prescribed and contains fampridine' ,
            'Zimmermann has epilepsy: not checked (redacted)' ,
            'Aspirin: not checked' ,
            'the daily dose was not checked' ,
        ] as $text )
        {
            $this->assertStringContainsString($text , $main);
        }
        $this->assertStringNotContainsString('No rule' , $main);
        $response->assertSee('href="https://www.ema.europa.eu/en/documents/product-information/fampyra-epar-product-information_en.pdf"' , false);
        $response->assertSee('verify_signature');
    }

    public static function outcomes(): array
    {
        return [
            'everything was checked'  => [ [ 'outcome' => 'no_rule_matched' , 'coverage' => [ 'checked' , 'checked' ] , 'allergies_recorded' => true ] , [ 'No rule of this small rule base matched' , 'This does not mean that the prescription is safe' ] , [ 'incomplete' , 'none recorded' ] ] ,
            'a drug is not known'     => [ [ 'outcome' => 'incomplete' , 'coverage' => [ 'unknown_drug' , 'checked' ] , 'allergies_recorded' => true ] , [ 'The check is incomplete' , 'Rebif: not checked' ] , [ 'No rule of this small rule base matched' , 'none recorded' ] ] ,
            'no allergy is recorded'  => [ [ 'outcome' => 'incomplete' , 'coverage' => [ 'checked' , 'checked' ] , 'allergies_recorded' => false ] , [ 'The check is incomplete' , 'Allergies not checked: none recorded' ] , [ 'No rule of this small rule base matched' ] ] ,
        ];
    }

    #[DataProvider('outcomes')]
    public function test_the_page_never_says_more_than_was_checked(array $result , array $texts , array $wrong_texts): void
    {
        $this->patient->update([ 'patient_allergies_history' => 'NKDA' , 'patient_disease_background' => NULL , 'patient_medication_history' => NULL ]);
        $this->answerWith([ 'coverage' => self::coverage(...$result['coverage']) ] + $result + [ 'findings' => [] ]);

        $response = $this->post($this->draftAddress() , [ 'keyboard_medications_picker' => 'Rebif' ])->assertOk();

        foreach ( $texts as $text )
        {
            $response->assertSee($text);
        }
        foreach ( [ ...$wrong_texts , 'possible conflict' , 'is safe to' ] as $text )
        {
            $response->assertDontSee($text);
        }
    }

    public static function namesThatAreDrugs(): array
    {
        return [
            'Senna'              => [ [ 'patient_last_name' => 'Senna' ] , 'Senna 8.6 mg' ] ,
            'Asa, written small' => [ [ 'patient_first_name' => 'Asa' ] , 'ASA 80' ] ,
            'Li'                 => [ [ 'patient_last_name' => 'Li' ] , 'Li 300 mg' ] ,
        ];
    }

    #[DataProvider('namesThatAreDrugs')]
    public function test_a_drug_that_looks_like_the_name_of_the_patient_is_never_reported_as_checked(array $patient , string $drug): void
    {
        $this->patient->update($patient + [ 'patient_allergies_history' => 'NKDA' , 'patient_disease_background' => NULL , 'patient_medication_history' => NULL ]);
        $this->turnClinicalChecksOn();
        $claims_to_be_complete = false;
        $this->fakeAiService(function (Request $request) use (&$claims_to_be_complete)
        {
            $answer = $this->contentOfAnswer($request);
            if( $claims_to_be_complete )
            {
                $answer['result'] = [ 'outcome' => 'no_rule_matched' , 'coverage' => self::coverage('checked' , 'checked') ] + $answer['result'];
            }
            return $this->signedAnswer($request , $answer);
        });

        $honest = $this->post($this->draftAddress() , [ 'keyboard_medications_picker' => $drug ])->assertOk();
        $this->assertStringNotContainsString(explode(' ' , $drug)[0] , json_decode($this->ai_requests[0]->body() , true)['payload']['parts'][0]['text']);
        $claims_to_be_complete = true;
        $wrong = $this->post($this->draftAddress() , [ 'keyboard_medications_picker' => $drug ])->assertOk();

        $honest->assertSee($drug.': not checked (redacted)')->assertSee('The check is incomplete')->assertDontSee('No rule');
        // The rest of the entry is sent, so the page may not say that nothing was sent
        $honest->assertSee('It was removed before the entry was sent')->assertDontSee('it was not sent');
        // Laravel knows by itself what it removed
        $wrong->assertSee('could not be used')->assertDontSee('No rule');
    }

    public static function answersThatAreNotUsed(): array
    {
        $all = [ 'checked' , 'checked' , 'checked' , 'redacted' , 'checked' ];
        $finding = static function (array $changes) { return static fn (self $test) => [ 'findings' => [ $test->finding($changes) ] , 'outcome' => 'conflict' ]; };
        $proof = static function (Closure $change) use ($finding)
        {
            return static function (self $test) use ($change)
            {
                $proof = $test->finding()['proof'];
                $change($proof);
                return [ 'findings' => [ $test->finding([ 'proof' => $proof ]) ] , 'outcome' => 'conflict' ];
            };
        };

        return [
            'a part is missing'              => [ static fn () => [ 'coverage' => self::coverage('checked' , 'checked' , 'checked' , 'redacted') ] ] ,
            'the redacted part is missing'   => [ static fn () => [ 'coverage' => array_values(array_filter(self::coverage(...$all) , static fn (array $entry) => $entry['part'] !== 4)) ] ] ,
            'the redacted part is "checked"' => [ static fn () => [ 'coverage' => self::coverage('checked' , 'checked' , 'checked' , 'checked' , 'checked') ] ] ,
            'an invented part'               => [ static fn () => [ 'coverage' => self::coverage(...[ ...$all , 'checked' ]) ] ] ,
            'a part twice'                   => [ static fn () => [ 'coverage' => [ ...array_slice(self::coverage(...$all) , 0 , 4) , [ 'part' => 4 , 'status' => 'redacted' ] ] ] ] ,
            'an unknown status'              => [ static fn () => [ 'coverage' => self::coverage('safe' , 'checked' , 'checked' , 'redacted' , 'checked') ] ] ,
            'complete, but it is not'        => [ static fn () => [ 'outcome' => 'no_rule_matched' ] ] ,
            'conflict without a finding'     => [ static fn () => [ 'outcome' => 'conflict' ] ] ,
            'finding without a conflict'     => [ static fn (self $test) => [ 'findings' => [ $test->finding() ] , 'outcome' => 'incomplete' ] ] ,
            'an unknown outcome'             => [ static fn () => [ 'outcome' => 'safe' ] ] ,
            'nothing about the allergies'    => [ static fn () => [ 'allergies_recorded' => null ] ] ,
            'findings are a text'            => [ static fn () => [ 'findings' => 'none' ] ] ,
            'a finding is a text'            => [ static fn () => [ 'findings' => [ 'none' ] , 'outcome' => 'conflict' ] ] ,
            'an unknown severity'            => [ $finding([ 'severity' => 'fine' ]) ] ,
            'an unknown part in a finding'   => [ $finding([ 'parts' => [ 1 , 9 ] ]) ] ,
            'a finding about nothing'        => [ $finding([ 'parts' => [] ]) ] ,
            'a title that is no text'        => [ $finding([ 'title' => [ 'x' ] ]) ] ,
            'a source on another website'    => [ $finding([ 'sources' => [ [ 'name' => 'x' , 'url' => 'https://example.com/' ] ] ]) ] ,
            'a source with a script'         => [ $finding([ 'sources' => [ [ 'name' => 'x' , 'url' => 'javascript:alert(1)//www.ema.europa.eu' ] ] ]) ] ,
            'a finding without a source'     => [ $finding([ 'sources' => [] ]) ] ,
            'a finding without a proof'      => [ $finding([ 'proof' => [] ]) ] ,
            'a proof of something else'      => [ $proof(static function (array &$proof) { $proof[0]['terms'][0] = 'two_nsaids'; }) ] ,
            'a proof with a circle'          => [ $proof(static function (array &$proof) { $proof[1]['because'] = [ 0 ]; }) ] ,
            'a proof with a loose end'       => [ $proof(static function (array &$proof) { $proof[1]['because'] = []; }) ] ,
            'a reason twice'                 => [ $proof(static function (array &$proof) { $proof[2]['because'] = [ 3 , 4 ]; }) ] ,
            'an unknown part in a proof'     => [ $proof(static function (array &$proof) { $proof[3]['terms'][0] = 'part_9'; }) ] ,
            'a fact with a rule'             => [ $proof(static function (array &$proof) { $proof[3]['rule'] = 'prescribed_now'; }) ] ,
            'other parts than in the proof'  => [ $finding([ 'parts' => [ 1 , 3 ] ]) ] ,
            'free text in a proof'           => [ $proof(static function (array &$proof) { $proof[3]['terms'][1] = 'take it twice'; }) ] ,
            'an unknown statement'           => [ $proof(static function (array &$proof) { $proof[3]['predicate'] = 'is_safe'; }) ] ,
            'a statement without its values' => [ $proof(static function (array &$proof) { $proof[3]['terms'] = [ 'part_1' ]; }) ] ,
            'free text in the trace'         => [ static fn () => [] , [ 'steps' => [ [ 'name' => 'report' , 'status' => 'ok' , 'duration_ms' => 1 , 'details' => [ 'note' => 'Zimmermann has epilepsy' ] ] ] ] ] ,
            'no trace'                       => [ static fn () => [] , [ 'steps' => null ] ] ,
        ];
    }

    #[DataProvider('answersThatAreNotUsed')]
    public function test_an_answer_that_does_not_fit_is_not_used(Closure $result , array $trace = []): void
    {
        $this->answerWith($result($this) , $trace);

        $response = $this->post($this->savedAddress())->assertOk();

        $response->assertSee('could not be used')->assertSee(AiNotice::TEXT)->assertDontSee('No rule')->assertDontSee('Fampridine and seizures');
        $this->assertDatabaseCount('activity_logs' , 0);
        $this->assertStringContainsString('invalid_answer' , json_encode($this->log));
    }

    public function test_the_answers_above_are_wrong_only_because_of_their_change(): void
    {
        $this->answerWith([ 'findings' => [ $this->finding() ] , 'outcome' => 'conflict' ]);

        $this->post($this->savedAddress())->assertOk()->assertSee('Fampridine and seizures')->assertDontSee('could not be used');
    }

    public function test_a_real_answer_of_the_service_becomes_sentences(): void
    {
        $example = json_decode(file_get_contents(base_path('ai-service/contracts/medication_answer_v1.json')) , true);
        $parts   = $example['payload']['parts'];
        $texts   = static fn (string $kind) => implode("\n" , array_column(array_filter($parts , static fn (array $part) => $part['kind'] === $kind) , 'text'));
        $this->patient->update([ 'patient_allergies_history' => $texts('allergies') , 'patient_disease_background' => $texts('conditions') , 'patient_medication_history' => $texts('medication_history') ]);
        $this->answerWith($example['result']);

        $response = $this->post($this->draftAddress() , [ 'keyboard_medications_picker' => str_replace("\n" , ',' , $texts('prescribed')) ])->assertOk();

        $this->assertSame($example['payload'] , $this->sentPayload());
        foreach ( [
            'The patient takes metformin, because of "Metformin 1000 mg 1-1-1".' ,
            '"Avonex" is named in the record and contains interferon beta 1a.' ,
            '"Penicillin" names an allergy to penicillin.' ,
            'amoxicillin and penicillin are not the same.' ,
            'amoxicillin belongs to the class penicillins.' ,
            '"Severe renal impairment" names the condition severe renal impairment.' ,
            'severe renal impairment is a kind of renal impairment.' ,
            'The daily dose of metformin in "Metformin 1000 mg 1-1-1" is above the maximum.' ,
            'The rule "Daily dose above the maximum of the product information" matches "Metformin 1000 mg 1-1-1".' ,
            'Daily dose: 3000 mg. Maximum: 2550 mg.' ,
        ] as $text )
        {
            $response->assertSee($text);
        }
    }

    public function test_the_lists_are_those_of_the_contract(): void
    {
        $contract = json_decode(file_get_contents(base_path('ai-service/contracts/medication_v1.json')) , true);

        $this->assertSame($contract['coverage'] , array_keys(MedicationReport::COVERAGE));
        $this->assertSame($contract['severities'] , array_keys(MedicationReport::SEVERITIES));
        $this->assertSame($contract['outcomes'] , MedicationReport::OUTCOMES);
        // The answers to "how often" in the form are the ones that have a code
        $dom    = $this->parsePage($this->openForm());
        $usages = array_map(static fn (DOMElement $input) => $input->getAttribute('value') , iterator_to_array($dom->query('//input[@name="common_drug[0][usage]"]')));
        $this->assertSame([] , array_diff(array_filter($usages) , array_column($contract['usages'] , 'phrase')));
        $this->assertCount(21 , array_filter($usages));
    }

    public function test_the_page_escapes_what_the_service_and_the_clinic_wrote(): void
    {
        $this->patient->update([ 'patient_allergies_history' => '<img src=x onerror=alert(1)>' ]);
        $this->answerWith([ 'outcome' => 'conflict' , 'coverage' => self::coverage('checked' , 'checked' , 'unclear' , 'redacted' , 'checked') , 'findings' => [ $this->finding([ 'title' => '<script>1</script>' , 'explanation' => '"><b>x' , 'sources' => [ [ 'name' => '<i>y' , 'url' => 'https://www.ema.europa.eu/"onclick="x' ] ] ]) ] ]);

        $response = $this->post($this->savedAddress())->assertOk();

        foreach ( [ '<img src=x' , '<script>1' , '"><b>x' , '<i>y' , '"onclick="' ] as $html )
        {
            $response->assertDontSee($html , false);
        }
        $response->assertSee('<script>1</script>')->assertSee('<img src=x onerror=alert(1)>');
    }

    public static function personalData(): array
    {
        return [
            'first name'      => [ 'patient_first_name' , 'Greta' ] ,
            'last name'       => [ 'patient_last_name' , 'Zimmermann' ] ,
            'mobile number'   => [ 'patient_mobile_number' , '0912-555' ] ,
            'phone number'    => [ 'patient_phone_number' , '88-1234' ] ,
            'email'           => [ 'patient_email_address' , 'info (at) lindenhof' ] ,
            'address'         => [ 'patient_address' , 'Lindenhof links' ] ,
            'national number' => [ 'patient_nationality_number' , 'AB-7788' ] ,
            'number of Bale'  => [ 'patient_from_external_platform_id' , '50010' ] ,
        ];
    }

    /** Values that no pattern finds, so they disappear only because they are known */
    #[DataProvider('personalData')]
    public function test_no_known_personal_data_is_sent(string $column , string $value): void
    {
        $this->patient->forceFill([ $column => $value , 'patient_surgery_history' => 'Call '.$value.' after the surgery' ])->save();
        $this->turnClinicalChecksOn();
        $this->fakeAiService();

        $this->post($this->savedAddress())->assertOk();

        $this->assertStringNotContainsString($value , $this->ai_requests[0]->body());
        $surgery = array_values(array_filter($this->sentTexts() , static fn (array $part) => str_contains($part[1] , 'after the surgery')));
        $this->assertCount(1 , $surgery);
        $this->assertTrue($surgery[0][3]);
    }

    public static function birthDays(): array
    {
        return [
            'adult'                    => [ '1980-05-01' , 'adult' ] ,
            '18 today'                 => [ '2008-12-27' , 'adult' ] ,
            '18 tomorrow'              => [ '2008-12-28' , 'child' ] ,
            'not known'                => [ NULL , 'unknown' ] ,
            'in the future'            => [ '2027-01-01' , 'unknown' ] ,
            'a year of the Jalali era' => [ '1359-02-11' , 'unknown' ] ,
            'no date'                  => [ 'May 1980' , 'unknown' ] ,
            'an impossible date'       => [ '1980-02-31' , 'unknown' ] ,
        ];
    }

    #[DataProvider('birthDays')]
    public function test_only_the_kind_of_age_is_sent(?string $birth_day , string $age): void
    {
        $this->patient->update([ 'patient_birth_day' => $birth_day ]);
        $this->turnClinicalChecksOn();
        $this->fakeAiService();

        $this->post($this->savedAddress())->assertOk();

        $this->assertSame($age , $this->sentPayload()['age']);
    }

    public static function recordsThatAreNotSent(): array
    {
        return [
            'no drug'        => [ [ 'keyboard_medications_picker' => '' , 'patient_medication_history' => '' ] , 'There is no medication to check' ] ,
            'very long text' => [ [ 'keyboard_medications_picker' => 'Rebif' , 'patient_surgery_history' => str_repeat('a ' , 130001) ] , 'too long for one check' ] ,
            'too many drugs' => [ [ 'keyboard_medications_picker' => str_repeat('Rebif,' , 41) ] , 'too long for one check' ] ,
            'broken text'    => [ [ 'keyboard_medications_picker' => "Rebif \xC3\x28" ] , 'could not be prepared' ] ,
        ];
    }

    #[DataProvider('recordsThatAreNotSent')]
    public function test_some_records_are_not_sent(array $fields , string $text): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();

        $this->post($this->draftAddress() , $fields)->assertOk()->assertSee($text)->assertDontSee('No rule');

        $this->assertSame([] , $this->ai_requests);
        $this->assertDatabaseCount('activity_logs' , 0);
    }

    public static function accountsWithoutAccess(): array
    {
        return [ 'user' => [ '1' , 403 ] , 'guest' => [ null , 302 ] ];
    }

    #[DataProvider('accountsWithoutAccess')]
    public function test_only_doctors_and_owners_can_check(?string $level , int $status): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $addresses = [ $this->draftAddress() , $this->savedAddress() ];
        $level === null ? auth()->logout() : $this->actingAs($this->createStaffOf($this->clinic_owner , $level));

        foreach ( $addresses as $address )
        {
            $this->post($address , [ 'keyboard_medications_picker' => 'Rebif' ])->assertStatus($status);
        }

        $this->assertSame([] , $this->ai_requests);
    }

    public function test_records_of_another_clinic_are_not_read(): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $own = encryptDecrypt('encrypt' , 101);
        $own_ehr = encryptDecrypt('encrypt' , 401);
        $other_patient = $this->createPatientOf($this->createClinicOwner([ 'id' => 99 ]) , [ 'patient_id' => 201 , 'patient_disease_background' => 'Lepra' ]);
        $this->createEhrOf($other_patient , [ 'EHR_document_id' => 501 ]);

        // With an own id in the form, that the middleware would read before the address
        $this->post($this->draftAddress(201) , [ 'keyboard_medications_picker' => 'Rebif' ])->assertRedirect(route('home'));
        $this->post($this->draftAddress(201) , [ 'keyboard_medications_picker' => 'Rebif' , 'encrypted_patient_id' => $own ])->assertRedirect(route('home'));
        $this->post($this->savedAddress(501))->assertRedirect(route('home'));
        $this->post($this->savedAddress(501) , [ 'encrypted_ehr_id' => $own_ehr ])->assertRedirect(route('home'));

        $this->assertSame([] , $this->ai_requests);
        $this->assertDatabaseCount('activity_logs' , 0);
    }

    public function test_an_ehr_without_its_patient_is_not_checked(): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $this->patient->delete();

        $this->post($this->savedAddress())->assertRedirect(route('home'));

        $this->assertSame([] , $this->ai_requests);
    }

    public function test_opening_an_address_checks_nothing(): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();

        foreach ( [ $this->draftAddress() , $this->savedAddress() ] as $address )
        {
            $this->assertContains($this->get($address)->status() , [ 404 , 405 ]);
        }

        $this->assertSame([] , $this->ai_requests);
        $this->assertDatabaseCount('activity_logs' , 0);
    }

    public static function problemsOfTheService(): array
    {
        return [
            'not running'       => [ static fn (self $test , Request $request) => Http::failedConnection()($request) , 'does not answer at the moment' ] ,
            'no proof'          => [ static fn (self $test , Request $request) => $test->signedAnswer($request , [ 'error' => 'verification_failed' ] , 500) , 'does not answer at the moment' ] ,
            'request refused'   => [ static fn (self $test , Request $request) => $test->signedAnswer($request , [ 'error' => 'too_many_names' ] , 422) , 'did not accept this record' ] ,
            'wrong secret'      => [ static fn (self $test , Request $request) => $test->signedAnswer($request , $test->contentOfAnswer($request) , 200 , [ 'secret' => str_repeat('b2' , 32) ]) , 'does not answer at the moment' ] ,
        ];
    }

    #[DataProvider('problemsOfTheService')]
    public function test_without_an_answer_the_page_says_that_nothing_was_checked(Closure $answer , string $text): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService(fn (Request $request) => $answer($this , $request));

        $this->post($this->draftAddress() , [ 'keyboard_medications_picker' => 'Rebif' ])->assertOk()->assertSee($text)->assertSee('Nothing was checked')->assertSee(AiNotice::TEXT);

        $this->assertDatabaseCount('activity_logs' , 0);
        // Saving does not need the service
        $this->post(route('ehr.store' , encryptDecrypt('encrypt' , 101)) , [ 'encrypted_patient_id' => encryptDecrypt('encrypt' , 101) , 'encrypted_patient_name' => encryptDecrypt('encrypt' , 'Greta Zimmermann') , 'keyboard_medications_picker' => 'Rebif' ])->assertRedirect()->assertSessionMissing('exception');
        $this->assertSame(2 , PatientsEHRDocument::count());
        $this->assertCount(1 , $this->ai_requests);
    }

    public function test_ten_checks_a_minute_are_possible(): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();

        foreach ( range(1 , 5) as $attempt )
        {
            $this->post($this->savedAddress())->assertOk();
            $this->post($this->draftAddress())->assertOk();
        }

        $this->post($this->savedAddress())->assertStatus(429);
        $this->assertCount(10 , $this->ai_requests);
    }

    public function test_a_json_client_gets_the_same_report(): void
    {
        $this->answerWith([ 'outcome' => 'conflict' , 'findings' => [ $this->finding() ] ]);

        $report = $this->post($this->savedAddress() , [ 'client' => 'json' ])->assertOk()->json('data');

        $this->assertSame(AiNotice::TEXT , $report['notice']);
        $this->assertSame('conflict' , $report['report']['outcome']);
        $this->assertSame([ 'Dalfyra = بعد از صبحانه بعد از نهار بعد از شام' , 'Zimmermann has epilepsy' ] , $report['report']['findings'][0]['entries']);
        $this->assertStringNotContainsString(self::AI_SECRET , json_encode($report));
    }

    public function test_the_log_holds_no_clinical_text(): void
    {
        $this->answerWith([ 'outcome' => 'conflict' , 'findings' => [ $this->finding() ] ]);

        $this->post($this->savedAddress())->assertOk();
        $this->post($this->draftAddress() , [ 'keyboard_medications_picker' => "Rebif \xC3\x28" ])->assertOk();

        $log = json_encode($this->log , JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->assertStringContainsString('ehr.check_saved' , $log);
        foreach ( [ 'Zimmermann' , 'epilepsy' , 'seizures' , 'Dalfyra' , 'fampridine' , 'Rebif' , 'Penicillin' ] as $private )
        {
            $this->assertStringNotContainsString($private , $log);
        }
    }

    private function databaseWithoutActivityLog(): array
    {
        return array_map(static fn (string $table) => DB::table($table)->get()->toJson() , [ 'users' , 'patients_general_infos' , 'patients_e_h_r_documents' , 'patients_appointments' , 'financial_transactions' , 'patients_photos' ]);
    }

    private function lastActivity(): array
    {
        $entry = ActivityLog::latest('id')->first();

        return [ $entry->action , $entry->route_name , $entry->entity_type , (int) $entry->entity_id , (int) $entry->clinic_id , (int) $entry->actor_user_id ];
    }
}
