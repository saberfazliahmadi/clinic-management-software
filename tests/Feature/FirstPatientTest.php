<?php
namespace Tests\Feature;

use App\Models\patients_general_info;
use Tests\TestCase;

class FirstPatientTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        // Another clinic already has patients, the new one has none
        $this->createPatientOf($this->createClinicOwner());
        $this->actingAs($this->createClinicOwner());
    }

    public function test_a_new_clinic_can_open_the_patient_creation_form()
    {
        $this->get(route('patients.create'))
             ->assertOk()
             ->assertSee('name="patient_first_name"' , false)
             ->assertSeeInOrder([ 'Total Patients' , '0' ]);
    }

    public function test_a_new_clinic_can_open_its_empty_lists()
    {
        $this->get(route('patients.index'))->assertOk();
        $this->get(route('appointments.index'))->assertOk();
    }

    public function test_a_new_clinic_can_register_its_first_patient_and_go_on_to_book_an_appointment()
    {
        $response = $this->post(route('patients.store') , $this->patientForm([ 'patient_last_appointment_date' => '2027-01-15' ]));

        $first_patient = patients_general_info::where('patient_dr_related_id' , auth()->id())->sole();
        $response->assertRedirect(route('appointments.create' , [ encryptDecrypt('encrypt' , $first_patient->patient_id) , '2027-01-15' ]));
        $this->followRedirects($response)->assertOk()->assertSee('name="appointment_time"' , false);
    }
}
