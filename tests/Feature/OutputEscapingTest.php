<?php
namespace Tests\Feature;

use AppEHR\Models\PatientsEHRDocument;
use App\Models\financial_transaction;
use App\Models\GuidelineReview;
use App\Models\patients_appointment;
use App\Models\patients_general_info;
use App\Models\patients_photo;
use App\Models\PhotoEmbedding;
use App\Models\User;
use DOMXPath;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FakesAiService;
use Tests\GuidelineFixtures;
use Tests\SubmitsPageForms;
use Tests\TestCase;

/**
 * Every value is saved straight in the database, so these tests do not depend on any cleaning of the input.
 */
class OutputEscapingTest extends TestCase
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
    /** @var PatientsEHRDocument */
    private $ehr_document ;
    /** @var string */
    private $working_directory ;

    public function setUp(): void
    {
        parent::setUp();

        // The EHR views include the layout with a path relative to the public folder
        $this->working_directory = getcwd();
        chdir(public_path());

        $settings = [
            'phone_number'            => $this->attackIn('phone_number') ,
            'college_branch'          => $this->attackIn('college_branch') ,
            'contact_address'         => $this->attackIn('contact_address') ,
            'clinic_doctors_name'     => $this->attackIn('clinic_doctor') ,
            'common_hypersensitivity' => $this->attackIn('hypersensitivity_1').','.$this->attackIn('hypersensitivity_2') ,
            'common_drug'             => $this->attackIn('common_drug') ,
            'common_diet'             => $this->attackIn('common_diet') ,
            'common_return_date'      => $this->attackIn('common_return_date') ,
            'financial_management'    => $this->attackIn('service').': '.$this->attackIn('price') ,
            'cms_menu_title'          => implode(',' , array_map(function ($position) { return $this->attackIn('menu_'.$position); } , range(0 , 28))) ,
            // Shows the parts of the pages about the messenger bot too
            'telegram'                => 'true' ,
        ];
        $this->clinic_owner = $this->createClinicOwner([ 'name' => $this->attackIn('Owner_name') ] + $settings);
        $staff = $this->createClinicOwner([
            'name'       => $this->attackIn('Staff_name') ,
            'parent_id'  => $this->clinic_owner->id ,
            'user_level' => config('global.admin_level') ,
        ] + $settings);

        $this->patient = $this->createPatientOf($this->clinic_owner , [
            'patient_first_name'            => $this->attackIn('first_name') ,
            'patient_last_name'             => $this->attackIn('last_name') ,
            'patient_last_appointment_date' => $this->attackIn('last_date') ,
            'patient_birth_day'             => $this->attackIn('birth_day') ,
            'patient_nationality_number'    => $this->attackIn('nationality_number') ,
            'patient_address'               => $this->attackIn('address') ,
            'patient_phone_number'          => $this->attackIn('patient_phone') ,
            'patient_mobile_number'         => $this->attackIn('mobile_number') ,
            'patient_email_address'         => $this->attackIn('email_address') ,
            'patient_surgery_history'       => $this->attackIn('surgery_history') ,
            'patient_disease_background'    => $this->attackIn('disease_background') ,
            'patient_medication_history'    => $this->attackIn('medication_history') ,
            'patient_allergies_history'     => $this->attackIn('allergies_history') ,
            'patient_more_description'      => $this->attackIn('more_description') ,
        ]);
        $this->appointment = $this->createAppointmentOf($this->patient , [
            'appointment_time'                      => $this->attackIn('10:00') ,
            'appointment_service_type'              => $this->attackIn('service_type') ,
            'appointment_child_dr_related_name'     => $this->attackIn('doctor_of_appointment') ,
            'appointment_received_financial_status' => '1'.$this->attackIn('received') ,
        ]);
        // The table of free times shows the names of the patients of this time
        $this->createAppointmentOf($this->patient , [ 'appointment_date' => '2027-01-15' , 'appointment_time' => '10:00' ]);

        foreach ( [ '+' => 'received' , '-' => 'paid' ] as $type => $name )
        {
            financial_transaction::create([
                'financial_dr_related_id'                     => $this->clinic_owner->id ,
                'financial_patient_related_id'                => $this->patient->patient_id ,
                'financial_transaction_type'                  => $type ,
                'financial_transaction_date'                  => date('Y-m-d').$this->attackIn($name.'_date') ,
                'financial_transaction_time'                  => $this->attackIn($name.'_time') ,
                'financial_transaction_title'                 => $this->attackIn($name.'_title') ,
                'financial_transaction_amount'                => 5000 ,
                'financial_transaction_child_dr_related_name' => $this->attackIn($name.'_doctor') ,
            ]);
        }

        $this->actingAs($this->clinic_owner);
        patients_photo::create([
            'patients_photos_file_name'          => $this->attackIn('photo_name') ,
            'patients_photos_file_description'   => $this->attackIn('photo_description') ,
            'patients_photos_patient_related_id' => $this->patient->patient_id ,
            'patients_photos_dr_related_id'      => $this->clinic_owner->id ,
        ]);
        $this->ehr_document = PatientsEHRDocument::create([
            'EHR_document_patient_related_id'          => $this->patient->patient_id ,
            'EHR_document_dr_related_id'               => $this->clinic_owner->id ,
            'EHR_document_prescribed_common_drug'      => $this->attackIn('prescribed_drug') ,
            'EHR_document_prescribed_common_diet'      => $this->attackIn('prescribed_diet') ,
            'EHR_document_prescribed_next_appointment' => $this->attackIn('prescribed') ,
            'EHR_document_related_clinic_doctor_name'  => $this->attackIn('Doctor') ,
            'EHR_document_chart_1'                     => $this->attackIn('value_of_chart_1') ,
            'EHR_document_chart_2'                     => $this->attackIn('value_of_chart_2') ,
            'EHR_document_chart_3'                     => $this->attackIn('value_of_chart_3') ,
            'EHR_document_chart_4'                     => $this->attackIn('value_of_chart_4') ,
        ]);
        // ActivityLog::record() writes none of these texts, only somebody with access to the database can
        DB::table('activity_logs')->insert([
            'clinic_id'     => $this->clinic_owner->id ,
            'actor_user_id' => $staff->id ,
            'action'        => $this->attackIn('logged_action') ,
            'route_name'    => $this->attackIn('logged_route') ,
            'method'        => $this->attackIn('logged_method') ,
            'entity_type'   => $this->attackIn('logged_entity') ,
            'entity_id'     => 1 ,
        ]);
    }

    public function tearDown(): void
    {
        chdir($this->working_directory);
        parent::tearDown();
    }

    /**
     * @param array $shown_values the page has to show these values exactly as they are saved
     */
    #[DataProvider('pages')]
    public function test_a_page_shows_saved_values_only_as_text(string $address , array $shown_values)
    {
        $dom = $this->openPage($address);

        $this->assertNothingInjected($dom);
        $this->assertShown($shown_values , $dom);
    }

    public static function pages(): array
    {
        $report   = '/financial/show?financial_report_from_date=2000-01-01&financial_report_to_date=2100-01-01&financial_transaction_child_dr_related_name=&financial_transaction_title=' ;
        $settings = [ 'phone_number' , 'college_branch' , 'contact_address' , 'clinic_doctor' , 'hypersensitivity_1' , 'common_drug' , 'common_diet' , 'common_return_date' , 'service' , 'price' , 'menu_0' , 'menu_5' , 'menu_13' , 'menu_14' , 'menu_28' ] ;

        return [
            'home, with the layout'     => [ '/home' , [ 'Owner_name' , 'menu_14' , 'menu_15' , 'menu_16' , 'menu_20' , 'menu_24' , 'menu_25' , 'menu_28' , 'first_name' , 'last_name' , 'mobile_number' , '10:00' , 'service_type' , 'doctor_of_appointment' , 'service' , 'price' , 'received' ] ] ,
            'patient search'            => [ '/patients' , [] ] ,
            'patient search, results'   => [ '/patients/show?search_text=0912' , [ 'found_first_name' , 'found_last_name' , 'found_nationality_number' ] ] ,
            'new patient'               => [ '/patients/create' , [] ] ,
            'patient'                   => [ '/patients/{patient}/edit' , [ 'first_name' , 'last_name' , 'last_date' , 'birth_day' , 'nationality_number' , 'address' , 'patient_phone' , 'mobile_number' , 'email_address' , 'surgery_history' , 'disease_background' , 'medication_history' , 'allergies_history' , 'more_description' , '10:00' , 'doctor_of_appointment' , 'received' ] ] ,
            'appointments'              => [ '/appointments' , [] ] ,
            'appointments of a date'    => [ '/appointments/show?show_all_appointments_on_this_date='.date('Y-m-d') , [ 'first_name' , 'last_name' , 'mobile_number' , '10:00' , 'service_type' , 'doctor_of_appointment' , 'service' , 'price' , 'received' ] ] ,
            'free times'                => [ '/appointments/create/{patient}/2027-01-15' , [ 'clinic_doctor' , 'service' , 'first_name' , 'last_name' , 'mobile_number' ] ] ,
            'financial main page'       => [ '/financial/main_page' , [ 'menu_21' , 'menu_22' ] ] ,
            'financial report, form'    => [ '/financial' , [ 'clinic_doctor' , 'service' ] ] ,
            'financial report'          => [ $report , [ 'received_date' , 'received_time' , 'received_title' , 'received_doctor' , 'paid_date' , 'paid_time' , 'paid_title' , 'paid_doctor' ] ] ,
            'new financial transaction' => [ '/financial/create' , [ 'clinic_doctor' , 'service' , 'received_title' , 'received_doctor' , 'paid_date' , 'paid_time' , 'paid_title' , 'paid_doctor' ] ] ,
            'settings'                  => [ '/users/edit' , $settings ] ,
            'settings of the staff'     => [ '/users/edit_group' , array_merge([ 'Staff_name' ] , $settings) ] ,
            'new staff member'          => [ '/users/create' , [] ] ,
            'activity log'              => [ '/users/activities_logs' , [ 'Staff_name' , 'logged_action' , 'logged_entity' ] ] ,
            'AI status'                 => [ '/ai/status' , [] ] ,
            'AI inspector'              => [ '/ai/inspector' , [] ] ,
            // The time of this appointment is no time, so there is no form
            'schedule check'            => [ '/appointments/{appointment}/schedule_check' , [] ] ,
            'password'                  => [ '/users/edit_password' , [] ] ,
            'EHR form'                  => [ '/ehr/create/{patient}' , [ 'value_of_chart_1' , 'value_of_chart_2' , 'value_of_chart_3' , 'value_of_chart_4' , 'menu_11' , 'menu_12' , 'first_name' , 'last_name' , 'birth_day' , 'surgery_history' , 'disease_background' , 'medication_history' , 'allergies_history' , 'more_description' , 'hypersensitivity_1' , 'common_drug' , 'common_diet' , 'common_return_date' , 'prescribed_drug' , 'prescribed_diet' , 'prescribed' , 'Doctor' , 'photo_description' , 'menu_0' , 'menu_1' , 'menu_2' , 'menu_3' , 'menu_4' , 'menu_5' , 'menu_9' , 'menu_10' , 'menu_13' ] ] ,
            'saved EHR'                 => [ '/ehr/{ehr}/{name}' , [ 'value_of_chart_1' , 'value_of_chart_2' , 'value_of_chart_3' , 'value_of_chart_4' , 'menu_10' , 'menu_11' , 'menu_12' , 'menu_13' , 'name_in_the_address' , 'college_branch' , 'prescribed_drug' , 'prescribed_diet' , 'prescribed' , 'menu_2' , 'menu_3' , 'menu_4' ] ] ,
        ];
    }

    public function test_the_result_of_the_medication_check_is_shown_only_as_text()
    {
        $this->turnClinicalChecksOn();
        // All entries of the record are on the page, because the service does not understand them
        $this->fakeAiService(function (Request $request)
        {
            $answer = $this->contentOfAnswer($request);
            foreach ( $answer['result']['coverage'] as &$entry )
            {
                $entry['status'] = $entry['status'] === 'checked' ? 'unclear' : 'redacted';
            }
            return $this->signedAnswer($request , [ 'result' => [ 'outcome' => 'incomplete' ] + $answer['result'] ] + $answer);
        });

        $dom = $this->parsePage($this->post(route('ehr.check_saved' , encryptDecrypt('encrypt' , $this->ehr_document->EHR_document_id))));

        $this->assertNothingInjected($dom);
        $this->assertShown([ 'first_name' , 'last_name' ] , $dom);
        foreach ( [ 'prescribed_drug' , 'surgery_history' , 'disease_background' , 'medication_history' , 'allergies_history' , 'more_description' ] as $field )
        {
            // The sign ";" ends an entry
            $entry = strstr($this->attackIn($field) , ';' , true);
            $this->assertSame(1 , $dom->query('//*[@id="not_checked"]/li[contains(. , "'.$field.'") and contains(. , "<script>alert(1)</script>")]')->length , $entry);
        }
    }

    public function test_the_result_of_the_photo_check_is_shown_only_as_text()
    {
        $this->turnClinicalChecksOn();
        Storage::fake('ehr_photos' , config('filesystems.disks.ehr_photos'));
        $photo   = patients_photo::firstOrFail();
        // No attack in the name of the file, because Windows does not allow its signs
        $photo->update([ 'patients_photos_file_name' => 'photo.jpg' ]);
        Storage::disk('ehr_photos')->put($photo->pathOfFile() , file_get_contents(self::inventedPhoto('ring.jpg')));
        $changes = [];
        $this->fakeAiService(function (Request $request) use (&$changes)
        {
            $answer = $this->contentOfAnswer($request);
            $answer['result'] = array_replace_recursive($answer['result'] , $changes);
            return $this->signedAnswer($request , $answer);
        });
        $address = route('ehr.check_photo' , encryptDecrypt('encrypt' , $photo->patients_photos_id));
        // A similar photo of another patient, with an attack in its title too
        $similar = $photo->replicate();
        $similar->save();
        PhotoEmbedding::remember($similar , 'x' , self::embeddingOf('ring.jpg'));

        $this->assertNothingInjected($this->parsePage($this->get(route('ehr.create' , encryptDecrypt('encrypt' , $this->patient->patient_id)))->assertSee($address , false)));
        $dom = $this->parsePage($this->post($address)->assertOk());
        $this->assertNothingInjected($dom);
        $this->assertShown([ 'first_name' , 'last_name' ] , $dom);
        $this->assertSame(3 , $dom->query('//*[@role="main"]//img')->length);
        $this->assertSame('Photo #'.$similar->patients_photos_id , $dom->query('//*[@id="photo_similar"]//a')->item(0)->textContent);
        $this->assertStringNotContainsString('photo_description' , $dom->query('//*[@id="photo_similar"]')->item(0)->textContent);

        // A preview that is no picture never gets into the page, and neither does an unknown name of a shape
        $attacks = [ [ 'shape' => [ 'name' => $this->attackIn('shape') ] ] , [ 'shape' => [ 'model' => $this->attackIn('model') ] ] , [ 'shape' => [ 'scores' => [ $this->attackIn('score') => 0.0 ] ] ] ];
        foreach ( [ $this->attackIn('preview') , 'data:image/svg+xml;base64,'.base64_encode('<svg onload="alert(1)"/>') , base64_encode($this->attackIn('preview')) , 'javascript:alert(1)' ] as $preview )
        {
            array_push($attacks , [ 'previews' => [ 'frame' => $preview ] ] , [ 'previews' => [ 'heatmap' => $preview ] ]);
        }
        array_push($attacks , [ 'similar' => [ [ 'id' => $this->attackIn('similar_id') ] ] ] , [ 'similar' => [ [ 'permille' => $this->attackIn('permille') ] ] ] , [ 'similar' => [ [ 'title' => $this->attackIn('title') ] ] ] , [ 'similar' => $this->attackIn('similar') ] , [ 'embedding' => $this->attackIn('embedding') ]);
        // A photo can be checked ten times a minute
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        foreach ( $attacks as $changes )
        {
            $dom = $this->parsePage($this->post($address)->assertOk()->assertSee('Nothing was checked'));
            $this->assertNothingInjected($dom);
            $this->assertSame(0 , $dom->query('//*[@role="main"]//img')->length);
        }
    }

    public function test_the_text_of_a_guideline_is_shown_only_as_text()
    {
        $this->turnClinicalChecksOn();
        $this->fakeGuidelineDisk();
        $guideline = $this->createGuidelineOf($this->clinic_owner , [ 'title' => $this->attackIn('guideline_title') , 'status' => 'extracted' ]);
        $entry     = $this->createEntryOf($guideline , [ 'section' => $this->attackIn('section') , 'original_text' => $this->attackIn('quote') , 'refined_text' => $this->attackIn('refined') , 'status' => 'confirmed' , 'trust_level' => 1 ]);
        GuidelineReview::add($entry , 'confirm' , $this->clinic_owner->id);

        foreach ( [ '/guidelines' => [ 'guideline_title' ] , '/guidelines/'.$guideline->id.'?status=all' => [ 'guideline_title' , 'section' , 'quote' , 'refined' , 'Owner_name' ] ] as $address => $names )
        {
            $dom = $this->parsePage($this->get($address)->assertOk());
            $this->assertNothingInjected($dom);
            $this->assertShown($names , $dom);
        }
    }

    public function test_the_answer_of_the_guidelines_and_the_question_are_shown_only_as_text()
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $this->fakeGuidelineDisk();
        $guideline = $this->createGuidelineOf($this->clinic_owner , [ 'title' => $this->attackIn('guideline_title') , 'status' => 'extracted' ]);
        $entry     = $this->createEntryOf($guideline , [ 'section' => $this->attackIn('section') , 'original_text' => $this->attackIn('quote') , 'refined_text' => $this->attackIn('refined') , 'status' => 'confirmed' , 'trust_level' => 1 ]);
        GuidelineReview::add($entry , 'confirm' , $this->clinic_owner->id);

        $dom = $this->parsePage($this->post('/guidelines/ask' , [ 'question' => $this->attackIn('question') ])->assertOk());

        $this->assertNothingInjected($dom);
        $this->assertShown([ 'guideline_title' , 'section' , 'quote' , 'refined' , 'Owner_name' , 'question' ] , $dom);
    }

    public function test_a_written_answer_is_shown_only_as_text()
    {
        $this->turnClinicalChecksOn();
        $this->fakeGuidelineDisk();
        $guideline = $this->createGuidelineOf($this->clinic_owner , [ 'title' => $this->attackIn('guideline_title') , 'status' => 'extracted' ]);
        $newer     = $this->createEntryOf($guideline , [ 'section' => $this->attackIn('section') , 'status' => 'confirmed' , 'trust_level' => 1 , 'instruction_like' => true ]);
        $older     = $this->createEntryOf($guideline , [ 'section' => $this->attackIn('other_section') , 'original_text' => $this->attackIn('quote') , 'status' => 'confirmed' , 'trust_level' => 1 ]);
        $conflict  = false;
        $this->fakeAiService(function ($request) use (&$conflict , $newer , $older)
        {
            $answer = $this->contentOfAnswer($request);
            if( ($answer['result']['outcome'] ?? null) === 'ranked' )
            {
                $answer['result']['decision'] = ($conflict
                    ? [ 'disposition' => 'CONFLICT_WARNING' , 'reasons' => [ 'passages_disagree' ] , 'conflicts' => [ [ 'first' => $newer->id , 'second' => $older->id , 'kind' => 'one_forbids' ] ] ]
                    : [ 'reasons' => [ 'passages_quoted' , 'answer_supported' ] , 'answer' => [ [ 'text' => $this->attackIn('written') , 'passage' => $older->id ] ] , 'check' => [ 'score' => 0.9 , 'order_difference' => 0.1 ] ]
                ) + $answer['result']['decision'];
            }
            return $this->signedAnswer($request , $answer);
        });

        foreach ( [ [ 'written' , 'quote' ] , [ 'guideline_title' , 'other_section' , 'quote' ] ] as $names )
        {
            $dom = $this->parsePage($this->post('/guidelines/ask' , [ 'question' => 'x' ])->assertOk());
            $this->assertNothingInjected($dom);
            $this->assertShown($names , $dom);
            $conflict = true;
        }
    }

    public function test_a_wrong_upload_shows_the_typed_title_only_as_text()
    {
        $this->turnClinicalChecksOn();
        $this->from('/guidelines/create')->post('/guidelines' , [ 'title' => $this->attackIn('typed_title') , 'language' => [ 'x' ] ]);

        $dom = $this->parsePage($this->get('/guidelines/create')->assertOk());

        $this->assertNothingInjected($dom);
        $this->assertShown([ 'typed_title' ] , $dom);
    }

    public function test_the_schedule_check_shows_names_and_typed_values_only_as_text()
    {
        $this->turnClinicalChecksOn();
        $this->appointment->update([ 'appointment_time' => '10:00' ]);
        $typed = [ 'steps' => [] , 'relations' => [] ];
        foreach ( [ 'kind' , 'start_day' , 'start_time' , 'end_day' , 'end_time' , 'minimum_minutes' ] as $field )
        {
            $typed['steps'][2][$field] = $this->attackIn('typed_'.$field);
        }
        foreach ( [ 'first' , 'phrase' , 'second' ] as $field )
        {
            $typed['relations'][1][$field] = $this->attackIn('typed_'.$field);
        }
        $address = route('appointments.schedule_check' , $this->appointment->appointment_id);

        // First as after a wrong request, then the wrong request itself
        $this->withSession([ '_old_input' => $typed ]);
        $dom = $this->parsePage($this->get($address)->assertOk());
        $this->assertNothingInjected($dom);
        $this->assertStringContainsString($this->attackIn('first_name') , $dom->query('//*[@role="main"]//strong')->item(0)->textContent);
        foreach ( [ 'start_time' , 'end_time' , 'minimum_minutes' ] as $field )
        {
            $this->assertSame($this->attackIn('typed_'.$field) , $dom->query('//input[@name="steps[2]['.$field.']"]')->item(0)->getAttribute('value'));
        }

        $this->from($address)->followingRedirects()->post($address , [ 'steps' => [ '2"><script>alert(1)</script>' => 'x' ] , 'relations' => $this->attackIn('typed_relations') ] );
        $this->from($address)->post($address , $typed)->assertRedirect($address)->assertSessionHasErrors();
        $dom = $this->parsePage($this->get($address)->assertOk());
        $this->assertNothingInjected($dom);

        // A list or a text in the place of the other
        foreach ( [ [ 'steps' => 'text' , 'relations' => 'text' ] , [ 'steps' => [ 2 => 'text' ] , 'relations' => [ 1 => [ 'first' => [ 'a' => [ 'b' ] ] ] ] ] ] as $wrong )
        {
            $this->from($address)->post($address , $wrong)->assertRedirect($address)->assertSessionHasErrors();
            $this->get($address)->assertOk()->assertSee('id="check_schedule"' , false);
        }
    }

    public function test_the_result_of_the_schedule_check_is_shown_only_as_text()
    {
        $this->turnClinicalChecksOn();
        $this->fakeAiService();
        $this->appointment->update([ 'appointment_time' => '10:00' ]);

        $dom = $this->parsePage($this->post(route('appointments.schedule_check.run' , $this->appointment->appointment_id) , [ 'steps' => [ 2 => [ 'kind' => 'fasting' , 'minimum_minutes' => '30' ] ] ])->assertOk());

        $this->assertSame(1 , $dom->query('//*[@id="check_outcome"]')->length);
        $this->assertNothingInjected($dom);
        $this->assertShown([ 'first_name' , 'last_name' ] , $dom);
    }

    #[DataProvider('pagesWithCanceledAppointments')]
    public function test_a_page_shows_a_canceled_appointment_only_as_text(string $address , array $shown_values)
    {
        $this->appointment->update([ 'appointment_canceling_status' => 't' ]);

        $dom = $this->openPage($address);

        $this->assertNothingInjected($dom);
        $this->assertShown($shown_values , $dom);
        $this->assertGreaterThan(0 , $dom->query('//button[@formaction="'.route('appointments.restore' , $this->appointment->appointment_id).'"]')->length);
    }

    public static function pagesWithCanceledAppointments(): array
    {
        $values = [ 'first_name' , 'last_name' , 'mobile_number' , '10:00' , 'service_type' , 'doctor_of_appointment' ];

        return [
            'home, with the layout'  => [ '/home' , $values ] ,
            'appointments of a date' => [ '/appointments/show?show_all_appointments_on_this_date='.date('Y-m-d') , $values ] ,
            'patient'                => [ '/patients/{patient}/edit' , [ '10:00' , 'doctor_of_appointment' ] ] ,
        ];
    }

    /**
     * After a failed validation the form is filled with what the user typed.
     */
    #[DataProvider('formsWithTypedValues')]
    public function test_a_form_shows_typed_values_only_as_text(string $address , array $typed_fields)
    {
        $this->withSession([ '_old_input' => array_combine($typed_fields , array_map([ $this , 'attackIn' ] , $typed_fields)) ]);

        $dom = $this->openPage($address);

        $this->assertNothingInjected($dom);
        $this->assertShown($typed_fields , $dom);
    }

    public static function formsWithTypedValues(): array
    {
        return [
            'new patient'               => [ '/patients/create' , [ 'patient_first_name' , 'patient_last_name' , 'patient_mobile_number' , 'patient_nationality_number' , 'patient_last_appointment_date' , 'patient_birth_day' , 'patient_address' , 'patient_phone_number' , 'patient_email_address' , 'patient_surgery_history' , 'patient_disease_background' , 'patient_medication_history' , 'patient_allergies_history' , 'patient_more_description' ] ] ,
            'new financial transaction' => [ '/financial/create' , [ 'amount_of_payment' , 'financial_transaction_date' , 'medical_document_number' , 'financial_transaction_time' ] ] ,
            'financial report'          => [ '/financial' , [ 'financial_report_from_date' , 'financial_report_to_date' ] ] ,
            'new staff member'          => [ '/users/create' , [ 'name' , 'email' , 'phone' ] ] ,
        ];
    }

    #[DataProvider('pagesWithMessages')]
    public function test_a_message_is_shown_only_as_text(string $address , bool $logged_in)
    {
        $logged_in ?: auth()->logout();
        $this->withSession([
            'success_message' => $this->attackIn('message') ,
            'errors'          => (new \Illuminate\Support\ViewErrorBag())->put('default' , new \Illuminate\Support\MessageBag([ 'field' => [ $this->attackIn('error') ] ])) ,
        ]);

        $dom = $this->openPage($address);

        $this->assertNothingInjected($dom);
        $this->assertShown([ 'message' , 'error' ] , $dom);
    }

    public static function pagesWithMessages(): array
    {
        return [
            'layout' => [ '/home' , true ] ,
            'login'  => [ '/login' , false ] ,
        ];
    }

    public function test_the_name_of_the_doctor_in_the_address_is_shown_only_as_text()
    {
        // Only these characters are accepted in this part of the address
        $name = '<b onfocus=x>Dr James' ;

        $dom = $this->openPage('/ehr/create/{patient}/{appointment}/'.rawurlencode($name));

        $this->assertNothingInjected($dom);
        $this->assertSame($name , $dom->query('//input[@name="EHR_document_related_clinic_doctor_name"]')->item(0)->getAttribute('value'));
    }

    public function test_the_charts_of_the_financial_report_get_the_saved_values()
    {
        $scripts = $this->get('/financial/show?financial_report_from_date=2000-01-01&financial_report_to_date=2100-01-01&financial_transaction_child_dr_related_name=&financial_transaction_title=')->getContent();

        preg_match_all('/labels: (\[.*?\]),/' , $scripts , $labels);
        preg_match_all('/data: (\[[^\]]*\])/' , $scripts , $amounts);

        $this->assertSame([ [ date('Y-m-d').$this->attackIn('received_date') ] , [ date('Y-m-d').$this->attackIn('paid_date') ] ] , array_map('json_decode' , $labels[1]));
        $this->assertSame([ [ 5000 ] , [ 5000 ] ] , array_map('json_decode' , $amounts[1]));
    }

    #[DataProvider('pagesWithShortServiceNames')]
    public function test_a_long_persian_service_name_is_cut_between_letters(string $address)
    {
        $this->appointment->update([ 'appointment_service_type' => 'a'.str_repeat('پ' , 40) ]);

        $names = $this->openPage($address)->query('//span[starts-with(@title , "a")]');

        $this->assertGreaterThan(0 , $names->length);
        foreach ( $names as $name )
        {
            $this->assertSame('a'.str_repeat('پ' , 29).'...' , trim($name->textContent));
        }
    }

    public static function pagesWithShortServiceNames(): array
    {
        return [
            'layout'                 => [ '/home' ] ,
            'appointments of a date' => [ '/appointments/show?show_all_appointments_on_this_date='.date('Y-m-d') ] ,
        ];
    }

    /**
     * Leaves the attribute it is written in, and also adds an element when it is written between two tags.
     */
    private function attackIn(string $field): string
    {
        return $field.'" onfocus="alert(1)"><script>alert(1)</script>&lt;\'' ;
    }

    private function openPage(string $address): DOMXPath
    {
        if( strpos($address , 'search_text') !== false )
        {
            // The search accepts only letters and numbers, so the other values of the found patient carry the attack
            $this->createPatientOf($this->clinic_owner , [
                'patient_first_name'         => $this->attackIn('found_first_name') ,
                'patient_last_name'          => $this->attackIn('found_last_name') ,
                'patient_nationality_number' => $this->attackIn('found_nationality_number') ,
                'patient_mobile_number'      => '0912' ,
            ]);
        }

        return $this->parsePage($this->get(strtr($address , [
            '{patient}'     => encryptDecrypt('encrypt' , $this->patient->patient_id) ,
            '{appointment}' => $this->appointment->appointment_id ,
            '{ehr}'         => encryptDecrypt('encrypt' , $this->ehr_document->EHR_document_id) ,
            '{name}'        => encryptDecrypt('encrypt' , $this->attackIn('name_in_the_address')) ,
        ])));
    }

    private function assertNothingInjected(DOMXPath $dom): void
    {
        $this->assertSame(0 , $dom->query('//*[@onfocus]')->length , 'A value added an attribute to the page');
        $this->assertSame(0 , $dom->query('//script[normalize-space(.)="alert(1)"]')->length , 'A value added a script to the page');
    }

    private function assertShown(array $fields , DOMXPath $dom): void
    {
        $shown = '' ;
        foreach ( $dom->query('//text()[not(parent::script)] | //@*') as $node )
        {
            $shown .= $node->nodeValue."\n" ;
        }
        foreach ( $fields as $field )
        {
            // Without regard to case, because the layout capitalizes the name of the user
            $this->assertNotFalse(stripos($shown , $this->attackIn($field)) , 'Not shown as it is saved: '.$field);
        }
    }
}
