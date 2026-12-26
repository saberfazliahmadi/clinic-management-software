<?php
namespace Tests\Feature;
use App\Models\patients_general_info;
use App\Models\User;
use Tests\TestCase;

class PatientGeneralInfoTest extends TestCase
{
    /** @var User */
    private $clinic_owner ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner = $this->createClinicOwner();
    }

    public function test_should_allow_an_authenticated_user_to_store_new_patient_information()
    {
        $response = $this->actingAs($this->clinic_owner)->post( route('patients.store') , $this->patientForm([
            'patient_first_name'    => 'Mary Ann' ,
            'patient_last_name'     => "O'Connor" ,
            'patient_mobile_number' => '09121112233' ,
        ]));

        $response->assertRedirect(route('patients.create')) ;
        $this->assertAuthenticated();
        $this->assertDatabaseCount('patients_general_infos', 1);
        $this->assertDatabaseHas('patients_general_infos', [
            'patient_dr_related_id' => $this->clinic_owner->id ,
            'patient_first_name'    => 'Mary Ann' ,
            'patient_last_name'     => "O'Connor" ,
            'patient_mobile_number' => '09121112233' ,
        ]);
    }

    public function test_should_check_an_unauthenticated_user_can_not_store_new_patient_information()
    {
        $response = $this->post( route('patients.store') , $this->patientForm());

        $response->assertRedirect(route('login')) ;
        $this->assertGuest();
        $this->assertDatabaseCount('patients_general_infos', 0);
    }

    /**
     * @dataProvider invalidPatientFields
     */
    public function test_should_check_validation_rules_of_submit_patient_form_works_well(string $field, string $value)
    {
        $response = $this->actingAs($this->clinic_owner)->post( route('patients.store') , $this->patientForm([ $field => $value ]));

        $response->assertSessionHasErrors($field);
        $this->assertDatabaseCount('patients_general_infos', 0);
    }

    public function invalidPatientFields(): array
    {
        return [
            'first name is required'         => [ 'patient_first_name'            , '' ] ,
            'last name is required'          => [ 'patient_last_name'             , '' ] ,
            'mobile number is required'      => [ 'patient_mobile_number'         , '' ] ,
            'mobile number is not numeric'   => [ 'patient_mobile_number'         , '+90(912)1112233' ] ,
            'birthday is not a date'         => [ 'patient_birth_day'             , 'yesterday' ] ,
            'email address is not an email'  => [ 'patient_email_address'         , 'mary.example.com' ] ,
            'gender is unknown'              => [ 'patient_gender'                , 'other-value' ] ,
            'relationship status is unknown' => [ 'patient_relationship_status'   , 'other-value' ] ,
        ];
    }

    public function test_should_check_validation_rejects_a_mobile_number_already_used_in_this_clinic()
    {
        $this->createPatientOf($this->clinic_owner , [ 'patient_mobile_number' => '09121112233' ]);

        $response = $this->actingAs($this->clinic_owner)->post( route('patients.store') , $this->patientForm([ 'patient_mobile_number' => '09121112233' ]));

        $response->assertSessionHasErrors('patient_mobile_number');
        $this->assertDatabaseCount('patients_general_infos', 1);
    }

    public function test_should_check_user_can_not_see_patients_of_other_clinics()
    {
        $foreign_patient = $this->createPatientOfAnotherClinic();
        $this->actingAs($this->clinic_owner);

        $edit_response   = $this->get(route('patients.edit' , encryptDecrypt('encrypt' , $foreign_patient->patient_id)));
        $search_response = $this->get(route('patients.show' , [ 'search_text' => '09359998877' ]));

        $edit_response->assertRedirect(route('home'));
        $search_response->assertRedirect(route('patients.index'));
        $this->get(route('patients.index'))->assertOk()->assertDontSee('Zimmermann');
    }

    public function test_should_check_user_can_not_edit_patient_info_of_other_clinics()
    {
        $foreign_patient = $this->createPatientOfAnotherClinic();
        $this->actingAs($this->clinic_owner);

        $response = $this->put(route('patients.update' , encryptDecrypt('encrypt' , $foreign_patient->patient_id)) , $this->patientForm([ 'patient_last_name' => 'Changed' ]));

        $response->assertRedirect(route('home'));
        $this->assertDatabaseHas('patients_general_infos' , [ 'patient_id' => $foreign_patient->patient_id , 'patient_last_name' => 'Zimmermann' ]);
    }

    public function test_should_check_user_can_not_delete_patient_document_of_other_clinics()
    {
        $foreign_patient = $this->createPatientOfAnotherClinic();
        $this->actingAs($this->clinic_owner);

        $response = $this->get(route('patients.destroy' , encryptDecrypt('encrypt' , $foreign_patient->patient_id)));

        $response->assertRedirect(route('home'));
        $this->assertNotSoftDeleted('patients_general_infos' , [ 'patient_id' => $foreign_patient->patient_id ]);
    }

    public function test_should_check_blocked_user_can_not_do_anything()
    {
        $blocked_owner = $this->createClinicOwner([ 'status' => 'banned' ]);

        $this->actingAs($blocked_owner)->get(route('patients.index'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs($blocked_owner)->post(route('patients.store') , $this->patientForm())->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertDatabaseCount('patients_general_infos', 0);
    }

    private function createPatientOfAnotherClinic(): patients_general_info
    {
        return $this->createPatientOf($this->createClinicOwner() , [
            'patient_last_name'     => 'Zimmermann' ,
            'patient_mobile_number' => '09359998877' ,
        ]);
    }
}
