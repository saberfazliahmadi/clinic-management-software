<?php
namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\patients_appointment;
use App\Models\patients_general_info;
use App\Models\User;
use App\Services\AI\AiNotice;
use App\Services\AI\Privacy\ScheduleEntries;
use App\Services\AI\Results\ScheduleReport;
use App\Services\AI\Tasks\ScheduleWords;
use Closure;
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
 * The schedule check: it advises and nothing more. The tests with the real service are in tests/Bridge.
 */
class ScheduleCheckTest extends TestCase
{
    use SubmitsPageForms;
    use FakesAiService;

    private const PAGE   = '/appointments/301/schedule_check' ;
    private const BUTTON = '//button[@id="check_schedule"]' ;

    /** @var User */
    private $clinic_owner ;
    /** @var User */
    private $staff ;
    /** @var patients_general_info */
    private $patient ;
    /** @var patients_appointment */
    private $appointment ;
    /** @var string */
    private $working_directory ;
    /** @var array */
    private $log = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->working_directory = getcwd();
        chdir(public_path());
        $this->travelTo('2026-12-27 09:00:00');
        Http::preventStrayRequests();
        $this->clinic_owner = $this->createClinicOwner([ 'id' => 11 ]);
        $this->staff        = $this->createStaffOf($this->clinic_owner , '1');
        $this->patient      = $this->createPatientOf($this->clinic_owner , [ 'patient_id' => 101 , 'patient_first_name' => 'Greta' , 'patient_last_name' => 'Zimmermann' ]);
        $this->appointment  = $this->createAppointmentOf($this->patient , [ 'appointment_id' => 301 , 'appointment_date' => '2026-12-27' , 'appointment_time' => '10:00' ]);
        $this->actingAs($this->staff);
        Event::listen(MessageLogged::class , function (MessageLogged $log) { $this->log[] = [ $log->message , $log->context ]; });
    }

    public function tearDown(): void
    {
        chdir($this->working_directory);

        parent::tearDown();
    }

    /** Fasting from the evening before until a blood test, which is over before the appointment */
    private static function dayWithFasting(array $fasting = [] , array $more = []): array
    {
        return array_replace_recursive([
            'steps' => [
                2 => $fasting + [ 'kind' => 'fasting' , 'start_day' => '-1' , 'start_time' => '22:00' , 'minimum_minutes' => '480' ] ,
                3 => [ 'kind' => 'blood_test' ] ,
            ] ,
            'relations' => [
                1 => [ 'first' => '2' , 'phrase' => 'directly_before' , 'second' => '3' ] ,
                2 => [ 'first' => '3' , 'phrase' => 'before' , 'second' => '1' ] ,
            ] ,
        ] , $more);
    }

    private static function example(string $name): array
    {
        return self::contract('schedule_answer_v1.json')['examples'][$name];
    }

    private static function contract(string $name): array
    {
        return json_decode(file_get_contents(dirname(__DIR__ , 2).'/ai-service/contracts/'.$name) , true , 512 , JSON_THROW_ON_ERROR);
    }

    private function check(array $fields): TestResponse
    {
        return $this->from(self::PAGE)->post(self::PAGE , $this->asPhpReceives($fields));
    }

    /** Every field of the form, as it is on the page */
    private function sentByTheBrowser(TestResponse $page): array
    {
        $dom    = $this->parsePage($page);
        $form   = $dom->query('//form[@action="'.url(self::PAGE).'" and @method="post"]')->item(0);
        $fields = [];
        foreach ( $dom->query('.//input[@name]' , $form) as $input )
        {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        foreach ( $dom->query('.//select[@name]' , $form) as $select )
        {
            $option                                = $dom->query('.//option[@selected]' , $select)->item(0) ?? $dom->query('.//option' , $select)->item(0);
            $fields[$select->getAttribute('name')] = $option->getAttribute('value');
        }

        return $fields;
    }

    private function answerWith(array $result , array $trace = []): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService(function (Request $request) use ($result , $trace)
        {
            $answer           = $this->contentOfAnswer($request);
            $answer['result'] = $result + $answer['result'];
            $answer['trace']  = $trace ?: $answer['trace'];
            return $this->signedAnswer($request , $answer);
        });
    }

    private function sentPayload(): array
    {
        $this->assertCount(1 , $this->ai_requests);

        return json_decode($this->ai_requests[0]->body() , true)['payload'];
    }

    private function databaseWithoutActivityLog(): array
    {
        $tables = array_diff(array_column(DB::select("select name from sqlite_master where type = 'table'") , 'name') , [ 'activity_logs' , 'sqlite_sequence' ]);
        return array_map(static fn (string $table) => DB::table($table)->get()->toArray() , array_combine($tables , $tables));
    }

    public static function switchesThatAreOff(): array
    {
        return [
            'both, as after an update' => [ [ 'enabled' => false , 'clinical_checks' => false ] ] ,
            'only the connection'      => [ [ 'clinical_checks' => false ] ] ,
            'an unclear value'         => [ [ 'clinical_checks' => 'perhaps' ] ] ,
            'only the checks'          => [ [ 'enabled' => false , 'clinical_checks' => true ] ] ,
        ];
    }

    #[DataProvider('switchesThatAreOff')]
    public function test_without_both_switches_there_is_no_link_no_form_and_no_request(array $settings): void
    {
        $this->turnAiOn($settings);
        Http::fake();

        $this->get('/home')->assertOk()->assertDontSee('schedule_check');
        $this->get(self::PAGE)->assertOk()->assertSee('The schedule check is turned off on this server.')->assertDontSee('id="check_schedule"' , false);
        $this->check(self::dayWithFasting())->assertOk()->assertSee('Nothing was checked')->assertSee('The schedule check is turned off on this server.');

        Http::assertNothingSent();
        $this->assertSame(0 , ActivityLog::count());
    }

    public static function pagesWithAppointments(): array
    {
        return [
            'header'         => [ '/home' , '//*[@id="today_turn_res"]' ] ,
            'list of a date' => [ '/appointments/show?show_all_appointments_on_this_date=2026-12-27' , '//*[@role="main"]' ] ,
            'patient'        => [ '/patients/{patient}/edit' , '//*[@id="more_appointment"]' ] ,
        ];
    }

    #[DataProvider('pagesWithAppointments')]
    public function test_only_waiting_appointments_have_a_link_to_the_check(string $page , string $part_of_page): void
    {
        $this->createAppointmentOf($this->patient , [ 'appointment_id' => 302 , 'appointment_date' => '2026-12-27' , 'appointment_time' => '10:30' , 'appointment_canceling_status' => 't' ]);
        $this->createAppointmentOf($this->patient , [ 'appointment_id' => 303 , 'appointment_date' => '2026-12-27' , 'appointment_time' => '11:00' , 'appointment_status' => '0' , 'appointment_status_unique' => '1' ]);
        $this->turnClinicalChecksOn();

        $dom = $this->parsePage($this->get(str_replace('{patient}' , encryptDecrypt('encrypt' , 101) , $page))->assertOk());

        $links = [];
        foreach ( $dom->query($part_of_page.'//a[contains(@href , "schedule_check")]') as $link )
        {
            $links[] = $link->getAttribute('href');
        }
        $this->assertSame([ url(self::PAGE) ] , $links);
        // The buttons that were there before
        $this->assertSame(1 , $dom->query($part_of_page.'//button[contains(@formaction , "/301/cancel")]')->length);
        $this->assertSame(1 , $dom->query($part_of_page.'//button[contains(@formaction , "/302/restore")]')->length);
    }

    public function test_opening_the_page_checks_nothing(): void
    {
        $this->turnClinicalChecksOn();
        $before = $this->databaseWithoutActivityLog();

        $response = $this->get(self::PAGE);

        $response->assertOk()->assertSee('Greta Zimmermann')->assertSee('2026-12-27 10:00')->assertSee(AiNotice::TEXT)->assertDontSee('check_outcome');
        $this->assertSame(1 , $this->parsePage($response)->query(self::BUTTON)->length);
        Http::assertNothingSent();
        $this->assertSame(0 , ActivityLog::count());
        $this->assertEquals($before , $this->databaseWithoutActivityLog());
    }

    public function test_only_numbers_and_codes_are_sent(): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();

        $this->check(self::dayWithFasting([ 'end_day' => '0' , 'end_time' => '06:30' ] , [ 'steps' => [ 1 => [ 'end_day' => '0' , 'end_time' => '10:20' , 'minimum_minutes' => '20' ] ] ]))->assertOk();

        $this->assertSame([
            'steps' => [
                [ 'id' => 1 , 'starts_at' => 600  , 'ends_at' => 620  , 'minimum_minutes' => 20 ] ,
                [ 'id' => 2 , 'starts_at' => -120 , 'ends_at' => 390  , 'minimum_minutes' => 480 ] ,
                [ 'id' => 3 , 'starts_at' => null , 'ends_at' => null , 'minimum_minutes' => null ] ,
            ] ,
            'relations' => [
                [ 'id' => 1 , 'first' => 2 , 'second' => 3 , 'allowed' => [ 'meets' ] ] ,
                [ 'id' => 2 , 'first' => 3 , 'second' => 1 , 'allowed' => [ 'before' , 'meets' ] ] ,
            ] ,
        ] , $this->sentPayload());
        $this->assertRequestIsSigned($this->ai_requests[0] , 11);
        // Not even what kind of step it is, or on which day
        foreach ( [ 'Greta' , 'Zimmermann' , 'fasting' , 'blood' , '2026' , '301' , '101' , (string) $this->patient->patient_mobile_number ] as $private )
        {
            $this->assertStringNotContainsStringIgnoringCase($private , json_encode($this->sentPayload()));
        }
    }

    public function test_a_schedule_is_shown_with_dates_and_nothing_is_saved(): void
    {
        $this->answerWith(self::example('schedule_found')['result']);
        $before = $this->databaseWithoutActivityLog();

        $response = $this->check(self::dayWithFasting());

        $this->assertSame(self::example('schedule_found')['payload'] , $this->sentPayload());
        $response->assertOk()->assertSee('One possible schedule was found')->assertSee(AiNotice::TEXT);
        $rows = [];
        foreach ( $this->parsePage($response)->query('//table[@id="schedule"]/tbody/tr') as $row )
        {
            $rows[] = preg_replace('/\s+/' , ' ' , trim($row->textContent));
        }
        // In the order of the day. Only the times of the clinic are called given
        $this->assertSame([
            'Step 2 (Fasting) 2026-12-26 22:00 (given) 2026-12-27 06:00' ,
            'Step 3 (Blood test) 2026-12-27 06:00 2026-12-27 06:15' ,
            'Step 1 (Appointment) 2026-12-27 10:00 (given) 2026-12-27 10:15' ,
        ] , $rows);
        $response->assertSee('Step 2 (Fasting) takes at least 8 h: duration not checked');
        $response->assertSee('verify_signature');

        $this->assertEquals($before , $this->databaseWithoutActivityLog());
        $this->assertSame([ [ 11 , $this->staff->id , 'appointment.check_schedule' , 'appointments.schedule_check.run' , 'Appointment' , 301 ] ] , ActivityLog::all()->map(static fn (ActivityLog $entry) =>
            [ $entry->clinic_id , $entry->actor_user_id , $entry->action , $entry->route_name , $entry->entity_type , $entry->entity_id ])->all());
    }

    public function test_the_form_keeps_what_was_checked(): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $first = $this->check(self::dayWithFasting());

        // The browser sends the same form again
        $this->ai_requests = [];
        $this->check($this->sentByTheBrowser($first))->assertOk();

        $this->assertSame(self::example('schedule_found')['payload'] , $this->sentPayload());
    }

    public function test_a_conflict_through_other_steps_is_shown_with_its_entries_and_reasons(): void
    {
        $this->answerWith(self::example('conflict')['result']);

        $response = $this->check([
            'steps' => [
                2 => [ 'kind' => 'fasting' ] , 3 => [ 'kind' => 'blood_test' ] , 4 => [ 'kind' => 'medication' ] , 5 => [ 'kind' => 'infusion' , 'minimum_minutes' => '30' ] ,
            ] ,
            'relations' => [
                1 => [ 'first' => '2' , 'phrase' => 'before' , 'second' => '3' ] ,
                2 => [ 'first' => '3' , 'phrase' => 'before' , 'second' => '4' ] ,
                3 => [ 'first' => '5' , 'phrase' => 'after'  , 'second' => '1' ] ,
                4 => [ 'first' => '4' , 'phrase' => 'before' , 'second' => '5' ] ,
                5 => [ 'first' => '5' , 'phrase' => 'before' , 'second' => '2' ] ,
            ] ,
        ]);

        $this->assertSame(self::example('conflict')['payload'] , $this->sentPayload());
        $response->assertOk()->assertSee('These entries can not all be true')->assertDontSee('id="schedule"' , false);
        $lines = fn (string $list) => array_map(static fn ($line) => trim($line->textContent) , iterator_to_array($this->parsePage($response)->query('//*[@id="'.$list.'"]/li')));
        $this->assertSame([
            'Step 2 (Fasting) ends before or exactly at the start of Step 3 (Blood test)' ,
            'Step 3 (Blood test) ends before or exactly at the start of Step 4 (Taking a medication)' ,
            'Step 4 (Taking a medication) ends before or exactly at the start of Step 5 (Infusion)' ,
            'Step 5 (Infusion) ends before or exactly at the start of Step 2 (Fasting)' ,
        ] , $lines('conflict_entries'));
        $this->assertSame([
            'Because of Step 3 (Blood test): Step 2 (Fasting) ends some time before the start of Step 4 (Taking a medication)' ,
            'Because of Step 5 (Infusion): no order of Step 2 (Fasting) and Step 4 (Taking a medication) is possible' ,
        ] , $lines('conflict_reasons'));
        $response->assertSee('If you leave out any one of them, the others of this list fit together.');
        $response->assertSee('Step 5 (Infusion) takes at least 30 min: duration not checked');
        $this->assertSame(1 , ActivityLog::count());
    }

    public function test_a_conflict_of_clock_times_names_them(): void
    {
        $this->answerWith(self::example('conflict_of_times')['result']);

        $response = $this->check([
            'steps'     => [ 2 => [ 'kind' => 'fasting' , 'start_day' => '-1' , 'start_time' => '23:00' , 'minimum_minutes' => '480' ] , 3 => [ 'kind' => 'blood_test' , 'start_day' => '0' , 'start_time' => '06:30' ] ] ,
            'relations' => [ 1 => [ 'first' => '2' , 'phrase' => 'before' , 'second' => '3' ] , 2 => [ 'first' => '3' , 'phrase' => 'before' , 'second' => '1' ] ] ,
        ]);

        $this->assertSame(self::example('conflict_of_times')['payload'] , $this->sentPayload());
        $response->assertSeeInOrder([
            'Step 2 (Fasting) starts at 2026-12-26 23:00' , 'Step 2 (Fasting) takes at least 8 h' , 'Step 3 (Blood test) starts at 2026-12-27 06:30' , 'Step 2 (Fasting) ends before or exactly at the start of Step 3 (Blood test)' ,
        ]);
        $response->assertSee('Step 2 (Fasting) takes at least 8 h: too short')->assertDontSee('conflict_reasons');
    }

    public function test_a_conflict_that_can_be_smaller_is_not_called_the_smallest(): void
    {
        $result = self::example('conflict_of_times')['result'];
        $result['conflict']['is_minimal'] = false;
        $this->answerWith($result);

        $this->check([
            'steps'     => [ 2 => [ 'kind' => 'fasting' , 'start_day' => '-1' , 'start_time' => '23:00' , 'minimum_minutes' => '480' ] , 3 => [ 'kind' => 'blood_test' , 'start_day' => '0' , 'start_time' => '06:30' ] ] ,
            'relations' => [ 1 => [ 'first' => '2' , 'phrase' => 'before' , 'second' => '3' ] , 2 => [ 'first' => '3' , 'phrase' => 'before' , 'second' => '1' ] ] ,
        ])->assertSee('These entries can not all be true')->assertDontSee('If you leave out any one of them')->assertSee('Perhaps not all of them are needed for the conflict.');
    }

    public function test_an_undecided_check_is_neither_a_schedule_nor_a_conflict(): void
    {
        $this->answerWith([ 'outcome' => 'undecided' ]);

        $this->check(self::dayWithFasting())->assertOk()->assertSee('The check could not decide')->assertDontSee('id="schedule"' , false)->assertDontSee('conflict_entries')->assertSee('duration not checked');
    }

    public static function answersThatAreNotUsed(): array
    {
        $found    = static fn (Closure $change) => [ 'schedule_found' , $change ];
        $conflict = static fn (Closure $change) => [ 'conflict_of_times' , $change ];

        return [
            'an unknown outcome'               => $found(static function (array &$result) { $result['outcome'] = 'safe'; }) ,
            'no outcome'                       => $found(static function (array &$result) { unset($result['outcome']); }) ,
            'a schedule that is called undecided' => $found(static function (array &$result) { $result['outcome'] = 'undecided'; }) ,
            'a schedule with a conflict'       => $found(static function (array &$result) { $result['conflict'] = self::example('conflict_of_times')['result']['conflict']; }) ,
            'no schedule'                      => $found(static function (array &$result) { $result['schedule'] = null; }) ,
            'a missing step'                   => $found(static function (array &$result) { array_pop($result['schedule']); }) ,
            'a step twice'                     => $found(static function (array &$result) { $result['schedule'][] = $result['schedule'][2]; }) ,
            'an unknown step'                  => $found(static function (array &$result) { $result['schedule'][2]['step'] = 9; }) ,
            'another start of the appointment' => $found(static function (array &$result) { $result['schedule'][0] = [ 'step' => 1 , 'starts_at' => 660 , 'ends_at' => 675 ]; }) ,
            'a step that is too short'         => $found(static function (array &$result) { $result['schedule'][1]['ends_at'] = $result['schedule'][2]['starts_at'] = 359; }) ,
            'a gap that is not allowed'        => $found(static function (array &$result) { $result['schedule'][2]['starts_at'] = 361; }) ,
            'the wrong order'                  => $found(static function (array &$result) { $result['schedule'][2]['ends_at'] = 601; }) ,
            'a step that ends at its start'    => $found(static function (array &$result) { $result['schedule'][2] = [ 'step' => 3 , 'starts_at' => 360 , 'ends_at' => 360 ]; }) ,
            'times that are texts'             => $found(static function (array &$result) { $result['schedule'][2]['ends_at'] = '375'; }) ,
            'a length that is left out'        => $found(static function (array &$result) { $result['durations'] = []; }) ,
            'a length of another step'         => $found(static function (array &$result) { $result['durations'][0]['step'] = 3; }) ,
            'an unknown status of a length'    => $found(static function (array &$result) { $result['durations'][0]['status'] = 'fine'; }) ,
            'too short but possible'           => $found(static function (array &$result) { $result['durations'][0]['status'] = 'too_short'; }) ,
            'a conflict without entries'       => $conflict(static function (array &$result) { $result['conflict']['entries'] = []; }) ,
            'a conflict of one entry'          => $conflict(static function (array &$result) { $result['conflict']['entries'] = [ [ 'kind' => 'minimum_minutes' , 'number' => 2 ] ]; }) ,
            'an entry twice'                   => $conflict(static function (array &$result) { $result['conflict']['entries'][] = $result['conflict']['entries'][0]; }) ,
            'a relation that was not sent'     => $conflict(static function (array &$result) { $result['conflict']['entries'][3]['number'] = 3; }) ,
            'a time that was not sent'         => $conflict(static function (array &$result) { $result['conflict']['entries'][0]['kind'] = 'ends_at'; }) ,
            'an unknown kind of entry'         => $conflict(static function (array &$result) { $result['conflict']['entries'][0]['kind'] = 'patient'; }) ,
            'no word about the size'           => $conflict(static function (array &$result) { unset($result['conflict']['is_minimal']); }) ,
            'an unknown method'                => $conflict(static function (array &$result) { $result['conflict']['found_by'] = 'guess'; }) ,
            'a reason with an unknown step'    => $conflict(static function (array &$result) { $result['conflict']['found_by'] = 'path_consistency'; $result['conflict']['reasons'] = [ [ 'first' => 1 , 'via' => 9 , 'second' => 2 , 'allowed' => [] ] ]; }) ,
            'a reason with free text'          => $conflict(static function (array &$result) { $result['conflict']['found_by'] = 'path_consistency'; $result['conflict']['reasons'] = [ [ 'first' => 1 , 'via' => 3 , 'second' => 2 , 'allowed' => [ 'take it' ] ] ]; }) ,
            'reasons of the search'            => $conflict(static function (array &$result) { $result['conflict']['reasons'] = [ [ 'first' => 1 , 'via' => 3 , 'second' => 2 , 'allowed' => [] ] ]; }) ,
            'long enough in its own conflict'  => $conflict(static function (array &$result) { $result['durations'][0]['status'] = 'long_enough'; }) ,
            'free text in the trace'           => [ 'schedule_found' , static function () {} , [ 'steps' => [ [ 'name' => 'report' , 'status' => 'ok' , 'duration_ms' => 1 , 'details' => [ 'note' => 'see the patient' ] ] ] ] ] ,
        ];
    }

    #[DataProvider('answersThatAreNotUsed')]
    public function test_an_answer_that_does_not_fit_is_not_used(string $example , Closure $change , array $trace = []): void
    {
        $result = self::example($example)['result'];
        $change($result);
        $this->answerWith($result , $trace);

        $response = $this->check($example === 'schedule_found' ? self::dayWithFasting() : [
            'steps'     => [ 2 => [ 'kind' => 'fasting' , 'start_day' => '-1' , 'start_time' => '23:00' , 'minimum_minutes' => '480' ] , 3 => [ 'kind' => 'blood_test' , 'start_day' => '0' , 'start_time' => '06:30' ] ] ,
            'relations' => [ 1 => [ 'first' => '2' , 'phrase' => 'before' , 'second' => '3' ] , 2 => [ 'first' => '3' , 'phrase' => 'before' , 'second' => '1' ] ] ,
        ]);

        $response->assertOk()->assertSee('Nothing was checked')->assertSee('could not be used');
        $this->assertSame(0 , ActivityLog::count());
    }

    /** The clock times of a step say it, so Laravel does not need the service for this */
    public function test_a_known_length_has_to_be_reported_as_it_is(): void
    {
        $result = self::example('schedule_found')['result'];
        $this->answerWith($result);
        $this->check(self::dayWithFasting([ 'end_day' => '0' , 'end_time' => '06:00' ]))->assertSee('could not be used');

        $result['durations'][0]['status'] = 'long_enough';
        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->answerWith($result);
        $this->check(self::dayWithFasting([ 'end_day' => '0' , 'end_time' => '06:00' ]))->assertSee('takes at least 8 h: long enough');
    }

    public static function formsWithMistakes(): array
    {
        $relation = static fn (array $changes) => [ 'relations' => [ 1 => $changes ] ];
        $step     = static fn (array $changes) => [ 'steps' => [ 2 => $changes ] ];

        return [
            'an unknown kind'                => [ $step([ 'kind' => 'surgery' ]) , 'steps.2.kind' ] ,
            'the appointment a second time'  => [ $step([ 'kind' => 'appointment' ]) , 'steps.2.kind' ] ,
            'a time that is none'            => [ $step([ 'start_time' => '25:00' ]) , 'steps.2.start_time' ] ,
            'another day'                    => [ $step([ 'start_day' => '2' ]) , 'steps.2.start_day' ] ,
            'a length of zero'               => [ $step([ 'minimum_minutes' => '0' ]) , 'steps.2.minimum_minutes' ] ,
            'a length of three days'         => [ $step([ 'minimum_minutes' => '4320' ]) , 'steps.2.minimum_minutes' ] ,
            'a length with a unit'           => [ $step([ 'minimum_minutes' => '8 hours' ]) , 'steps.2.minimum_minutes' ] ,
            'times without a kind'           => [ $step([ 'kind' => '' ]) , 'steps.2.kind' ] ,
            'an unknown phrase'              => [ $relation([ 'phrase' => 'is healthier than' ]) , 'relations.1.phrase' ] ,
            'a relation without its phrase'  => [ $relation([ 'phrase' => '' ]) , 'relations.1' ] ,
            'a relation without its end'     => [ $relation([ 'second' => '' ]) , 'relations.1' ] ,
            'a relation to an empty step'    => [ $relation([ 'second' => '6' ]) , 'relations.1' ] ,
            'a relation to a missing step'   => [ $relation([ 'second' => '12' ]) , 'relations.1.second' ] ,
            'a relation to itself'           => [ $relation([ 'second' => '2' ]) , 'relations.1' ] ,
            'another start of the visit'     => [ [ 'steps' => [ 1 => [ 'start_time' => '09:00' ] ] ] , 'steps.1' ] ,
            'more steps than the form has'   => [ [ 'steps' => [ 8 => [ 'kind' => 'other' ] ] ] , 'steps' ] ,
            'more relations than it has'     => [ [ 'relations' => [ 9 => [ 'first' => '1' , 'phrase' => 'before' , 'second' => '2' ] ] ] , 'relations' ] ,
            'a list instead of a value'      => [ $step([ 'kind' => [ 'fasting' ] ]) , 'steps.2.kind' ] ,
        ];
    }

    #[DataProvider('formsWithMistakes')]
    public function test_a_form_with_a_mistake_is_not_sent(array $more , string $field): void
    {
        $this->turnClinicalChecksOn();

        $response = $this->check(self::dayWithFasting([] , $more));

        $response->assertRedirect(self::PAGE)->assertSessionHasErrors([ $field ]);
        Http::assertNothingSent();
        $this->assertSame(0 , ActivityLog::count());
        // The other entries are still there
        $this->assertStringContainsString('value="blood_test" selected' , $this->get(self::PAGE)->getContent());
    }

    public static function formsWithoutAQuestion(): array
    {
        return [
            'empty'                        => [ [] ] ,
            'only a step'                  => [ [ 'steps' => [ 2 => [ 'kind' => 'fasting' ] ] ] ] ,
            'rows that were never touched' => [ [ 'steps' => [ 2 => [ 'kind' => '' , 'start_day' => '0' , 'start_time' => '' , 'end_day' => '0' , 'end_time' => '' , 'minimum_minutes' => '' ] ] , 'relations' => [ 1 => [ 'first' => '' , 'phrase' => '' , 'second' => '' ] ] ] ] ,
        ];
    }

    #[DataProvider('formsWithoutAQuestion')]
    public function test_a_form_without_a_question_is_not_sent(array $fields): void
    {
        $this->turnClinicalChecksOn();

        $this->check($fields)->assertRedirect(self::PAGE)->assertSessionHasErrors([ 'relations' => 'Please say how at least two steps belong together, or how long a step has to be.' ]);

        Http::assertNothingSent();
    }

    public function test_the_empty_form_of_the_page_says_what_is_missing(): void
    {
        $this->turnClinicalChecksOn();

        $this->check($this->sentByTheBrowser($this->get(self::PAGE)))->assertRedirect(self::PAGE)->assertSessionHasErrors([ 'relations' ]);
    }

    public static function appointmentsWithoutATime(): array
    {
        return [
            'no time'         => [ [ 'appointment_time' => NULL ] ] ,
            'no real time'    => [ [ 'appointment_time' => '24:00' ] ] ,
            'no real date'    => [ [ 'appointment_date' => '2026-02-30' ] ] ,
            'another calendar text' => [ [ 'appointment_date' => 'soon' ] ] ,
        ];
    }

    #[DataProvider('appointmentsWithoutATime')]
    public function test_an_old_appointment_without_a_usable_time_is_not_sent(array $attributes): void
    {
        $this->turnClinicalChecksOn();
        $this->appointment->forceFill($attributes)->save();

        $this->get(self::PAGE)->assertOk()->assertSee('This appointment has no valid date and time')->assertDontSee('id="check_schedule"' , false);
        $this->check(self::dayWithFasting())->assertOk()->assertSee('Nothing was checked')->assertSee('This appointment has no valid date and time');

        Http::assertNothingSent();
    }

    public static function accounts(): array
    {
        return [
            'guest'          => [ null , 302 ] ,
            'level 0'        => [ '0' , 403 ] ,
            'reception'      => [ '1' , 200 ] ,
            'doctor'         => [ '2' , 200 ] ,
        ];
    }

    #[DataProvider('accounts')]
    public function test_everybody_who_books_appointments_can_check(?string $level , int $status): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $level === null ? auth()->logout() : $this->actingAs($this->createStaffOf($this->clinic_owner , $level));

        $this->assertSame($status , $this->get(self::PAGE)->getStatusCode());
        $this->assertSame($status , $this->check(self::dayWithFasting())->getStatusCode());
        $this->assertCount($status === 200 ? 1 : 0 , $this->ai_requests);
    }

    public function test_appointments_of_another_clinic_do_not_exist(): void
    {
        $this->turnClinicalChecksOn();
        $other_patient = $this->createPatientOf($this->createClinicOwner([ 'id' => 22 ]) , [ 'patient_id' => 202 , 'patient_last_name' => 'Fremd' ]);
        $this->createAppointmentOf($other_patient , [ 'appointment_id' => 402 , 'appointment_date' => '2026-12-27' , 'appointment_time' => '10:00' ]);
        $address = '/appointments/402/schedule_check';

        $this->get($address)->assertRedirect(route('home'));
        $this->post($address , self::dayWithFasting())->assertRedirect(route('home'));
        // The middleware reads the field of the form before the address
        $this->post($address , self::dayWithFasting() + [ 'appointment_id' => 301 ])->assertRedirect(route('home'));
        $this->get($address.'?appointment_id=301')->assertRedirect(route('home'));

        Http::assertNothingSent();
        $this->assertSame(0 , ActivityLog::count());
    }

    public function test_a_field_with_another_id_does_not_change_which_appointment_is_checked(): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $this->createAppointmentOf($this->patient , [ 'appointment_id' => 302 , 'appointment_date' => '2026-12-27' , 'appointment_time' => '15:00' ]);

        $this->check(self::dayWithFasting() + [ 'appointment_id' => '302' ])->assertOk();

        $this->assertSame(600 , $this->sentPayload()['steps'][0]['starts_at']);
        $this->assertSame([ 301 ] , ActivityLog::pluck('entity_id')->all());
    }

    public function test_a_deleted_appointment_is_not_checked(): void
    {
        $this->turnClinicalChecksOn();
        $this->appointment->delete();

        $this->get(self::PAGE)->assertRedirect(route('home'));
        $this->post(self::PAGE , self::dayWithFasting())->assertRedirect(route('home'));

        Http::assertNothingSent();
    }

    public static function problemsOfTheService(): array
    {
        return [
            'stopped'              => [ static fn (self $test , Request $request) => Http::failedConnection()($request) , 'does not answer at the moment' ] ,
            'an unsigned answer'   => [ static fn (self $test , Request $request) => Http::response('{}') , 'does not answer at the moment' ] ,
            'an error'             => [ static fn (self $test , Request $request) => $test->signedAnswer($request , [ 'error' => 'verification_failed' ] , 500) , 'does not answer at the moment' ] ,
            'entries not accepted' => [ static fn (self $test , Request $request) => $test->signedAnswer($request , [ 'error' => 'invalid_request' ] , 422) , 'did not accept these entries' ] ,
        ];
    }

    #[DataProvider('problemsOfTheService')]
    public function test_without_an_answer_the_page_says_that_nothing_was_checked(Closure $answer , string $text): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService(fn (Request $request) => $answer($this , $request));

        $response = $this->check(self::dayWithFasting());

        $response->assertOk()->assertSee('Nothing was checked')->assertSee($text)->assertSee(AiNotice::TEXT);
        // Nothing has to be typed again
        $this->assertStringContainsString('value="blood_test" selected' , $response->getContent());
        $this->assertSame(0 , ActivityLog::count());
        // The work with the appointment goes on
        $this->patch('/appointments/301/cancel')->assertSessionHas('success_message' , 'The Selected Appointment Successfully Canceled');
        $this->assertTrue($this->appointment->refresh()->isCanceled());
    }

    public function test_ten_checks_a_minute_are_possible(): void
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $this->actingAs($this->createStaffOf($this->clinic_owner , '2'));
        for ( $number = 1 ; $number <= 10 ; $number++ )
        {
            $this->check(self::dayWithFasting())->assertOk();
        }

        $this->check(self::dayWithFasting())->assertStatus(429);
        $this->assertCount(10 , $this->ai_requests);
        // The page and the medication check do not share this limit
        $this->get(self::PAGE)->assertOk();
        $this->post(route('ehr.check_draft' , encryptDecrypt('encrypt' , 101)) , [ 'keyboard_medications_picker' => 'Rebif' ])->assertOk();
    }

    public function test_a_json_client_gets_the_same_report(): void
    {
        $this->answerWith(self::example('schedule_found')['result']);

        $response = $this->postJson(self::PAGE.'?client=json' , self::dayWithFasting())->assertOk();

        $response->assertJsonPath('data.notice' , AiNotice::TEXT)->assertJsonPath('data.report.outcome' , 'schedule_found')->assertJsonPath('data.report.schedule.0.starts_at' , '2026-12-26 22:00');
    }

    public function test_the_log_holds_no_entry_of_the_form(): void
    {
        $this->answerWith([ 'outcome' => 'safe' ]);

        $this->check(self::dayWithFasting());

        $log = json_encode($this->log);
        $this->assertStringContainsString('invalid_answer' , $log);
        foreach ( [ 'Zimmermann' , 'fasting' , '22:00' , 'directly_before' , self::AI_SECRET ] as $private )
        {
            $this->assertStringNotContainsString($private , $log);
        }
    }

    public function test_the_lists_are_those_of_the_contract(): void
    {
        $contract = self::contract('schedule_v1.json');

        $this->assertSame($contract['outcomes'] , ScheduleReport::OUTCOMES);
        $this->assertSame($contract['durations'] , array_keys(ScheduleReport::DURATIONS));
        $this->assertSame($contract['entries'] , ScheduleReport::ENTRIES);
        $this->assertSame($contract['found_by'] , ScheduleReport::FOUND_BY);
        $this->assertSame(array_keys($contract['relations']) , array_keys(ScheduleWords::RELATIONS));
        $this->assertSame($contract['phrases'] , array_column(array_map(static fn (string $code , array $phrase) => [ $code , $phrase[1] ] , array_keys(ScheduleWords::PHRASES) , ScheduleWords::PHRASES) , 1 , 0));
        $this->assertLessThanOrEqual($contract['max_steps'] , ScheduleWords::STEPS_OF_THE_FORM);
        $this->assertLessThanOrEqual($contract['max_relations'] , ScheduleWords::RELATIONS_OF_THE_FORM);
        foreach ( $contract['relations'] as $name => [ $first , $second ] )
        {
            $this->assertSame($name , ScheduleWords::relationBetween($first , $second));
        }
    }

    public function test_only_known_codes_can_be_put_into_the_payload(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ScheduleEntries::of('2026-12-27' , '10:00' , [ 2 => [ 'kind' => 'Greta Zimmermann' , 'starts_at' => null , 'ends_at' => null , 'minimum_minutes' => null ] ] , []);
    }
}
