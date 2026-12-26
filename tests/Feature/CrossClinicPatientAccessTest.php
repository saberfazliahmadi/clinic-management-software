<?php
namespace Tests\Feature;

use App\Models\financial_transaction;
use App\Models\patients_appointment;
use App\Models\patients_general_info;
use App\Models\User;
use App\Rules\CheckPatientBelongsToThisClinicRule;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CrossClinicPatientAccessTest extends TestCase
{
    /** @var User */
    private $clinic_owner ;
    /** @var patients_general_info */
    private $own_patient ;
    /** @var patients_general_info */
    private $foreign_patient ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner    = $this->createClinicOwner();
        $this->own_patient     = $this->createPatientOf($this->clinic_owner);
        $this->foreign_patient = $this->createPatientOf($this->createClinicOwner() , [
            'patient_first_name'            => 'Wolfgang' ,
            'patient_last_name'             => 'Zimmermann' ,
            'patient_mobile_number'         => '09359998877' ,
            'patient_last_appointment_date' => '2026-01-01' ,
        ]);
        $this->actingAs($this->clinic_owner);
    }

    public function test_an_appointment_for_a_patient_of_another_clinic_is_rejected_and_nothing_is_saved()
    {
        $response = $this->bookAppointmentFor(encryptDecrypt('encrypt' , $this->foreign_patient->patient_id));

        $response->assertSessionHasErrors('choose_time_for_this_patient_id');
        $this->assertDatabaseCount('patients_appointments' , 0);
        $this->assertDatabaseHas('patients_general_infos' , [ 'patient_id' => $this->foreign_patient->patient_id , 'patient_last_appointment_date' => '2026-01-01' ]);
        $this->assertShowsNothingAboutTheForeignPatient($this->followRedirects($response));
    }

    public function test_the_same_message_is_shown_for_a_foreign_patient_and_a_patient_that_does_not_exist()
    {
        $this->bookAppointmentFor(encryptDecrypt('encrypt' , $this->foreign_patient->patient_id));
        $message_for_foreign_patient = session('errors')->first('choose_time_for_this_patient_id');

        $this->bookAppointmentFor(encryptDecrypt('encrypt' , 999999));
        $message_for_missing_patient = session('errors')->first('choose_time_for_this_patient_id');

        $this->assertNotEmpty($message_for_foreign_patient);
        $this->assertSame($message_for_missing_patient , $message_for_foreign_patient);
    }

    #[DataProvider('brokenPatientIds')]
    public function test_an_appointment_with_a_broken_patient_id_is_rejected($broken_patient_id)
    {
        $this->bookAppointmentFor($broken_patient_id)->assertSessionHasErrors('choose_time_for_this_patient_id');

        $this->assertDatabaseCount('patients_appointments' , 0);
    }

    public static function brokenPatientIds(): array
    {
        return [
            'not an encrypted id' => [ 'broken' ] ,
            'plain number'        => [ '1' ] ,
            'array'               => [ [ '1' ] ] ,
        ];
    }

    public function test_an_appointment_for_an_own_patient_is_saved()
    {
        $this->bookAppointmentFor(encryptDecrypt('encrypt' , $this->own_patient->patient_id))->assertSessionHasNoErrors();

        $this->assertDatabaseHas('patients_appointments' , [
            'appointment_dr_related_id'      => $this->clinic_owner->id ,
            'appointment_patient_related_id' => $this->own_patient->patient_id ,
            'appointment_date'               => '2027-01-15' ,
            'appointment_time'               => '10:30' ,
        ]);
    }

    public function test_staff_can_book_and_record_payments_for_patients_of_their_clinic()
    {
        $this->actingAs($this->createStaffOf($this->clinic_owner , config('global.user_level')));

        $this->bookAppointmentFor(encryptDecrypt('encrypt' , $this->own_patient->patient_id))->assertSessionHasNoErrors();
        $this->recordPaymentFor((string) $this->own_patient->patient_id)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('patients_appointments'  , [ 'appointment_dr_related_id' => $this->clinic_owner->id , 'appointment_patient_related_id' => $this->own_patient->patient_id ]);
        $this->assertDatabaseHas('financial_transactions' , [ 'financial_dr_related_id'   => $this->clinic_owner->id , 'financial_patient_related_id'   => $this->own_patient->patient_id ]);
    }

    public function test_a_payment_for_a_patient_of_another_clinic_is_rejected_and_nothing_is_saved()
    {
        $response = $this->recordPaymentFor((string) $this->foreign_patient->patient_id);

        $response->assertSessionHasErrors('medical_document_number');
        $this->assertDatabaseCount('financial_transactions' , 0);
        $this->assertShowsNothingAboutTheForeignPatient($this->followRedirects($response));
    }

    public function test_a_payment_for_an_own_patient_is_saved()
    {
        $this->recordPaymentFor((string) $this->own_patient->patient_id)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('financial_transactions' , [ 'financial_patient_related_id' => $this->own_patient->patient_id , 'financial_transaction_amount' => 5000 ]);
    }

    public function test_a_payment_without_a_patient_is_still_accepted()
    {
        $this->recordPaymentFor('')->assertSessionHasNoErrors();

        $this->assertNull(financial_transaction::sole()->financial_patient_related_id);
    }

    public function test_a_patient_id_which_is_not_encrypted_can_be_an_integer()
    {
        $rule = new CheckPatientBelongsToThisClinicRule();

        $this->assertTrue($rule->passes('patient_id' , (int) $this->own_patient->patient_id));
        $this->assertFalse($rule->passes('patient_id' , (int) $this->foreign_patient->patient_id));
        $this->assertFalse($rule->passes('patient_id' , -1));
        $this->assertFalse((new CheckPatientBelongsToThisClinicRule(true))->passes('patient_id' , (int) $this->own_patient->patient_id));
    }

    /**
     * Appointments like this could be saved before the check existed.
     */
    #[DataProvider('pagesWithAppointments')]
    public function test_an_old_appointment_with_a_foreign_patient_shows_nothing_about_that_patient(string $route_name , array $parameters)
    {
        patients_appointment::factory()->create([
            'appointment_dr_related_id'      => $this->clinic_owner->id ,
            'appointment_patient_related_id' => $this->foreign_patient->patient_id ,
            'appointment_date'               => date('Y-m-d') ,
            'appointment_time'               => '10:30' ,
        ]);
        if( $route_name === 'appointments.create' )
        {
            $parameters = [ encryptDecrypt('encrypt' , $this->own_patient->patient_id) , date('Y-m-d') ];
        }

        $this->assertShowsNothingAboutTheForeignPatient($this->followingRedirects()->get(route($route_name , $parameters)));
    }

    public static function pagesWithAppointments(): array
    {
        return [
            'header of every page' => [ 'home' , [] ] ,
            'list of a date'       => [ 'appointments.show' , [ 'show_all_appointments_on_this_date' => date('Y-m-d') ] ] ,
            'time table of a date' => [ 'appointments.create' , [] ] ,
        ];
    }

    private function bookAppointmentFor($encrypted_patient_id)
    {
        return $this->from(route('home'))->post(route('appointments.store') , [
            'choose_time_for_this_patient_id'   => $encrypted_patient_id ,
            'choose_time_for_this_date'         => '2027-01-15' ,
            'appointment_time'                  => '10:30' ,
            'appointment_child_dr_related_name' => '' ,
            'appointment_service_type'          => '' ,
        ]);
    }

    private function recordPaymentFor(string $patient_id)
    {
        return $this->from(route('financial.create'))->post(route('financial.store') , [
            'amount_of_payment'                           => '5000' ,
            'financial_transaction_date'                  => '2027-01-15' ,
            'financial_transaction_type'                  => '+' ,
            'title_of_payment'                            => 'Visit' ,
            'medical_document_number'                     => $patient_id ,
            'financial_transaction_child_dr_related_name' => '' ,
            'financial_transaction_time'                  => '10:30' ,
        ]);
    }

    private function assertShowsNothingAboutTheForeignPatient($response): void
    {
        $response->assertOk()->assertDontSee('Wolfgang')->assertDontSee('Zimmermann')->assertDontSee('09359998877');
    }
}
