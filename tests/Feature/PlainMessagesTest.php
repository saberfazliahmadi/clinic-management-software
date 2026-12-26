<?php
namespace Tests\Feature;

use App\Models\patients_appointment;
use App\Models\patients_general_info;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

/**
 * The views escape every message, so a tag in a message would be shown to the user as text.
 */
class PlainMessagesTest extends TestCase
{
    use SubmitsPageForms;

    /** @var User */
    private $clinic_owner ;
    /** @var User */
    private $staff ;
    /** @var patients_general_info */
    private $patient ;
    /** @var patients_appointment */
    private $appointment ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner = $this->createClinicOwner([ 'name' => 'Clinic Owner' ]);
        $this->staff        = $this->createStaffOf($this->clinic_owner , config('global.user_level'));
        $this->patient      = $this->createPatientOf($this->clinic_owner , [ 'patient_first_name' => 'Mary' , 'patient_last_name' => 'Smith' , 'patient_mobile_number' => '09120000000' ]);
        $this->appointment  = $this->createAppointmentOf($this->patient);
        $this->actingAs($this->clinic_owner);
    }

    /**
     * @param string $message with a line break where the page has to start a new line
     */
    #[DataProvider('actions')]
    public function test_the_message_of_an_action_is_plain_text(string $method , string $address , array $fields , string $message)
    {
        $this->from('/home')->followingRedirects();

        $page = $this->call($method , $this->fillIds($address) , array_map([ $this , 'fillIds' ] , $fields));

        $this->assertSame($this->fillIds($message) , $this->messageOf($page));
    }

    public static function actions(): array
    {
        $appointment     = [ 'choose_time_for_this_patient_id' => '{patient}' , 'choose_time_for_this_date' => '2027-01-15' , 'appointment_time' => '10:30' , 'appointment_child_dr_related_name' => 'Dr James' , 'appointment_service_type' => 'Visit' ] ;
        $payment         = [ 'amount_of_payment' => '5000' , 'financial_transaction_date' => '2027-01-15' , 'financial_transaction_type' => '+' , 'title_of_payment' => 'Visit' , 'medical_document_number' => '' , 'financial_transaction_child_dr_related_name' => '' , 'financial_transaction_time' => '10:30' ] ;
        $search_hint     = "\nSuggestion: You can search based on the patient's mobile number,\nwhich should be more than 2 letters\nPlease re-enter the correct type of information and press the Search button again" ;
        $too_short       = 'The word you entered to search for patient should be more than 2 letter'.$search_hint ;
        $same_mobile     = "The Mobile Number Should Be Unique\nBut, There Is Another Mobile Number Equal To The Number You Entered in The Database,\n%s\nPlease, Enter a Unique Mobile Number and Try This Process Again" ;

        return [
            'new patient'                         => [ 'POST'   , '/patients' , self::patientForm() , "Your New Patient with Name\nMary Smith Successfully Submitted" ] ,
            'new patient, then an appointment'    => [ 'POST'   , '/patients' , self::patientForm([ 'patient_last_appointment_date' => '2027-01-15' ]) , "Your New Patient with Name\nMary Smith Successfully Submitted\nNow choose an appointment time on date 2027-01-15" ] ,
            'new patient, same mobile number'     => [ 'POST'   , '/patients' , self::patientForm([ 'patient_mobile_number' => '09120000000' ]) , sprintf($same_mobile , 'So Your New Patient Was NOT Submitted!') ] ,
            'patient changed'                     => [ 'PUT'    , '/patients/{patient}' , self::patientForm([ 'patient_last_name' => "O'Neil" ]) , "Mary O'Neil's Information Successfully Updated" ] ,
            'patient changed, same mobile number' => [ 'PUT'    , '/patients/{another_patient}' , self::patientForm([ 'patient_mobile_number' => '09120000000' ]) , sprintf($same_mobile , 'So Information of Your Patient Was NOT Updated!') ] ,
            'patient deleted'                     => [ 'DELETE' , '/patients/{patient}' , [] , 'The requested patient successfully deleted' ] ,
            'patient does not exist'              => [ 'DELETE' , '/patients/abc' , [] , 'The Requested Patient Does Not Exist!' ] ,
            'search, no result'                   => [ 'GET'    , '/patients/show' , [ 'search_text' => "O'Neil" ] , "There is not any result for \"O'Neil\"" ] ,
            'search, no word'                     => [ 'GET'    , '/patients/show' , [ 'search_text' => '' ] , $too_short ] ,
            'search, short word'                  => [ 'GET'    , '/patients/show' , [ 'search_text' => 'a' ] , $too_short ] ,
            'search, not accepted character'      => [ 'GET'    , '/patients/show' , [ 'search_text' => 'a*b' ] , 'The word you entered to search for patient can only contain letters, numbers, spaces, hyphens and apostrophes'.$search_hint ] ,
            'appointment'                         => [ 'POST'   , '/appointments' , $appointment , "The Appointment Time= 10:30 On Date= 2027-01-15\nof Patient Were Successfully Submitted" ] ,
            'appointment, unknown patient'        => [ 'POST'   , '/appointments' , [ 'choose_time_for_this_patient_id' => 'abc' ] + $appointment , 'The Requested Patient Does Not Exist!' ] ,
            'no appointment on a date'            => [ 'GET'    , '/appointments/show' , [ 'show_all_appointments_on_this_date' => '2027-01-15' ] , "There is no appointment on date 2027-01-15\nPlease, choose another date to show appointments" ] ,
            'appointment deleted'                 => [ 'DELETE' , '/appointments/{appointment}' , [] , 'The Selected Appointment Successfully Deleted' ] ,
            'appointment canceled'                => [ 'PATCH'  , '/appointments/{appointment}/cancel' , [] , 'The Selected Appointment Successfully Canceled' ] ,
            'appointment not canceled'            => [ 'PATCH'  , '/appointments/{appointment}/restore' , [] , 'The Selected Appointment WAS NOT Restored, Because It Is Not Canceled' ] ,
            'appointment does not exist'          => [ 'DELETE' , '/appointments/999' , [] , 'The Requested Appointment of Patient Does Not Exist!' ] ,
            'payment'                             => [ 'POST'   , '/financial' , $payment , "The New Financial Transaction with\nDate: 2027-01-15\nTitle: Visit\nAmount: 5000\nSuccessfully Submitted" ] ,
            'payment does not exist'              => [ 'DELETE' , '/financial/999' , [] , 'The selected financial transaction that you want to destroy Does Not Exist!' ] ,
            'patient sent'                        => [ 'POST'   , '/send_patient_to_doctor_room' , [ 'send_patient_to_doctors_room' => 'true' , 'appointment_id' => '{appointment}' ] , 'The Patient Successfully Sent to Doctors Room' ] ,
            'patient sent, nobody selected'       => [ 'POST'   , '/send_patient_to_doctor_room' , [ 'send_patient_to_doctors_room' => 'true' ] , "Send patient to doctor's room was not successfully done!\nPlease select one of the patient from list and then click on \"Send Patient to doctor's room\" Button" ] ,
            'patient sent, unknown appointment'   => [ 'POST'   , '/send_patient_to_doctor_room' , [ 'send_patient_to_doctors_room' => 'true' , 'appointment_id' => '999' ] , 'The Requested appointment id of Patient Does Not Exist!' ] ,
            'EHR does not exist'                  => [ 'GET'    , '/ehr/abc/abc' , [] , 'The Requested EHR Document Does Not Exist!' ] ,
        ];
    }

    public function test_the_message_of_a_patient_who_was_already_sent_is_plain_text()
    {
        $this->appointment->update([ 'appointment_status' => '0' ]);

        $page = $this->from('/home')->followingRedirects()->post('/send_patient_to_doctor_room' , [ 'send_patient_to_doctors_room' => 'true' , 'appointment_id' => $this->appointment->appointment_id ]);

        $this->assertSame('This Patient Was Already Sent to Doctors Room, So Nothing Was Recorded Again' , $this->messageOf($page));
    }

    public function test_the_message_of_a_canceled_patient_is_plain_text()
    {
        $this->appointment->update([ 'appointment_canceling_status' => 't' ]);

        $page = $this->from('/home')->followingRedirects()->post('/send_patient_to_doctor_room' , [ 'send_patient_to_doctors_room' => 'true' , 'appointment_id' => $this->appointment->appointment_id ]);

        $this->assertSame("The Patient Was NOT Sent to Doctors Room, Because This Appointment Is Canceled\nRestore the appointment first and then send the patient again" , $this->messageOf($page));
    }

    public function test_the_message_of_a_deleted_payment_is_plain_text()
    {
        $payment = \App\Models\financial_transaction::create([
            'financial_dr_related_id'      => $this->clinic_owner->id ,
            'financial_transaction_type'   => '+' ,
            'financial_transaction_date'   => '2027-01-15' ,
            'financial_transaction_amount' => 5000 ,
        ]);

        $page = $this->from('/home')->followingRedirects()->delete('/financial/'.$payment->financial_transaction_id);

        $this->assertSame('The selected financial transaction is Successfully Deleted' , $this->messageOf($page));
    }

    public function test_the_messages_of_the_settings_are_plain_text()
    {
        $fields = [ '_method' => 'put' , 'financial_management' => 'Visit' ];

        $errors = $this->from('/home')->put('/users/update' , $fields)->assertRedirect('/home')->getSession()->get('errors')->getBag('default');

        $this->assertSame("The services and prices were not saved.\nWrite every service like \"Visit: 5000\": a name with letters, a colon and the price.\nThe price must be a whole number, without a currency, a sign or a decimal point.\nPlease correct:\nVisit" , $errors->first('financial_management'));
    }

    public function test_a_banned_user_gets_a_plain_message_on_the_login_page()
    {
        $this->staff->update([ 'status' => config('global.ban') ]);

        $page = $this->actingAs($this->staff)->followingRedirects()->get('/home');

        $this->assertSame("You Are Banned! So you can not access to this page\nPlease, call to Administer to solve this problem" , $this->messageOf($page));
    }

    public function test_the_number_of_search_results_is_plain_text()
    {
        $dom = $this->parsePage($this->get('/patients/show?search_text=Smith'));

        $this->assertSame(1 , $dom->query('//h3/div[normalize-space(.)=\'1 results found for "Smith"\']')->length);
    }

    public function test_the_filters_of_the_financial_report_are_on_their_own_lines()
    {
        $page = $this->get('/financial/show?financial_report_from_date=2027-01-01&financial_report_to_date=2027-01-31&financial_transaction_child_dr_related_name=Dr+James&financial_transaction_title=Visit');

        // Without transactions the report is still shown with its heading
        $heading = $this->parsePage($page)->query('//*[@id="report_result"]//font')->item(0);
        $this->assertSame([ 'Report of Financial Transactions' , 'Dr James' , 'Visit' , 'From 2027-01-01 To 2027-01-31' ] , $this->linesOf($heading));
    }

    public function test_the_heading_of_a_saved_ehr_is_plain_text()
    {
        chdir(public_path());
        $ehr_document = \AppEHR\Models\PatientsEHRDocument::create([
            'EHR_document_patient_related_id' => $this->patient->patient_id ,
            'EHR_document_dr_related_id'      => $this->clinic_owner->id ,
        ]);

        $dom = $this->parsePage($this->get('/ehr/'.encryptDecrypt('encrypt' , $ehr_document->EHR_document_id).'/'.encryptDecrypt('encrypt' , "Mary O'Neil")));

        $heading = $dom->query('//span[contains(@class , "glyphicon-ok")]/parent::div')->item(0);
        $this->assertSame([ "The new EHR information for Mary O'Neil" , 'was successfully saved on the date '.date('Y/m/d') ] , $this->linesOf($heading));
    }

    /**
     * What the user reads in the green or red box, with a line break for every <br>.
     */
    private function messageOf(TestResponse $page): string
    {
        $messages = $this->parsePage($page)->query('//*[contains(@class , "alert") and @role="alert"]//*[self::h3 or self::h4]');
        $this->assertSame(1 , $messages->length , 'Messages on the page');

        return implode("\n" , $this->linesOf($messages->item(0)));
    }

    private function linesOf(\DOMNode $element): array
    {
        $lines = [ '' ];
        foreach ( $element->childNodes as $node )
        {
            $node->nodeName === 'br' ? $lines[] = '' : $lines[count($lines) - 1] .= $node->textContent ;
        }

        return array_values(array_filter(array_map(function ($line) { return trim(preg_replace('/\s+/' , ' ' , $line)); } , $lines) , 'strlen'));
    }

    private function fillIds(string $text): string
    {
        if( strpos($text , '{another_patient}') !== false )
        {
            $another_patient = $this->createPatientOf($this->clinic_owner , [ 'patient_mobile_number' => '09120000001' ]);
            $text            = str_replace('{another_patient}' , encryptDecrypt('encrypt' , $another_patient->patient_id) , $text);
        }

        return strtr($text , [
            '{patient}'     => encryptDecrypt('encrypt' , $this->patient->patient_id) ,
            '{appointment}' => $this->appointment->appointment_id ,
        ]);
    }
}
