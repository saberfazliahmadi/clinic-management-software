<?php
namespace Tests\Feature;

use App\Models\financial_transaction;
use App\Models\GuidelineEntry;
use App\Models\patients_appointment;
use App\Models\patients_general_info;
use App\Models\User;
use AppEHR\Models\PatientsEHRDocument;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FakesAiService;
use Tests\GuidelineFixtures;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class StateChangingRequestsTest extends TestCase
{
    use SubmitsPageForms;
    use FakesAiService;
    use GuidelineFixtures;

    /** @var User */
    private $clinic_owner ;
    /** @var patients_general_info */
    private $patient ;
    /** @var patients_appointment */
    private $appointment ;
    /** @var patients_appointment */
    private $canceled_appointment ;
    /** @var financial_transaction */
    private $received_payment ;
    /** @var financial_transaction */
    private $paid_payment ;
    /** @var PatientsEHRDocument */
    private $ehr_document ;
    /** @var GuidelineEntry */
    private $guideline_entry ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner         = $this->createClinicOwner();
        $this->patient              = $this->createPatientOf($this->clinic_owner);
        $this->appointment          = $this->createAppointmentOf($this->patient , [ 'appointment_time' => '10:00' ]);
        $this->canceled_appointment = $this->createAppointmentOf($this->patient , [ 'appointment_time' => '10:30' , 'appointment_canceling_status' => 't' ]);
        $this->received_payment     = $this->createPaymentOf($this->patient , '+');
        $this->paid_payment         = $this->createPaymentOf($this->patient , '-');
        $this->actingAs($this->clinic_owner);
        $this->ehr_document         = PatientsEHRDocument::create([
            'EHR_document_patient_related_id'          => $this->patient->patient_id ,
            'EHR_document_dr_related_id'               => $this->clinic_owner->id ,
            'EHR_document_prescribed_next_appointment' => 'Two weeks,' ,
        ]);

        $this->fakeGuidelineDisk();
        $this->guideline_entry      = $this->createEntryOf($this->createGuidelineOf($this->clinic_owner));

        // A message to the patient could be sent if the request was accepted
        Mail::fake();
        Http::fake();
        config([ 'mail.from.address' => 'clinic@clinic.test' , 'services.kavenegar.api_key' => 'sms-key-55555' ]);
        $this->turnClinicalChecksOn();
    }

    #[DataProvider('addressesOfActions')]
    public function test_a_get_request_changes_nothing(string $address)
    {
        $response = $this->get($this->fillIds($address));

        $this->assertContains($response->getStatusCode() , [ 404 , 405 ]);
        $this->assertNothingChanged();
    }

    public static function addressesOfActions(): array
    {
        return [
            'send patient'                 => [ '/send_patient_to_doctor_room?send_patient_to_doctors_room=true&appointment_id={appointment}' ] ,
            'delete patient'               => [ '/patients/{patient}' ] ,
            'delete patient, old link'     => [ '/patients/{patient}/destroy' ] ,
            'delete appointment'           => [ '/appointments/{appointment}' ] ,
            'delete appointment, old link' => [ '/appointments/{appointment}/destroy' ] ,
            'cancel appointment'           => [ '/appointments/{appointment}/cancel' ] ,
            'restore appointment'          => [ '/appointments/{canceled_appointment}/restore' ] ,
            'delete payment'               => [ '/financial/{payment}' ] ,
            'delete payment, old link'     => [ '/financial/{payment}/destroy' ] ,
            'send message to patient'      => [ '/ehr/{ehr}/send_message?channel=sms' ] ,
            'test the AI connection'       => [ '/ai/connection-test' ] ,
            'run an AI example'            => [ '/ai/inspector/medication' ] ,
            'check a draft'                => [ '/ehr/{patient}/check_draft?keyboard_medications_picker=Rebif' ] ,
            'check a saved EHR'            => [ '/ehr/{ehr}/check_saved' ] ,
            'check a photo'                => [ '/ehr/photo/{photo}/check' ] ,
            'read a guideline'             => [ '/guidelines/{guideline}/extract' ] ,
            'delete a guideline, by name'  => [ '/guidelines/{guideline}/destroy' ] ,
            'confirm a passage'            => [ '/guidelines/{guideline}/entries/{entry}/confirm?review_round=1' ] ,
            'change a passage'             => [ '/guidelines/{guideline}/entries/{entry}/refine?review_round=1&text=x&kind=dose&population=adult' ] ,
            'reject a passage'             => [ '/guidelines/{guideline}/entries/{entry}/reject?review_round=1' ] ,
        ];
    }

    public function test_no_action_that_changes_data_has_a_get_route()
    {
        $checked_actions = 0 ;
        foreach ( Route::getRoutes() as $route )
        {
            if( preg_match('/^(store|update|destroy|cancel|restore|send|test|check|extract|confirm|refine|reject|ifUserClick)/i' , $route->getActionMethod()) )
            {
                $this->assertNotContains('GET' , $route->methods() , $route->uri());
                $checked_actions++ ;
            }
        }
        $this->assertGreaterThanOrEqual(20 , $checked_actions);
    }

    #[DataProvider('actions')]
    public function test_a_request_without_a_csrf_token_changes_nothing(string $method , string $address , array $fields = [])
    {
        $this->checkCsrfTokens();

        $response = $this->call($method , $this->fillIds($address) , array_map([ $this , 'fillIds' ] , $fields));

        $response->assertStatus(419);
        $this->assertNothingChanged();
    }

    public static function actions(): array
    {
        return [
            'send patient'                  => [ 'POST'   , '/send_patient_to_doctor_room' , [ 'send_patient_to_doctors_room' => 'true' , 'appointment_id' => '{appointment}' ] ] ,
            'delete patient'                => [ 'DELETE' , '/patients/{patient}' ] ,
            'delete appointment'            => [ 'DELETE' , '/appointments/{appointment}' ] ,
            'cancel appointment'            => [ 'PATCH'  , '/appointments/{appointment}/cancel' ] ,
            'restore appointment'           => [ 'PATCH'  , '/appointments/{canceled_appointment}/restore' ] ,
            'cancel appointment, as a form' => [ 'POST'   , '/appointments/{appointment}/cancel' , [ '_method' => 'patch' ] ] ,
            'delete payment'                => [ 'DELETE' , '/financial/{payment}' ] ,
            'send email to patient'         => [ 'POST'   , '/ehr/{ehr}/send_message' , [ 'channel' => 'email' ] ] ,
            'send SMS to patient'           => [ 'POST'   , '/ehr/{ehr}/send_message' , [ 'channel' => 'sms' ] ] ,
            'test the AI connection'        => [ 'POST'   , '/ai/connection-test' ] ,
            'run an AI example'             => [ 'POST'   , '/ai/inspector/medication' ] ,
            'check a draft'                 => [ 'POST'   , '/ehr/{patient}/check_draft' , [ 'keyboard_medications_picker' => 'Rebif' ] ] ,
            'check a saved EHR'             => [ 'POST'   , '/ehr/{ehr}/check_saved' ] ,
            'check a photo'                 => [ 'POST'   , '/ehr/photo/{photo}/check' ] ,
            'upload a guideline'            => [ 'POST'   , '/guidelines' ] ,
            'read a guideline'              => [ 'POST'   , '/guidelines/{guideline}/extract' ] ,
            'ask the guidelines'            => [ 'POST'   , '/guidelines/ask' ] ,
            'delete a guideline'            => [ 'DELETE' , '/guidelines/{guideline}' ] ,
            'confirm a passage'             => [ 'PATCH'  , '/guidelines/{guideline}/entries/{entry}/confirm' , [ 'review_round' => '1' ] ] ,
            'change a passage'              => [ 'PATCH'  , '/guidelines/{guideline}/entries/{entry}/refine' , [ 'review_round' => '1' , 'text' => 'x' , 'kind' => 'dose' , 'population' => 'adult' ] ] ,
            'reject a passage'              => [ 'PATCH'  , '/guidelines/{guideline}/entries/{entry}/reject' , [ 'review_round' => '1' ] ] ,
            'check a schedule'              => [ 'POST'   , '/appointments/{appointment}/schedule_check' ] ,
        ];
    }

    public function test_the_address_of_the_schedule_check_only_opens_its_form()
    {
        // The same address checks with POST, so a GET request with all fields must not do it
        $response = $this->get($this->fillIds('/appointments/{appointment}/schedule_check?steps[2][kind]=fasting&steps[2][minimum_minutes]=30'));

        $response->assertOk()->assertDontSee('check_outcome');
        $this->assertDatabaseCount('activity_logs' , 0);
        $this->assertNothingChanged();
    }

    /**
     * Browsers say in this header where a request comes from. Only a request of our own pages may come without a token.
     */
    #[DataProvider('foreignOrigins')]
    public function test_a_request_of_another_website_needs_the_csrf_token(string $origin)
    {
        $this->checkCsrfTokens();

        $response = $this->withHeader('Sec-Fetch-Site' , $origin)->delete($this->fillIds('/patients/{patient}'));

        $response->assertStatus(419);
        $this->assertNothingChanged();
    }

    public static function foreignOrigins(): array
    {
        return [
            'another website'                => [ 'cross-site' ] ,
            'another subdomain'              => [ 'same-site' ] ,
            'no website, such as a bookmark' => [ 'none' ] ,
        ];
    }

    #[DataProvider('pagesWithDeleteButtons')]
    public function test_a_delete_button_deletes_its_own_record_only(string $page , string $part_of_page , string $record)
    {
        $this->checkCsrfTokens();
        // The last one on the page, so it is the selected one in the form around the delete buttons
        $other_appointment = $this->createAppointmentOf($this->patient , [ 'appointment_time' => '11:00' ]);
        $address           = [
            'patient'          => route('patients.destroy'     , encryptDecrypt('encrypt' , $this->patient->patient_id)) ,
            'appointment'      => route('appointments.destroy' , $this->appointment->appointment_id) ,
            'received_payment' => route('financial.destroy'    , $this->received_payment->financial_transaction_id) ,
            'paid_payment'     => route('financial.destroy'    , $this->paid_payment->financial_transaction_id) ,
        ][$record];

        $response = $this->pressButton($this->get($this->fillIds($page)) , $part_of_page.'//button[@formaction="'.$address.'"]');

        $response->assertRedirect();
        foreach ( [ 'patient' , 'appointment' , 'received_payment' , 'paid_payment' ] as $name )
        {
            $name === $record ? $this->assertSoftDeleted($this->{$name}) : $this->assertNotSoftDeleted($this->{$name});
        }
        $this->assertNotSoftDeleted($other_appointment);
    }

    public static function pagesWithDeleteButtons(): array
    {
        $header = '//*[@id="today_turn_res"]' ;
        $main   = '//*[@role="main"]' ;
        $report = '/financial/show?financial_report_from_date=2000-01-01&financial_report_to_date=2100-01-01&financial_transaction_child_dr_related_name=&financial_transaction_title=' ;

        return [
            'appointment in the header'         => [ '/home' , $header , 'appointment' ] ,
            'appointment in the list of a date' => [ '/appointments/show?show_all_appointments_on_this_date='.date('Y-m-d') , $main , 'appointment' ] ,
            'appointment on the patient page'   => [ '/patients/{patient}/edit' , $main , 'appointment' ] ,
            'patient'                           => [ '/patients/{patient}/edit' , $main , 'patient' ] ,
            'payment in the last transactions'  => [ '/financial/create' , $main , 'paid_payment' ] ,
            'received payment in the report'    => [ $report , $main , 'received_payment' ] ,
            'paid payment in the report'        => [ $report , $main , 'paid_payment' ] ,
        ];
    }

    public function test_clicking_the_text_of_an_appointment_does_not_press_its_delete_button()
    {
        $dom = $this->parsePage($this->get($this->fillIds('/patients/{patient}/edit')));

        // A label without a field presses the first button inside it
        $this->assertSame(0 , $dom->query('//label[not(.//input)]//button')->length);
    }

    public function test_records_of_another_clinic_can_not_be_deleted()
    {
        $this->actingAs($this->createClinicOwner());

        $this->delete($this->fillIds('/appointments/{appointment}'))->assertRedirect(route('home'));
        $this->delete($this->fillIds('/financial/{payment}'))->assertRedirect(route('home'));
        $this->patch($this->fillIds('/appointments/{appointment}/cancel'))->assertRedirect(route('home'));
        $this->patch($this->fillIds('/appointments/{canceled_appointment}/restore'))->assertRedirect(route('home'));

        $this->assertNothingChanged();
    }

    private function assertNothingChanged(): void
    {
        $this->assertNotSoftDeleted($this->patient);
        $this->assertNotSoftDeleted($this->appointment);
        $this->assertNotSoftDeleted($this->received_payment);
        $this->assertSame('1' , $this->appointment->fresh()->appointment_status);
        $this->assertNull($this->appointment->fresh()->appointment_canceling_status);
        $this->assertSame('t' , $this->canceled_appointment->fresh()->appointment_canceling_status);
        $this->assertDatabaseCount('financial_transactions' , 2);
        $this->assertDatabaseCount('guidelines' , 1);
        $this->assertDatabaseHas('guidelines' , [ 'status' => 'uploaded' ]);
        $this->assertEquals($this->guideline_entry->getAttributes() , $this->guideline_entry->fresh()->getAttributes());
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    /**
     * Data providers run before the records exist, so they use names instead of ids.
     */
    private function fillIds(string $text): string
    {
        return strtr($text , [
            '{patient}'              => encryptDecrypt('encrypt' , $this->patient->patient_id) ,
            '{appointment}'          => $this->appointment->appointment_id ,
            '{canceled_appointment}' => $this->canceled_appointment->appointment_id ,
            '{payment}'              => $this->received_payment->financial_transaction_id ,
            '{guideline}'            => $this->guideline_entry->guideline_id ,
            '{entry}'                => $this->guideline_entry->id ,
            // Nobody has to have such a photo: the request stops before
            '{photo}'                => encryptDecrypt('encrypt' , 1) ,
            '{ehr}'                  => encryptDecrypt('encrypt' , $this->ehr_document->EHR_document_id) ,
        ]);
    }

    private function createPaymentOf(patients_general_info $patient , string $type): financial_transaction
    {
        return financial_transaction::create([
            'financial_dr_related_id'                     => $patient->patient_dr_related_id ,
            'financial_patient_related_id'                => $patient->patient_id ,
            'financial_transaction_type'                  => $type ,
            'financial_transaction_date'                  => date('Y-m-d') ,
            'financial_transaction_title'                 => 'Visit' ,
            'financial_transaction_amount'                => 5000 ,
            'financial_transaction_child_dr_related_name' => '' ,
        ]);
    }
}
