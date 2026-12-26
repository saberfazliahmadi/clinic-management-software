<?php
namespace Tests\Feature;

use App\Models\financial_transaction;
use App\Models\patients_appointment;
use App\Models\patients_general_info;
use App\Models\User;
use AppEHR\Models\PatientsEHRDocument;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

/**
 * Takes the fields from the rendered forms, so a new optional field is checked here too.
 */
class OptionalFieldsTest extends TestCase
{
    use SubmitsPageForms;

    /** @var User */
    private $clinic_owner ;

    public function setUp(): void
    {
        parent::setUp();

        chdir(public_path());
        $this->clinic_owner = $this->createClinicOwner();
        $this->actingAs($this->clinic_owner);
    }

    public function test_a_new_patient_without_optional_fields()
    {
        $response = $this->submitEmptyForm('/patients/create' , '/patients' , [ 'patient_first_name' => 'Mary' , 'patient_last_name' => 'Smith' , 'patient_mobile_number' => '09121112233' ]);

        // Without a date the next step is another new patient and not the list of times
        $response->assertRedirect('/patients/create');
        $this->assertOptionalPatientFieldsAreEmpty(patients_general_info::firstOrFail());
    }

    public function test_the_optional_fields_of_a_patient_can_be_cleared()
    {
        $patient = $this->createPatientOf($this->clinic_owner);
        $address = '/patients/'.encryptDecrypt('encrypt' , $patient->patient_id);

        $response = $this->submitEmptyForm($address.'/edit' , $address , [ 'patient_first_name' => 'Mary' , 'patient_last_name' => 'Smith' , 'patient_mobile_number' => '09121112233' ]);

        $response->assertRedirect($address.'/edit');
        $this->assertOptionalPatientFieldsAreEmpty($patient->fresh());
    }

    #[DataProvider('doctorsAndServices')]
    public function test_an_appointment_without_a_doctor_and_a_service(array $settings)
    {
        $this->clinic_owner->update($settings);
        $patient = $this->createPatientOf($this->clinic_owner);

        $this->submitEmptyForm('/appointments/create/'.encryptDecrypt('encrypt' , $patient->patient_id).'/2027-01-15' , '/appointments' , [ 'appointment_time' => '10:30' ]);

        // The financial report needs empty texts here and not NULL
        $appointment = patients_appointment::firstOrFail();
        $this->assertSame([ '' , '' ] , [ $appointment->appointment_child_dr_related_name , $appointment->appointment_service_type ]);
    }

    public static function doctorsAndServices(): array
    {
        return [
            'nothing chosen'       => [ [] ] ,
            'nothing to choose'    => [ [ 'clinic_doctors_name' => '' , 'financial_management' => '' ] ] ,
        ];
    }

    public function test_a_payment_without_optional_fields_is_in_the_report()
    {
        $this->submitEmptyForm('/financial/create' , '/financial' , [ 'amount_of_payment' => '5000' , 'financial_transaction_date' => '2027-01-15' , 'financial_transaction_type' => '+' , 'title_of_payment' => 'Visit' ]);

        $payment = financial_transaction::firstOrFail();
        $this->assertSame([ null , '' ] , [ $payment->financial_patient_related_id , $payment->financial_transaction_child_dr_related_name ]);
        $report = $this->submitEmptyForm('/financial' , '/financial/show' , [ 'financial_report_from_date' => '2027-01-01' , 'financial_report_to_date' => '2027-01-31' ]);
        $this->assertSame(1 , $this->parsePage($report)->query('//button[@formaction="'.route('financial.destroy' , $payment->financial_transaction_id).'"]')->length);
    }

    #[DataProvider('settingsPages')]
    public function test_the_optional_settings_can_be_cleared(string $page , string $address , array $fields)
    {
        $staff = $this->createStaffOf($this->clinic_owner , config('global.admin_level'));

        $this->submitEmptyForm($page , $address , $fields + [ 'financial_management' => 'Visit: 5000' ]);

        $changed_user = strpos($address , 'group') ? $staff->fresh() : $this->clinic_owner->fresh();
        foreach ( [ 'common_drug' , 'common_diet' , 'common_return_date' , 'phone_number' , 'college_branch' , 'contact_address' , 'common_hypersensitivity' , 'clinic_doctors_name' ] as $setting )
        {
            $this->assertSame('' , $changed_user->$setting , $setting);
        }
        $this->assertSame(str_repeat(',' , 28) , $changed_user->cms_menu_title);
        $this->assertEquals(30 , $changed_user->gap_time_between_appointments);
        $this->assertSame('Visit: 5000' , $changed_user->financial_management);
    }

    public static function settingsPages(): array
    {
        return [
            'own settings' => [ '/users/edit' , '/users/update' , [] ] ,
            'staff'        => [ '/users/edit_group' , '/users/update_group' , [ 'status_of_user' => 'activated' , 'level_of_user' => '2' ] ] ,
        ];
    }

    public function test_an_ehr_document_without_any_field()
    {
        $patient = $this->createPatientOf($this->clinic_owner , [ 'patient_first_name' => 'Mary' , 'patient_last_name' => 'Smith' ]);
        $address = encryptDecrypt('encrypt' , $patient->patient_id);

        $response = $this->submitEmptyForm('/ehr/create/'.$address , '/ehr/'.$address.'/store');

        $document = PatientsEHRDocument::firstOrFail();
        $this->assertStringContainsString('/ehr/'.encryptDecrypt('encrypt' , $document->EHR_document_id) , $response->headers->get('Location'));
        $this->assertSame([ null , null , null , null , null ] , [ $document->EHR_document_prescribed_common_drug , $document->EHR_document_prescribed_common_diet , $document->EHR_document_prescribed_next_appointment , $document->EHR_document_related_appointment_id , $document->EHR_document_related_clinic_doctor_name ]);
        foreach ( [ 'patient_more_description' , 'patient_surgery_history' , 'patient_disease_background' , 'patient_medication_history' , 'patient_allergies_history' ] as $field )
        {
            $this->assertSame('' , (string) $patient->fresh()->$field , $field);
        }
    }

    /**
     * Sends the form as a browser does when only the given fields are filled: the other text fields are sent empty,
     * and nothing is sent for radio buttons, check boxes, lists and files without a choice.
     */
    private function submitEmptyForm(string $page , string $action , array $filled_fields = []): TestResponse
    {
        $dom   = $this->parsePage($this->get($page));
        $form  = $dom->query('//form[@action="'.url($action).'" or starts-with(@action , "'.url($action).'?")]')->item(0);
        $this->assertNotNull($form , 'The form of '.$action);

        $fields = [];
        foreach ( $dom->query('.//input[@name] | .//textarea[@name]' , $form) as $field )
        {
            $type = $field->nodeName === 'textarea' ? 'text' : ($field->getAttribute('type') ?: 'text');
            if( !in_array($type , [ 'radio' , 'checkbox' , 'file' , 'submit' ]) )
            {
                $fields[$field->getAttribute('name')] = $type === 'hidden' ? $field->getAttribute('value') : '' ;
            }
        }
        $response = $this->from($page)->call(strtoupper($form->getAttribute('method')) , url($action) , $filled_fields + $fields)->assertSessionHasNoErrors();
        $this->assertLessThan(400 , $response->getStatusCode());

        return $response;
    }

    private function assertOptionalPatientFieldsAreEmpty(patients_general_info $patient): void
    {
        foreach ( array_keys(array_filter($this->patientForm() , function ($value) { return $value === ''; })) as $field )
        {
            $this->assertSame('' , (string) $patient->$field , $field);
        }

        // The pages of a patient without these values can still be opened
        $encrypted_patient_id = encryptDecrypt('encrypt' , $patient->patient_id);
        $this->createAppointmentOf($patient);
        foreach ( [ '/home' , '/patients/'.$encrypted_patient_id.'/edit' , '/ehr/create/'.$encrypted_patient_id , '/patients/show?search_text=Smith' ] as $page )
        {
            $this->get($page)->assertOk();
        }
    }
}
