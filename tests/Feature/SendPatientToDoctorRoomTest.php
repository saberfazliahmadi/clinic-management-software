<?php
namespace Tests\Feature;

use App\Models\financial_transaction;
use App\Models\patients_appointment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class SendPatientToDoctorRoomTest extends TestCase
{
    use SubmitsPageForms;

    /** @var User */
    private $clinic_owner ;
    /** @var patients_appointment */
    private $appointment ;
    /** @var patients_appointment */
    private $other_appointment ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner      = $this->createClinicOwner();
        $this->appointment       = $this->createAppointmentOf($this->createPatientOf($this->clinic_owner) , [ 'appointment_service_type' => 'Visit' ]);
        $this->other_appointment = $this->createAppointmentOf($this->createPatientOf($this->clinic_owner));
        $this->actingAs($this->clinic_owner);
    }

    public function test_the_amounts_of_the_patient_are_recorded_as_one_payment()
    {
        $this->send($this->appointment , [ '5000' , '100000' ])->assertSessionHasNoErrors();

        $this->assertSent($this->appointment , '105000');
        $payment = financial_transaction::sole();
        $this->assertEquals(105000 , $payment->financial_transaction_amount);
        $this->assertEquals($this->clinic_owner->id , $payment->financial_dr_related_id);
        $this->assertEquals($this->appointment->appointment_patient_related_id , $payment->financial_patient_related_id);
        $this->assertEquals($this->appointment->appointment_id , $payment->financial_appointment_related_id);
        $this->assertSame('+' , $payment->financial_transaction_type);
        $this->assertSame('Visit' , $payment->financial_transaction_title);
    }

    public function test_a_patient_can_be_sent_without_a_payment()
    {
        $this->send($this->appointment)->assertSessionHasNoErrors();

        $this->assertSent($this->appointment , '');
        $this->assertDatabaseCount('financial_transactions' , 0);
    }

    public function test_no_payment_is_recorded_when_the_money_option_is_off()
    {
        $this->clinic_owner->update([ 'options_for_user' => serialize([ 'f' ]) ]);

        $this->send($this->appointment , [ '5000' ])->assertSessionHasNoErrors();

        $this->assertSent($this->appointment , '');
        $this->assertDatabaseCount('financial_transactions' , 0);
    }

    public function test_sending_the_same_patient_twice_records_one_payment()
    {
        $first_response  = $this->send($this->appointment , [ '5000' ]);
        $first_message   = session('success_message');
        $second_response = $this->send($this->appointment , [ '70000' ]);

        $first_response->assertRedirect();
        $second_response->assertRedirect();
        $this->assertNotSame($first_message , session('success_message'));
        $this->assertSent($this->appointment , '5000');
        $this->assertEquals(5000 , financial_transaction::sole()->financial_transaction_amount);
    }

    public function test_a_request_that_loses_the_race_against_the_same_request_records_no_payment()
    {
        // The other request finishes after this one is validated and just before it changes the appointment
        $other_request_is_done = false ;
        DB::connection()->beforeExecuting(function ($query) use (&$other_request_is_done)
        {
            if( !$other_request_is_done && stripos($query , 'update "patients_appointments"') === 0 )
            {
                $other_request_is_done = true ;
                $this->appointment->update([ 'appointment_status' => '0' , 'appointment_status_unique' => '1' , 'appointment_received_financial_status' => '5000' ]);
            }
        });

        $this->send($this->appointment , [ '70000' ]);

        $this->assertTrue($other_request_is_done);
        $this->assertSent($this->appointment , '5000');
        $this->assertDatabaseCount('financial_transactions' , 0);
    }

    #[DataProvider('clients')]
    public function test_the_patient_stays_on_the_waiting_list_when_the_payment_can_not_be_saved(array $client)
    {
        DB::unprepared("CREATE TRIGGER refuse_payments BEFORE INSERT ON financial_transactions BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $response = $this->send($this->appointment , [ '5000' ] , $client);

        $this->assertWaiting($this->appointment);
        $this->assertDatabaseCount('financial_transactions' , 0);
        $this->assertStringNotContainsString('Successfully' , $response->getContent().session('success_message'));

        DB::unprepared('DROP TRIGGER refuse_payments');
        $this->send($this->appointment , [ '5000' ] , $client);

        $this->assertSent($this->appointment , '5000');
        $this->assertDatabaseCount('financial_transactions' , 1);
    }

    public static function clients(): array
    {
        return [
            'html' => [ [] ] ,
            'json' => [ [ 'client' => 'json' ] ] ,
        ];
    }

    public function test_only_the_amounts_of_the_chosen_patient_are_counted()
    {
        $this->checkCsrfTokens();
        $page = $this->get(route('home'));
        $dom  = $this->parsePage($page);
        foreach ( [ $this->appointment , $this->other_appointment ] as $appointment )
        {
            $this->assertSame(1 , $dom->query('//form[@id="header_today_appointments"]//select[@name="money_receive['.$appointment->appointment_id.'][]"]')->length);
        }

        $this->pressButton($page , '//button[@name="send_patient_to_doctor_room"]' , [
            'appointment_id' => $this->appointment->appointment_id ,
            'money_receive'  => [
                $this->appointment->appointment_id       => [ '5000' ] ,
                $this->other_appointment->appointment_id => [ '70000' , '30000' ] ,
            ] ,
        ])->assertSessionHasNoErrors();

        $this->assertSent($this->appointment , '5000');
        $this->assertWaiting($this->other_appointment);
        $this->assertEquals(5000 , financial_transaction::sole()->financial_transaction_amount);
    }

    public function test_amounts_selected_only_for_another_patient_are_not_recorded()
    {
        $this->send($this->appointment , [] , [ 'money_receive' => [ $this->other_appointment->appointment_id => [ '70000' ] ] ])->assertSessionHasNoErrors();

        $this->assertSent($this->appointment , '');
        $this->assertWaiting($this->other_appointment);
        $this->assertDatabaseCount('financial_transactions' , 0);
    }

    #[DataProvider('invalidAmounts')]
    public function test_an_invalid_amount_is_rejected_and_nothing_is_saved($amount)
    {
        $response = $this->send($this->appointment , [ '5000' , $amount ]);

        $response->assertRedirect(route('home'))->assertSessionHasErrors('money_receive.'.$this->appointment->appointment_id.'.1');
        $this->assertWaiting($this->appointment);
        $this->assertDatabaseCount('financial_transactions' , 0);
        $this->get(route('home'))->assertOk();
    }

    public static function invalidAmounts(): array
    {
        return [
            'text'             => [ 'abc' ] ,
            'number with text' => [ '5000 Toman' ] ,
            'negative'         => [ '-5000' ] ,
            'decimal'          => [ '10.5' ] ,
            'empty'            => [ '' ] ,
            'list'             => [ [ '5000' ] ] ,
        ];
    }

    public function test_amounts_without_a_patient_are_rejected()
    {
        // The form sent them like this before, so a page that was open during an update still does
        $this->send($this->appointment , [] , [ 'money_receive' => [ '5000' ] ])->assertSessionHasErrors('money_receive.0');

        $this->assertWaiting($this->appointment);
        $this->assertDatabaseCount('financial_transactions' , 0);
    }

    public function test_a_patient_of_another_clinic_can_not_be_sent()
    {
        $this->actingAs($this->createClinicOwner());

        $this->send($this->appointment , [ '5000' ])->assertSessionHasErrors('appointment_id');

        $this->assertWaiting($this->appointment);
        $this->assertDatabaseCount('financial_transactions' , 0);
    }

    private function send(patients_appointment $appointment , array $amounts = [] , array $other_fields = [])
    {
        return $this->from(route('home'))->post('/send_patient_to_doctor_room' , $other_fields + [
            'send_patient_to_doctors_room' => 'true' ,
            'appointment_id'               => $appointment->appointment_id ,
        ] + ( $amounts === [] ? [] : [ 'money_receive' => [ $appointment->appointment_id => $amounts ] ] ));
    }

    private function assertSent(patients_appointment $appointment , string $received_amount): void
    {
        $appointment = $appointment->fresh();
        $this->assertSame([ '0' , '1' , $received_amount ] , [ $appointment->appointment_status , $appointment->appointment_status_unique , $appointment->appointment_received_financial_status ]);
    }

    private function assertWaiting(patients_appointment $appointment): void
    {
        $appointment = $appointment->fresh();
        $this->assertSame([ '1' , '0' , '0' ] , [ $appointment->appointment_status , $appointment->appointment_status_unique , $appointment->appointment_received_financial_status ]);
    }
}
