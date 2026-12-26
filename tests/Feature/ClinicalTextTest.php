<?php
namespace Tests\Feature;

use App\Models\financial_transaction;
use App\Models\patients_appointment;
use App\Models\patients_general_info;
use App\Models\User;
use AppEHR\Models\PatientsEHRDocument;
use Illuminate\Support\Facades\Hash;
use Tests\SubmitsPageForms;
use Tests\TestCase;

/**
 * The text of the user is saved exactly as it was typed, and only escaped when it is shown.
 */
class ClinicalTextTest extends TestCase
{
    use SubmitsPageForms;

    /** @var User */
    private $clinic_owner ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner = $this->createClinicOwner();
        $this->actingAs($this->clinic_owner);
    }

    /**
     * @dataProvider texts
     */
    public function test_a_new_patient_keeps_the_typed_text(string $text)
    {
        $typed = $this->patientTexts($text);

        $this->post('/patients' , $this->patientForm($typed))->assertSessionHasNoErrors();

        $patient = patients_general_info::first();
        $this->assertSame($typed , $patient->only(array_keys($typed)));
        $this->assertPatientPageShows($typed , $patient);
    }

    /**
     * @dataProvider texts
     */
    public function test_a_changed_patient_keeps_the_typed_text(string $text)
    {
        $patient = $this->createPatientOf($this->clinic_owner);
        $typed   = $this->patientTexts($text);

        $this->put('/patients/'.encryptDecrypt('encrypt' , $patient->patient_id) , $this->patientForm($typed))->assertSessionHasNoErrors();

        $this->assertSame($typed , $patient->fresh()->only(array_keys($typed)));
        $this->assertPatientPageShows($typed , $patient);
    }

    /**
     * @dataProvider texts
     */
    public function test_an_ehr_document_keeps_the_typed_text(string $text)
    {
        chdir(public_path());
        $this->clinic_owner->update([ 'common_drug' => $text ]);
        $patient              = $this->createPatientOf($this->clinic_owner , [ 'patient_first_name' => 'Mary' , 'patient_last_name' => 'Smith' ]);
        $encrypted_patient_id = encryptDecrypt('encrypt' , $patient->patient_id);
        $histories            = [ 'patient_surgery_history' => $text , 'patient_disease_background' => $text , 'patient_medication_history' => $text , 'patient_allergies_history' => $text ];

        $response = $this->post('/ehr/'.$encrypted_patient_id.'/store' , $histories + [
            'encrypted_patient_id'                    => $encrypted_patient_id ,
            'encrypted_patient_name'                  => encryptDecrypt('encrypt' , 'Mary Smith') ,
            'patient_more_description'                => $text ,
            'common_hypersensitivity_2311'            => [ $text ] ,
            'typed_keyboard_savabegh'                 => $text ,
            'keyboard_medications_picker'             => $text ,
            'common_diet'                             => [ $text ] ,
            'keyboard_common_diet'                    => $text ,
            'common_return_date'                      => [ $text ] ,
            'keyboard_common_return_date'             => $text ,
            'EHR_document_related_appointment_id'     => '' ,
            'EHR_document_related_clinic_doctor_name' => $text ,
        ]);

        $response->assertSessionHasNoErrors();
        $document = PatientsEHRDocument::first();
        $this->assertSame($histories + [ 'patient_more_description' => $text.', '.$text.', '.$text ] , $patient->fresh()->only(array_merge(array_keys($histories) , [ 'patient_more_description' ])));
        $this->assertSame($text.',' , $document->EHR_document_prescribed_common_drug);
        $this->assertSame($text.','.$text.',' , $document->EHR_document_prescribed_common_diet);
        $this->assertSame($text.','.$text.',' , $document->EHR_document_prescribed_next_appointment);
        $this->assertSame($text , $document->EHR_document_related_clinic_doctor_name);

        // The page after saving starts a new line at every comma
        $saved_page = $this->parsePage($this->get($response->headers->get('Location')))->query('//*[@class="contentphone"]')->item(0);
        foreach ( array_map('trim' , explode(',' , $text)) as $part_of_text )
        {
            $this->assertStringContainsString($part_of_text , $saved_page->textContent);
        }
        $form = $this->parsePage($this->get('/ehr/create/'.$encrypted_patient_id));
        $this->assertSame($text.',' , $form->query('//p[@class="common-drug"]')->item(0)->textContent);
        $this->assertSame($text , $form->query('//*[@name="patient_surgery_history"]')->item(0)->getAttribute('value'));
    }

    /**
     * @dataProvider texts
     */
    public function test_appointments_and_payments_keep_the_typed_text(string $text)
    {
        $patient = $this->createPatientOf($this->clinic_owner);

        $this->post('/appointments' , [ 'choose_time_for_this_patient_id' => encryptDecrypt('encrypt' , $patient->patient_id) , 'choose_time_for_this_date' => '2027-01-15' , 'appointment_time' => '10:30' , 'appointment_child_dr_related_name' => $text , 'appointment_service_type' => $text ])->assertSessionHasNoErrors();
        $this->post('/financial' , [ 'amount_of_payment' => '5000' , 'financial_transaction_date' => '2027-01-15' , 'financial_transaction_type' => '+' , 'title_of_payment' => $text , 'medical_document_number' => '' , 'financial_transaction_child_dr_related_name' => $text , 'financial_transaction_time' => '' ])->assertSessionHasNoErrors();

        $appointment = patients_appointment::first();
        $payment     = financial_transaction::first();
        $this->assertSame([ $text , $text , $text , $text ] , [ $appointment->appointment_child_dr_related_name , $appointment->appointment_service_type , $payment->financial_transaction_title , $payment->financial_transaction_child_dr_related_name ]);
    }

    public static function texts(): array
    {
        return [
            'less than'                => [ 'BP <120/80, stable' ] ,
            'less than and more than'  => [ 'HbA1c <6.5% & fasting >100' ] ,
            'quotes'                   => [ 'said "no pain" & didn\'t sleep' ] ,
            'looks like a tag'         => [ 'dose <half> then full' ] ,
            'looks like an entity'     => [ 'A &lt; B &amp; C' ] ,
            'tag'                      => [ '<script>alert(1)</script>' ] ,
            'leaves the attribute'     => [ '" onfocus="alert(1)' ] ,
        ];
    }

    public function test_the_settings_keep_the_typed_text()
    {
        $typed = [ 'clinic_doctors_name' => 'Dr "James" <Jr>' , 'common_drug' => 'Vitamin D,B. Complex,Folic_Acid' , 'common_diet' => 'Salt <2g & no sugar' , 'contact_address' => 'Floor >2, "B"' , 'financial_management' => 'Visit <30 min & "short": 5000' ];

        $this->put('/users/update' , $typed + $this->settingsForm())->assertSessionHasNoErrors();

        $this->assertSame($typed , $this->clinic_owner->fresh()->only(array_keys($typed)));
    }

    public function test_a_new_password_is_kept_as_it_was_typed()
    {
        $password = 'a<b>c "d" & 12345' ;

        $this->put('/users/update_password' , [ 'password' => '12345678' , 'new_password' => $password , 're_type_new_password' => $password ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check($password , $this->clinic_owner->fresh()->password));
        auth()->logout();
        $this->post('/login' , [ 'email' => $this->clinic_owner->email , 'password' => $password ]);
        $this->assertAuthenticatedAs($this->clinic_owner);
    }

    private function patientTexts(string $text): array
    {
        return array_fill_keys([ 'patient_address' , 'patient_surgery_history' , 'patient_disease_background' , 'patient_medication_history' , 'patient_allergies_history' , 'patient_more_description' ] , $text);
    }

    private function settingsForm(): array
    {
        $optional_fields = array_merge([ 'common_hypersensitivity' , 'common_drug' , 'common_return_date' , 'gap_time_between_appointments' , 'phone_number' , 'college_branch' , 'money_console_status' ] , array_map(function ($position) { return 'cms_menu_title_'.$position; } , array_diff(range(0 , 28) , [ 6 ])));

        return [ '_method' => 'put' ] + array_fill_keys($optional_fields , '');
    }

    private function assertPatientPageShows(array $typed , patients_general_info $patient): void
    {
        $dom = $this->parsePage($this->get('/patients/'.encryptDecrypt('encrypt' , $patient->patient_id).'/edit'));

        foreach ( $typed as $field => $text )
        {
            $element = $dom->query('//*[@name="'.$field.'"]')->item(0);
            $this->assertSame($text , $element->nodeName === 'textarea' ? $element->textContent : $element->getAttribute('value') , $field);
        }
    }
}
