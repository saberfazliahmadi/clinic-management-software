<?php
namespace Tests\Feature;

use App\Models\financial_transaction;
use App\Models\patients_appointment;
use App\Models\patients_general_info;
use App\Models\User;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class AppointmentCancellationTest extends TestCase
{
    use SubmitsPageForms;

    private const CANCELED        = 'The Selected Appointment Successfully Canceled' ;
    private const NOT_CANCELED    = 'The Selected Appointment WAS NOT Canceled, Because It Was Already Visited or Deleted' ;
    private const CANCELED_BEFORE = 'This Appointment Was Already Canceled' ;
    private const RESTORED        = 'The Selected Appointment Successfully Restored' ;
    private const NOT_RESTORED    = 'The Selected Appointment WAS NOT Restored, Because It Is Not Canceled' ;
    private const NOT_SENT        = "The Patient Was NOT Sent to Doctors Room, Because This Appointment Is Canceled\nRestore the appointment first and then send the patient again" ;
    private const SENT_BEFORE     = 'This Patient Was Already Sent to Doctors Room, So Nothing Was Recorded Again' ;

    private const WAITING = [ 'appointment_status' => '1' , 'appointment_status_unique' => '0' ] ;
    private const VISITED = [ 'appointment_status' => '0' , 'appointment_status_unique' => '1' , 'appointment_received_financial_status' => '5000' ] ;

    /** @var User */
    private $clinic_owner ;
    /** @var patients_general_info */
    private $patient ;
    /** @var patients_appointment */
    private $appointment ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner = $this->createClinicOwner();
        $this->patient      = $this->createPatientOf($this->clinic_owner , [ 'patient_first_name' => 'Mary' , 'patient_last_name' => 'Smith' , 'patient_mobile_number' => '09120000001' ]);
        $this->appointment  = $this->createAppointmentOf($this->patient , [ 'appointment_time' => '10:00' , 'appointment_service_type' => 'Visit' ]);
        $this->actingAs($this->createStaffOf($this->clinic_owner , config('global.user_level')));
    }

    #[DataProvider('statusesOfWaitingAppointments')]
    public function test_a_waiting_appointment_is_canceled_and_restored(?string $status)
    {
        $other = $this->createAppointmentOf($this->patient , [ 'appointment_time' => '10:00' ]);
        $this->appointment->update([ 'appointment_canceling_status' => $status ]);

        $this->change('cancel')->assertRedirect('/home')->assertSessionHas('success_message' , self::CANCELED);

        $this->assertState(self::WAITING + [ 'appointment_canceling_status' => 't' ]);
        $this->assertNull($other->fresh()->appointment_canceling_status);

        $other->update([ 'appointment_canceling_status' => 't' ]);
        $this->change('restore')->assertRedirect('/home')->assertSessionHas('success_message' , self::RESTORED);

        $this->assertState(self::WAITING + [ 'appointment_canceling_status' => null ]);
        $this->assertSame('t' , $other->fresh()->appointment_canceling_status);
        $this->assertDatabaseCount('financial_transactions' , 0);
    }

    public static function statusesOfWaitingAppointments(): array
    {
        return [
            'not defined' => [ null ] ,
            'approved'    => [ 'f' ] ,
        ];
    }

    #[DataProvider('refusedChanges')]
    public function test_a_change_that_is_not_possible_changes_nothing(string $action , array $state , string $message)
    {
        $this->appointment->update($state);
        $this->createPayment();
        $before = [ $this->appointment->fresh()->getAttributes() , financial_transaction::sole()->getAttributes() ];
        $this->travel(5)->minutes();

        $this->change($action)->assertRedirect('/home')->assertSessionHas('success_message' , $message);

        $this->assertSame($before , [ $this->appointment->fresh()->getAttributes() , financial_transaction::sole()->getAttributes() ]);
    }

    public static function refusedChanges(): array
    {
        return [
            'cancel twice'                          => [ 'cancel'  , [ 'appointment_canceling_status' => 't' ] , self::CANCELED_BEFORE ] ,
            'cancel after the visit'                => [ 'cancel'  , self::VISITED , self::NOT_CANCELED ] ,
            'cancel an approved one after the visit' => [ 'cancel' , self::VISITED + [ 'appointment_canceling_status' => 'f' ] , self::NOT_CANCELED ] ,
            'restore one that is not canceled'      => [ 'restore' , [] , self::NOT_RESTORED ] ,
            'restore an approved one'               => [ 'restore' , [ 'appointment_canceling_status' => 'f' ] , self::NOT_RESTORED ] ,
            'restore after the visit'               => [ 'restore' , self::VISITED , self::NOT_RESTORED ] ,
            // The application never saves this
            'restore a visited one marked by hand'  => [ 'restore' , self::VISITED + [ 'appointment_canceling_status' => 't' ] , self::NOT_RESTORED ] ,
        ];
    }

    public function test_a_canceled_patient_is_not_sent_and_no_payment_is_recorded()
    {
        $this->change('cancel');

        $this->send()->assertSessionHasNoErrors()->assertSessionHas('success_message' , self::NOT_SENT);

        $this->assertState(self::WAITING + [ 'appointment_canceling_status' => 't' , 'appointment_received_financial_status' => '0' ]);
        $this->assertDatabaseCount('financial_transactions' , 0);

        // After the appointment is restored everything works as before
        $this->change('restore');
        $this->send()->assertSessionHas('success_message' , 'The Patient Successfully Sent to Doctors Room');

        $this->assertState(self::VISITED);
        $this->assertDatabaseCount('financial_transactions' , 1);
    }

    #[DataProvider('races')]
    public function test_a_request_that_loses_the_race_changes_nothing(string $request , array $state_after_the_other_request , string $message)
    {
        // The other request finishes after this one is validated and just before it changes the appointment
        $other_request_is_done = false ;
        DB::connection()->beforeExecuting(function ($query) use (&$other_request_is_done , $state_after_the_other_request)
        {
            if( ! $other_request_is_done && stripos($query , 'update "patients_appointments"') === 0 )
            {
                $other_request_is_done = true ;
                DB::table('patients_appointments')->where('appointment_id' , $this->appointment->appointment_id)->update($state_after_the_other_request);
            }
        });

        $response = $request === 'send' ? $this->send() : $this->change($request);

        $response->assertSessionHas('success_message' , $message);
        $this->assertTrue($other_request_is_done);
        $this->assertState($state_after_the_other_request);
        $this->assertDatabaseCount('financial_transactions' , 0);
    }

    public static function races(): array
    {
        return [
            'send, but it was canceled'   => [ 'send'   , self::WAITING + [ 'appointment_canceling_status' => 't' ] , self::NOT_SENT ] ,
            'cancel, but it was sent'     => [ 'cancel' , self::VISITED + [ 'appointment_canceling_status' => null ] , self::NOT_CANCELED ] ,
            'cancel, but it was canceled' => [ 'cancel' , self::WAITING + [ 'appointment_canceling_status' => 't' ] , self::CANCELED_BEFORE ] ,
            'send, but it was sent'       => [ 'send'   , self::VISITED + [ 'appointment_canceling_status' => null ] , self::SENT_BEFORE ] ,
        ];
    }

    #[DataProvider('actions')]
    public function test_an_appointment_of_another_clinic_does_not_exist_for_this_one(string $action , ?string $status)
    {
        $this->appointment->update([ 'appointment_canceling_status' => $status ]);
        $this->actingAs($this->createClinicOwner());

        $this->change($action)->assertRedirect('/home')->assertSessionHas('success_message' , 'The Requested Appointment of Patient Does Not Exist!');
        // The id in the address counts, also when the form has another one
        $own = $this->createAppointmentOf($this->createPatientOf(auth()->user()) , [ 'appointment_canceling_status' => $status ]);
        $this->change($action , [ 'appointment_id' => $own->appointment_id ]);

        $this->assertState([ 'appointment_canceling_status' => $status ]);
        $this->assertSame($status , $own->fresh()->appointment_canceling_status);
    }

    #[DataProvider('actions')]
    public function test_a_deleted_appointment_can_not_be_changed(string $action , ?string $status)
    {
        $this->appointment->update([ 'appointment_canceling_status' => $status ]);
        $this->appointment->delete();

        $this->change($action)->assertRedirect('/home')->assertSessionHas('success_message' , 'The Requested Appointment of Patient Does Not Exist!');

        $this->assertSame($status , patients_appointment::withTrashed()->sole()->appointment_canceling_status);
    }

    #[DataProvider('actions')]
    public function test_visitors_and_guest_accounts_can_not_change_an_appointment(string $action , ?string $status)
    {
        $this->appointment->update([ 'appointment_canceling_status' => $status ]);

        $this->actingAs($this->createStaffOf($this->clinic_owner , config('global.guest_level')));
        $this->change($action)->assertForbidden();
        auth()->logout();
        $this->change($action)->assertRedirect('/login');

        $this->assertState([ 'appointment_canceling_status' => $status ]);
    }

    public static function actions(): array
    {
        return [
            'cancel'  => [ 'cancel' , null ] ,
            'restore' => [ 'restore' , 't' ] ,
        ];
    }

    public function test_the_number_of_waiting_patients_in_the_header_skips_canceled_appointments()
    {
        $second = $this->createAppointmentOf($this->patient , [ 'appointment_canceling_status' => 'f' ]);
        $this->createAppointmentOf($this->patient , self::VISITED);
        $this->assertSame('(2)' , $this->waitingNumber());

        $this->change('cancel');
        $this->assertSame('(1)' , $this->waitingNumber());

        // The list stays open for the button to restore them
        $second->update([ 'appointment_canceling_status' => 't' ]);
        $this->assertSame('' , $this->waitingNumber());
        $this->assertSame(2 , $this->parsePage($this->get('/home'))->query('//*[@id="today_turn_res"]//button[contains(@formaction , "/restore")]')->length);
    }

    #[DataProvider('bookedTimes')]
    public function test_a_canceled_appointment_does_not_count_as_a_booking(int $bookings , int $canceled , string $number , string $class)
    {
        $this->appointment->delete();
        for ( $booking = 1 ; $booking <= $bookings ; $booking++ )
        {
            $this->createAppointmentOf(
                $this->createPatientOf($this->clinic_owner , [ 'patient_last_name' => $booking <= $canceled ? 'Canceled'.$booking : 'Booked'.$booking ]) ,
                [ 'appointment_date' => '2027-01-15' , 'appointment_time' => '10:00' , 'appointment_canceling_status' => $booking <= $canceled ? 't' : ( $booking % 2 ? 'f' : null ) ]
            );
        }

        $dom   = $this->parsePage($this->get('/appointments/create/'.encryptDecrypt('encrypt' , $this->patient->patient_id).'/2027-01-15'));
        $label = $dom->query('//label[.//input[@value="10:00"]]')->item(0);

        $this->assertSame($number , trim($label->getElementsByTagName('span')->item(0)->textContent));
        $this->assertStringEndsWith($class , $label->getAttribute('class'));
        // The names are in the tooltip of the time and of the text inside it
        foreach ( [ $label , $label->getElementsByTagName('div')->item(0) ] as $element )
        {
            $this->assertStringNotContainsString('Canceled' , $element->getAttribute('title'));
            $this->assertSame($bookings - $canceled , substr_count($element->getAttribute('title') , 'Booked'));
        }
    }

    public static function bookedTimes(): array
    {
        return [
            'free again'               => [ 1 , 1 , '0' , 'btn-default well' ] ,
            'orange instead of red'    => [ 4 , 1 , '3' , 'alert alert-warning well' ] ,
            'still red without it'     => [ 5 , 1 , '4' , 'alert alert-danger well' ] ,
        ];
    }

    public function test_the_time_of_a_canceled_appointment_can_be_booked_and_the_appointment_restored()
    {
        $this->change('cancel');

        $this->post('/appointments' , [ 'choose_time_for_this_patient_id' => encryptDecrypt('encrypt' , $this->patient->patient_id) , 'choose_time_for_this_date' => $this->appointment->appointment_date , 'appointment_time' => '10:00' ])->assertSessionHasNoErrors();
        $this->change('restore');

        // Several patients can have the same time on purpose
        $this->assertSame(2 , patients_appointment::where('appointment_time' , '10:00')->whereNull('appointment_canceling_status')->count());
    }

    #[DataProvider('pagesWithAppointments')]
    public function test_the_buttons_of_a_page_change_only_their_own_appointment(string $page , string $part_of_page)
    {
        $this->checkCsrfTokens();
        // The last one on the page, so it is the selected one in the form around the buttons
        $other = $this->createAppointmentOf($this->patient , [ 'appointment_time' => '11:00' ]);

        $this->pressButton($this->get($this->fill($page)) , $part_of_page.'//button[@formaction="'.route('appointments.cancel' , $this->appointment->appointment_id).'"]')
        ->assertRedirect($this->fill($page))->assertSessionHas('success_message' , self::CANCELED);
        $this->assertState(self::WAITING + [ 'appointment_canceling_status' => 't' ]);
        $this->assertNull($other->fresh()->appointment_canceling_status);

        $other->update([ 'appointment_canceling_status' => 't' ]);
        $this->pressButton($this->get($this->fill($page)) , $part_of_page.'//button[@formaction="'.route('appointments.restore' , $this->appointment->appointment_id).'"]')
        ->assertRedirect($this->fill($page))->assertSessionHas('success_message' , self::RESTORED);
        $this->assertState(self::WAITING + [ 'appointment_canceling_status' => null ]);
        $this->assertSame('t' , $other->fresh()->appointment_canceling_status);
    }

    #[DataProvider('statesOnPages')]
    public function test_a_page_shows_the_state_of_an_appointment(string $page , string $part_of_page , string $bot , array $state , array $buttons , bool $is_canceled , bool $can_be_selected)
    {
        auth()->user()->update([ 'telegram' => $bot ]);
        $this->appointment->update($state);

        $dom = $this->parsePage($this->get($this->fill($page)));

        $shown_buttons = [];
        foreach ( $dom->query($part_of_page.'//button[@formaction]') as $button )
        {
            $shown_buttons[] = trim($button->textContent);
            $this->assertSame(0 , $dom->query('ancestor::label' , $button)->length , 'A click on the text of a label would press the button');
        }
        $this->assertSame($buttons , array_values(array_intersect($shown_buttons , [ 'Cancel' , 'Restore' ])));
        $this->assertContains('Delete' , $shown_buttons);
        $this->assertSame($is_canceled ? 1 : 0 , $dom->query($part_of_page.'//*[normalize-space(text())="Canceled"]')->length);
        $this->assertSame($can_be_selected ? 1 : 0 , $dom->query($part_of_page.'//input[@type="radio" and @name="appointment_id"]')->length);
        $is_canceled && $this->assertSame(0 , $dom->query($part_of_page.'//select[starts-with(@name , "money_receive")] | '.$part_of_page.'//*[contains(@title , "Waiting to be visited")]')->length);
    }

    public static function statesOnPages(): array
    {
        $states = [
            'waiting'                   => [ [] , [ 'Cancel' ] , false ] ,
            'approved'                  => [ [ 'appointment_canceling_status' => 'f' ] , [ 'Cancel' ] , false ] ,
            'canceled'                  => [ [ 'appointment_canceling_status' => 't' ] , [ 'Restore' ] , true ] ,
            'visited'                   => [ self::VISITED , [] , false ] ,
            'visited, marked by hand'   => [ self::VISITED + [ 'appointment_canceling_status' => 't' ] , [] , false ] ,
        ];

        $cases = [];
        foreach ( self::pagesWithAppointments() as $name => [ $page , $part_of_page ] )
        {
            foreach ( [ 'true' , 'false' ] as $bot )
            {
                foreach ( $states as $state_name => [ $state , $buttons , $is_canceled ] )
                {
                    // The list of a date has these radio buttons only together with the messenger bot, and the patient page never has them
                    $can_be_selected = $buttons === [ 'Cancel' ] && ( $name === 'header' || ( $name === 'list of a date' && $bot === 'true' ) );
                    $cases[$name.', '.$state_name.', bot '.$bot] = [ $page , $part_of_page , $bot , $state , $buttons , $is_canceled , $can_be_selected ];
                }
            }
        }

        return $cases;
    }

    public static function pagesWithAppointments(): array
    {
        return [
            'header'         => [ '/home' , '//*[@id="today_turn_res"]' ] ,
            'list of a date' => [ '/appointments/show?show_all_appointments_on_this_date={date}' , '//*[@role="main"]' ] ,
            'patient'        => [ '/patients/{patient}/edit' , '//*[@id="more_appointment"]' ] ,
        ];
    }

    private function fill(string $address): string
    {
        return strtr($address , [ '{date}' => $this->appointment->appointment_date , '{patient}' => encryptDecrypt('encrypt' , $this->patient->patient_id) ]);
    }

    private function change(string $action , array $fields = []): TestResponse
    {
        return $this->from('/home')->patch('/appointments/'.$this->appointment->appointment_id.'/'.$action , $fields);
    }

    private function send(): TestResponse
    {
        return $this->from('/home')->post('/send_patient_to_doctor_room' , [
            'send_patient_to_doctors_room' => 'true' ,
            'appointment_id'               => $this->appointment->appointment_id ,
            'money_receive'                => [ $this->appointment->appointment_id => [ '5000' ] ] ,
        ]);
    }

    private function createPayment(): void
    {
        financial_transaction::create([
            'financial_dr_related_id'          => $this->clinic_owner->id ,
            'financial_patient_related_id'     => $this->patient->patient_id ,
            'financial_appointment_related_id' => $this->appointment->appointment_id ,
            'financial_transaction_type'       => '+' ,
            'financial_transaction_date'       => $this->appointment->appointment_date ,
            'financial_transaction_amount'     => 5000 ,
        ]);
    }

    private function assertState(array $state): void
    {
        $this->assertSame($state , $this->appointment->fresh()->only(array_keys($state)));
    }

    /**
     * The number next to the bell, for example "(2)". Without waiting patients there is no bell and no number.
     */
    private function waitingNumber(): string
    {
        $link = $this->parsePage($this->get('/home'))->query('//a[@href="#today_turn_res"]')->item(0);
        $this->assertNotNull($link);
        preg_match('/\(\d+\)/' , $link->textContent , $number);
        $this->assertSame($number === [] ? 0 : 1 , (new DOMXPath($link->ownerDocument))->query('.//span[contains(@class , "glyphicon-bell")]' , $link)->length);

        return $number[0] ?? '' ;
    }
}
