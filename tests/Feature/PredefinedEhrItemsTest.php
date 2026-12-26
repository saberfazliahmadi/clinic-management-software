<?php
namespace Tests\Feature;

use App\Models\patients_general_info;
use App\Models\User;
use AppEHR\Models\PatientsEHRDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

/**
 * The clinic writes its own lists in the settings, so an item can have any name.
 * PHP changes spaces and dots in the name of a field to "_", so an item has to be sent as a value.
 */
class PredefinedEhrItemsTest extends TestCase
{
    use SubmitsPageForms;

    /** @var User */
    private $clinic_owner ;
    /** @var patients_general_info */
    private $patient ;

    public function setUp(): void
    {
        parent::setUp();

        chdir(public_path());
        $this->clinic_owner = $this->createClinicOwner();
        $this->patient      = $this->createPatientOf($this->clinic_owner , [ 'patient_more_description' => 'Smoker' ]);
        $this->actingAs($this->clinic_owner);
    }

    #[DataProvider('names')]
    public function test_a_selected_item_of_every_list_is_saved_with_its_name(string $name)
    {
        $this->defineInEveryList('First,'.$name.',Last');
        $dom = $this->parsePage($this->formPage());

        $response = $this->submit($dom , $this->selectDrug($dom , $name , 'هفتگی') + [
            $this->listIn($dom , 'patient_medical_records') => [ $name ] ,
            $this->listIn($dom , 'rejim')                   => [ $name ] ,
            $this->listIn($dom , 'common_return_date')      => [ $name ] ,
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertSaved($name.' = هفتگی,' , $name.',' , $name.',');
        $this->assertSame('Smoker, '.$name , $this->patient->fresh()->patient_more_description);
        $this->get($response->headers->get('Location'))->assertOk()->assertSee($name.' = هفتگی');
    }

    public static function names(): array
    {
        return [
            'one word'                    => [ 'Rebif' ] ,
            'space'                       => [ 'Vitamin D' ] ,
            'dot and space'               => [ 'B. Complex' ] ,
            'dots'                        => [ 'Co.Trimoxazole 2.5 mg' ] ,
            'underscore'                  => [ 'Folic_Acid' ] ,
            'brackets'                    => [ 'Calcium [500] D' ] ,
            'open bracket'                => [ 'Zinc [50' ] ,
            'Persian half-space'          => [ 'آهسته‌رهش' ] ,
            'Persian, half-space and dot' => [ 'قرص آهسته‌رهش ۲.۵' ] ,
            'signs of HTML and addresses' => [ 'Insulin "R" <10 & 50% + \'N\' = #1' ] ,
            'a field of the form'         => [ 'keyboard_common_diet' ] ,
            'number'                      => [ '0' ] ,
        ];
    }

    public function test_names_that_differ_only_in_the_changed_signs_are_different_drugs()
    {
        $this->defineInEveryList('Vitamin D,Vitamin.D,Vitamin_D');
        $dom = $this->parsePage($this->formPage());

        $this->submit($dom , $this->selectDrug($dom , 'Vitamin.D' , 'هفتگی') + $this->selectDrug($dom , 'Vitamin_D' , 'ماهانه'));

        $this->assertSaved('Vitamin.D = هفتگی,Vitamin_D = ماهانه,' , null , null);
    }

    public function test_a_typed_drug_is_not_glued_to_the_last_selected_one()
    {
        $this->defineInEveryList('Rebif,Vitamin D');
        $dom = $this->parsePage($this->formPage());

        $this->submit($dom , $this->selectDrug($dom , 'Vitamin D' , 'هفتگی') + [ 'keyboard_medications_picker' => 'Aspirin 100' ]);

        $this->assertSaved('Vitamin D = هفتگی,Aspirin 100,' , null , null);
    }

    public function test_items_that_are_not_selected_are_not_saved()
    {
        $this->defineInEveryList('Vitamin D,B. Complex, ,');

        $this->submit($this->parsePage($this->formPage()) , [])->assertSessionHasNoErrors();

        $this->assertSaved(null , null , null);
        $this->assertSame('Smoker' , $this->patient->fresh()->patient_more_description);
    }

    #[DataProvider('listsWithOneItem')]
    public function test_a_list_with_one_item_is_offered_and_saved(string $items , string $name)
    {
        $this->defineInEveryList($items);
        $dom = $this->parsePage($this->formPage());

        $list    = $this->listIn($dom , 'patient_medical_records');
        $options = $dom->query('//*[@id="patient_medical_records"]//select/option');
        $this->assertSame([ 1 , $name ] , [ $options->length , $options->item(0)->getAttribute('value') ]);
        $this->submit($dom , [ $list => [ $name ] ])->assertSessionHasNoErrors();

        $this->assertSame('Smoker, '.$name , $this->patient->fresh()->patient_more_description);
    }

    public static function listsWithOneItem(): array
    {
        return [
            'one item'                  => [ 'Penicillin' , 'Penicillin' ] ,
            'one item and empty places' => [ ',Penicillin, ,' , 'Penicillin' ] ,
            'number'                    => [ '0' , '0' ] ,
        ];
    }

    #[DataProvider('emptyLists')]
    public function test_an_empty_list_of_hypersensitivities_is_not_shown(string $items)
    {
        $this->clinic_owner->update([ 'common_hypersensitivity' => $items ]);

        $dom = $this->parsePage($this->formPage());

        $this->assertSame(0 , $dom->query('//*[@id="patient_medical_records"]//select')->length);
        $this->assertSame(1 , $dom->query('//*[@id="patient_medical_records"]//a[contains(. , "Add predefined")]')->length);
    }

    public static function emptyLists(): array
    {
        return [
            'empty'             => [ '' ] ,
            'only commas'       => [ ',,' ] ,
            'spaces and commas' => [ ' , ' ] ,
        ];
    }

    public function test_the_four_empty_lists_link_to_the_settings_of_the_user()
    {
        $this->defineInEveryList('');

        $dom   = $this->parsePage($this->formPage());
        $links = [];
        foreach ( [ 'patient_medical_records' , 'medications_picker' , 'rejim' , 'common_return_date' ] as $tab )
        {
            foreach ( $dom->query('//*[@id="'.$tab.'"]//a[contains(. , "predefined") or contains(. , "Predefined")]') as $link )
            {
                $links[] = [ $tab , $link->getAttribute('href') ];
            }
        }

        $settings = route('users.edit');
        $this->assertSame([ [ 'patient_medical_records' , $settings ] , [ 'medications_picker' , $settings ] , [ 'rejim' , $settings ] , [ 'common_return_date' , $settings ] ] , $links);
        $this->get($settings)->assertOk()->assertSee('name="common_drug"' , false);
    }

    public function test_a_drug_that_was_removed_from_the_settings_in_the_meantime_is_saved()
    {
        $this->defineInEveryList('Rebif,Vitamin D');
        $dom    = $this->parsePage($this->formPage());
        $fields = $this->selectDrug($dom , 'Vitamin D' , 'هفتگی');
        $this->defineInEveryList('Avonex,Rebif');

        $this->submit($dom , $fields);

        $this->assertSaved('Vitamin D = هفتگی,' , null , null);
    }

    private function defineInEveryList(string $items): void
    {
        $this->clinic_owner->update(array_fill_keys([ 'common_hypersensitivity' , 'common_drug' , 'common_diet' , 'common_return_date' ] , $items));
    }

    private function formPage(): TestResponse
    {
        return $this->get('/ehr/create/'.encryptDecrypt('encrypt' , $this->patient->patient_id));
    }

    private function submit(DOMXPath $dom , array $changed_fields): TestResponse
    {
        $address = '/ehr/'.encryptDecrypt('encrypt' , $this->patient->patient_id).'/store';

        return $this->post($address , $this->asPhpReceives($changed_fields + $this->unchangedFields($dom , url($address))));
    }

    /**
     * Presses the radio button under the title with the name of the drug.
     */
    private function selectDrug(DOMXPath $dom , string $drug , string $usage): array
    {
        foreach ( $dom->query('//*[@id="medications_picker"]//span[@data-toggle="collapse"]') as $title )
        {
            if( trim($title->textContent) === $drug )
            {
                foreach ( $dom->query('..//input[@type="radio"]' , $title) as $radio )
                {
                    if( $radio->getAttribute('value') === $usage )
                    {
                        return [ $radio->getAttribute('name') => $usage ];
                    }
                }
            }
        }
        $this->fail('The form does not offer '.$drug.' = '.$usage);
    }

    /**
     * @return string the name of the list in this tab, without its brackets
     */
    private function listIn(DOMXPath $dom , string $tab): string
    {
        $lists = $dom->query('//*[@id="'.$tab.'"]//select');
        $this->assertSame(1 , $lists->length , $tab);
        /** @var DOMElement $list */
        $list = $lists->item(0);
        $this->assertStringEndsWith('[]' , $list->getAttribute('name'));

        return substr($list->getAttribute('name') , 0 , -2);
    }

    private function assertSaved(?string $drugs , ?string $diet , ?string $return_date): void
    {
        $document = PatientsEHRDocument::sole();
        $this->assertSame([ $drugs , $diet , $return_date ] , [ $document->EHR_document_prescribed_common_drug , $document->EHR_document_prescribed_common_diet , $document->EHR_document_prescribed_next_appointment ]);
    }
}
