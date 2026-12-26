<?php
namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class PatientNamesTest extends TestCase
{
    /** @var User */
    private $clinic_owner ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner = $this->createClinicOwner();
        $this->actingAs($this->clinic_owner);
    }

    /**
     * @dataProvider realNames
     */
    public function test_a_real_name_is_saved_and_found_by_search(string $name)
    {
        $this->post(route('patients.store') , $this->patientForm([ 'patient_first_name' => $name , 'patient_last_name' => $name ]))
             ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('patients_general_infos' , [ 'patient_first_name' => $name , 'patient_last_name' => $name ]);

        // The mobile number is only on the page when the patient is really in the result
        $this->get(route('patients.show' , [ 'search_text' => $name ]))
             ->assertOk()
             ->assertSee('09121112233');
    }

    /**
     * @dataProvider realNames
     */
    public function test_a_patient_can_be_renamed_to_a_real_name(string $name)
    {
        $patient = $this->createPatientOf($this->clinic_owner);

        $this->put(route('patients.update' , encryptDecrypt('encrypt' , $patient->patient_id)) , $this->patientForm([ 'patient_first_name' => $name , 'patient_last_name' => $name ]))
             ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('patients_general_infos' , [ 'patient_id' => $patient->patient_id , 'patient_first_name' => $name , 'patient_last_name' => $name ]);
    }

    public static function realNames(): array
    {
        return [
            'Persian with a space'      => [ 'محمد رضا' ] ,
            'Persian with a half-space' => [ "علی\u{200C}رضا" ] ,
            'English with a space'      => [ 'Mary Ann' ] ,
            'two letters'               => [ 'Li' ] ,
            'hyphen'                    => [ 'Smith-Jones' ] ,
            'apostrophe'                => [ "O'Connor" ] ,
            'leading apostrophe'        => [ "'t Hooft" ] ,
            'accented letters'          => [ 'José' ] ,
            'combining marks'           => [ 'नेहा' ] ,
            'Chinese'                   => [ '李娜' ] ,
        ];
    }

    /**
     * @dataProvider invalidNames
     */
    public function test_an_invalid_name_is_rejected(string $name)
    {
        $patient = $this->createPatientOf($this->clinic_owner , [ 'patient_first_name' => 'Original' , 'patient_last_name' => 'Original' ]);
        $form    = $this->patientForm([ 'patient_first_name' => $name , 'patient_last_name' => $name ]);

        $this->post(route('patients.store') , $form)->assertSessionHasErrors([ 'patient_first_name' , 'patient_last_name' ]);
        $this->put(route('patients.update' , encryptDecrypt('encrypt' , $patient->patient_id)) , $form)->assertSessionHasErrors([ 'patient_first_name' , 'patient_last_name' ]);

        $this->assertDatabaseCount('patients_general_infos' , 1);
        $this->assertDatabaseHas('patients_general_infos' , [ 'patient_first_name' => 'Original' , 'patient_last_name' => 'Original' ]);
    }

    public static function invalidNames(): array
    {
        return [
            'one letter'             => [ 'A' ] ,
            'only punctuation'       => [ "-'-" ] ,
            'only half-spaces'       => [ "\u{200C}\u{200C}" ] ,
            'digits'                 => [ 'Mary2' ] ,
            'double quote'           => [ 'Mary" onclick="x' ] ,
            'line break in the name' => [ "Mary\nAnn" ] ,
            'other symbols'          => [ 'Mary; Ann' ] ,
        ];
    }

    public function test_search_still_finds_a_patient_by_mobile_number()
    {
        $this->createPatientOf($this->clinic_owner , [ 'patient_last_name' => 'Zimmermann' , 'patient_mobile_number' => '09359998877' ]);

        $this->get(route('patients.show' , [ 'search_text' => '09359998877' ]))->assertOk()->assertSee('Zimmermann');
    }

    /**
     * @dataProvider invalidSearchTexts
     */
    public function test_an_invalid_search_text_is_rejected(string $search_text)
    {
        $this->get(route('patients.show' , [ 'search_text' => $search_text ]))->assertSessionHasErrors('search_text');
    }

    public static function invalidSearchTexts(): array
    {
        return [
            'one letter'       => [ 'A' ] ,
            'only punctuation' => [ "-'-" ] ,
            'double quote'     => [ 'Mary" onclick="x' ] ,
            'other symbols'    => [ 'Mary; Ann' ] ,
        ];
    }
}
