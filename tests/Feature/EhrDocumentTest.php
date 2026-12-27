<?php
namespace Tests\Feature;

use App\Models\patients_general_info;
use App\Models\User;
use AppEHR\Models\PatientsEHRDocument;
use DOMXPath;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class EhrDocumentTest extends TestCase
{
    use SubmitsPageForms;

    private const HISTORY = [
        'patient_more_description'   => "First line\r\nSecond line" ,
        'patient_surgery_history'    => 'Appendix, 2010' ,
        'patient_disease_background' => 'MS' ,
        'patient_medication_history' => 'Avonex' ,
        'patient_allergies_history'  => 'Penicillin' ,
    ];
    private const CHARTS = [
        'keyboard_chart_1' => 'BP <120/80, stable' ,
        'keyboard_chart_2' => 'HbA1c <6.5% & fasting >100' ,
        'keyboard_chart_3' => '" onfocus="alert(1)' ,
        'keyboard_chart_4' => '<script>alert(1)</script>' ,
    ];

    /** @var User */
    private $clinic_owner ;
    /** @var patients_general_info */
    private $patient ;

    public function setUp(): void
    {
        parent::setUp();

        chdir(public_path());
        $this->clinic_owner = $this->createClinicOwner();
        $this->patient      = $this->createPatientOf($this->clinic_owner , self::HISTORY);
        $this->actingAs($this->clinic_owner);
    }

    public function test_all_four_charts_are_saved_and_shown()
    {
        $response = $this->saveForm(self::CHARTS);

        $document = PatientsEHRDocument::firstOrFail();
        $this->assertSame(array_values(self::CHARTS) , [ $document->EHR_document_chart_1 , $document->EHR_document_chart_2 , $document->EHR_document_chart_3 , $document->EHR_document_chart_4 ]);
        $shown = [ 'Chart 1' => self::CHARTS['keyboard_chart_1'] , 'Chart 2' => self::CHARTS['keyboard_chart_2'] , 'Chart 3' => self::CHARTS['keyboard_chart_3'] , 'Chart 4' => self::CHARTS['keyboard_chart_4'] ];
        $this->assertSame($shown , $this->chartsOn($this->parsePage($this->get($response->headers->get('Location')))));
        $this->assertSame($shown , $this->chartsOn($this->parsePage($this->formPage())));
    }

    #[DataProvider('momentsOfSaving')]
    public function test_the_heading_shows_the_date_on_which_the_record_was_saved(?string $moment , string $heading)
    {
        $this->travelTo('2027-03-01 12:00:00');
        $response = $this->saveForm([]);
        PatientsEHRDocument::query()->update([ 'created_at' => $moment === null ? null : now()->parse($moment)->setTimezone(config('app.timezone')) ]);
        $this->travelTo('2027-05-20 12:00:00');

        $title = $this->parsePage($this->get($response->headers->get('Location')))->query('//span[contains(@class , "glyphicon-ok")]/parent::div')->item(0);

        $this->assertStringEndsWith($heading , trim(preg_replace('/\s+/' , ' ' , $title->textContent)));
        $this->assertStringNotContainsString('2027/05/20' , $title->textContent);
    }

    public static function momentsOfSaving(): array
    {
        return [
            'months ago'                                       => [ '2027-03-01 12:00:00 Asia/Tehran' , 'was successfully saved on the date 2027/03/01' ] ,
            'after midnight in the clinic, before it in UTC'   => [ '2027-03-01 21:30:00 UTC'         , 'was successfully saved on the date 2027/03/02' ] ,
            'a record that was imported without its date'      => [ null                              , 'was successfully saved' ] ,
        ];
    }

    public function test_only_the_charts_with_a_value_are_shown()
    {
        $response = $this->saveForm([ 'keyboard_chart_3' => '0' ]);

        $document = PatientsEHRDocument::firstOrFail();
        $this->assertSame([ null , null , '0' , null ] , [ $document->EHR_document_chart_1 , $document->EHR_document_chart_2 , $document->EHR_document_chart_3 , $document->EHR_document_chart_4 ]);
        $this->assertSame([ 'Chart 3' => '0' ] , $this->chartsOn($this->parsePage($this->get($response->headers->get('Location')))));
        $this->assertSame([ 'Chart 3' => '0' ] , $this->chartsOn($this->parsePage($this->formPage())));
    }

    public function test_a_chart_that_does_not_fit_in_its_column_is_refused()
    {
        $this->saveForm([ 'keyboard_chart_1' => str_repeat('پ' , 255) ])->assertSessionHasNoErrors();
        $this->saveForm([ 'keyboard_chart_2' => str_repeat('پ' , 256) ])->assertSessionHasErrors('keyboard_chart_2');

        $this->assertDatabaseCount('patients_e_h_r_documents' , 1);
    }

    /**
     * The clinic hides a tab by leaving its title empty. Then the form does not have the fields of this tab.
     */
    #[DataProvider('hiddenTabs')]
    public function test_an_ehr_document_is_saved_when_tabs_are_hidden(array $hidden_tabs , array $missing_field_names)
    {
        $titles = explode(',' , $this->clinic_owner->cms_menu_title);
        $this->clinic_owner->update([ 'cms_menu_title' => implode(',' , array_replace($titles , array_fill_keys($hidden_tabs , ''))) ]);
        $typed = array_diff_key([
            'typed_keyboard_savabegh'     => 'Smoker' ,
            'patient_surgery_history'     => 'Knee, 2020' ,
            'keyboard_medications_picker' => 'Rebif' ,
            'keyboard_common_diet'        => 'No salt' ,
            'keyboard_common_return_date' => 'Two weeks' ,
        ] , array_flip($missing_field_names));

        $response = $this->saveForm($typed , $missing_field_names);

        $response->assertSessionHasNoErrors();
        $document = PatientsEHRDocument::firstOrFail();
        $this->assertStringContainsString('/ehr/'.encryptDecrypt('encrypt' , $document->EHR_document_id).'/' , $response->headers->get('Location'));
        $history_is_hidden = in_array(5 , $hidden_tabs , true);
        $this->assertSame(
            $history_is_hidden ? self::HISTORY : array_replace(self::HISTORY , [ 'patient_more_description' => self::HISTORY['patient_more_description'].', Smoker' , 'patient_surgery_history' => 'Knee, 2020' ]) ,
            $this->patient->fresh()->only(array_keys(self::HISTORY))
        );
        $this->assertSame([
            isset($typed['keyboard_medications_picker']) ? 'Rebif,' : null ,
            isset($typed['keyboard_common_diet']) ? 'No salt,' : null ,
            isset($typed['keyboard_common_return_date']) ? 'Two weeks,' : null ,
        ] , [ $document->EHR_document_prescribed_common_drug , $document->EHR_document_prescribed_common_diet , $document->EHR_document_prescribed_next_appointment ]);
        $this->get($response->headers->get('Location'))->assertOk();
    }

    public static function hiddenTabs(): array
    {
        $history = [ 'typed_keyboard_savabegh' , 'patient_more_description' , 'patient_surgery_history' , 'patient_disease_background' , 'patient_medication_history' , 'patient_allergies_history' ];

        return [
            'none'        => [ [] , [] ] ,
            'history'     => [ [ 5 ] , $history ] ,
            'drugs'       => [ [ 4 ] , [ 'keyboard_medications_picker' ] ] ,
            'diet'        => [ [ 3 ] , [ 'keyboard_common_diet' ] ] ,
            'return date' => [ [ 2 ] , [ 'keyboard_common_return_date' ] ] ,
            'charts'      => [ [ 9 ] , array_keys(self::CHARTS) ] ,
            'all'         => [ [ 0 , 1 , 2 , 3 , 4 , 5 , 9 ] , array_merge($history , [ 'keyboard_medications_picker' , 'keyboard_common_diet' , 'keyboard_common_return_date' ] , array_keys(self::CHARTS)) ] ,
        ];
    }

    public function test_typed_text_is_saved_when_the_clinic_has_no_predefined_lists()
    {
        $this->clinic_owner->update([ 'common_drug' => '' , 'common_diet' => '' , 'common_return_date' => '' ]);

        $response = $this->saveForm([
            'keyboard_medications_picker' => 'Rebif 44' ,
            'keyboard_common_diet'        => 'No salt' ,
            'keyboard_common_return_date' => 'Two weeks' ,
        ]);

        $document = PatientsEHRDocument::firstOrFail();
        $this->assertSame([ 'Rebif 44,' , 'No salt,' , 'Two weeks,' ] , [ $document->EHR_document_prescribed_common_drug , $document->EHR_document_prescribed_common_diet , $document->EHR_document_prescribed_next_appointment ]);
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('Rebif 44')->assertSee('No salt')->assertSee('Two weeks');
    }

    public function test_only_the_sent_parts_of_the_history_are_changed()
    {
        $encrypted_patient_id = encryptDecrypt('encrypt' , $this->patient->patient_id);

        $this->post('/ehr/'.$encrypted_patient_id.'/store' , [
            'encrypted_patient_id'      => $encrypted_patient_id ,
            'encrypted_patient_name'    => encryptDecrypt('encrypt' , 'Mary Smith') ,
            'patient_surgery_history'   => 'Knee, 2020' ,
            'patient_allergies_history' => '' ,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('patients_e_h_r_documents' , 1);
        $this->assertSame(array_replace(self::HISTORY , [ 'patient_surgery_history' => 'Knee, 2020' , 'patient_allergies_history' => null ]) , $this->patient->fresh()->only(array_keys(self::HISTORY)));
    }

    public function test_saving_the_ehr_form_keeps_the_line_breaks_of_the_description()
    {
        $this->saveForm([])->assertSessionHasNoErrors();
        $this->assertSame(self::HISTORY['patient_more_description'] , $this->patient->fresh()->patient_more_description);

        $this->saveForm([ 'patient_more_description' => "BP <120/80\r\n\r\n</textarea><script>alert(1)</script>" ]);
        $this->assertSame("BP <120/80\r\n\r\n</textarea><script>alert(1)</script>" , $this->patient->fresh()->patient_more_description);
        $dom = $this->parsePage($this->formPage());
        $this->assertSame("BP <120/80\n\n</textarea><script>alert(1)</script>" , str_replace("\r" , '' , $dom->query('//textarea[@name="patient_more_description"]')->item(0)->textContent));
        $this->assertSame(0 , $dom->query('//script[normalize-space(.)="alert(1)"]')->length);
    }

    #[DataProvider('pagesWithTheDescription')]
    public function test_the_lines_of_the_description_are_shown_under_each_other(string $address)
    {
        $this->patient->update([ 'patient_more_description' => "First <line>\r\nSecond line" ]);
        $this->createAppointmentOf($this->patient);

        $text = $this->parsePage($this->get($address))->query('//text()[contains(. , "More Description: First <line>")]');

        $this->assertGreaterThan(0 , $text->length);
        foreach ( $text as $first_line )
        {
            $this->assertSame('br' , $first_line->nextSibling->nodeName);
            $this->assertSame('Second line' , trim($first_line->nextSibling->nextSibling->textContent));
        }
    }

    public static function pagesWithTheDescription(): array
    {
        return [
            'list of today in the layout' => [ '/home' ] ,
            'appointments of a date'      => [ '/appointments/show?show_all_appointments_on_this_date='.date('Y-m-d') ] ,
        ];
    }

    private function formPage(): TestResponse
    {
        return $this->get('/ehr/create/'.encryptDecrypt('encrypt' , $this->patient->patient_id));
    }

    /**
     * Sends the rendered form with the given changes.
     */
    private function saveForm(array $typed_fields , array $missing_field_names = []): TestResponse
    {
        $address = '/ehr/'.encryptDecrypt('encrypt' , $this->patient->patient_id).'/store';
        $fields  = $this->unchangedFields($this->parsePage($this->formPage()) , url($address));
        $this->assertSame([] , array_diff_key($typed_fields , $fields) , 'The form does not have these fields');
        $this->assertSame([] , array_intersect_key($fields , array_flip($missing_field_names)) , 'The form still has these fields');

        return $this->post($address , $this->asPhpReceives($typed_fields + $fields));
    }

    /**
     * @return array the shown values with their titles
     */
    private function chartsOn(DOMXPath $dom): array
    {
        $this->assertSame(0 , $dom->query('//script[normalize-space(.)="alert(1)"] | //*[@onfocus="alert(1)"]')->length);
        $charts = [];
        foreach ( $dom->query('//*[@class="ehr-chart"]') as $chart )
        {
            $charts[trim($dom->query('./preceding-sibling::text()' , $chart)->item(0)->textContent)] = trim($chart->textContent);
        }

        return $charts;
    }
}
