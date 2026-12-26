<?php
namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class DatePickersTest extends TestCase
{
    use SubmitsPageForms;

    /**
     * Without data-isgregorian the picker writes Persian dates, and it stops with "toJalaali is not defined",
     * because the script for them is not loaded. All dates in the database are Gregorian.
     */
    #[DataProvider('pages')]
    public function test_every_date_picker_writes_a_gregorian_date_into_its_own_field(string $address , array $field_names)
    {
        $clinic_owner = $this->createClinicOwner();
        $patient      = $this->createPatientOf($clinic_owner);
        $this->actingAs($clinic_owner);

        $dom = $this->parsePage($this->get(str_replace('{patient}' , encryptDecrypt('encrypt' , $patient->patient_id) , $address)));

        $names = [];
        foreach ( $dom->query('//*[@data-mddatetimepicker="true"]') as $picker )
        {
            $names[] = $picker->getAttribute('name');
            $this->assertSame('true' , $picker->getAttribute('data-isgregorian') , $picker->getAttribute('name'));
            $this->assertNotSame('' , $picker->getAttribute('id') , $picker->getAttribute('name'));
            $this->assertSame('#'.$picker->getAttribute('id') , $picker->getAttribute('data-targetselector'));
            $this->assertSame(1 , $dom->query('//*[@id="'.$picker->getAttribute('id').'"]')->length);
        }
        $this->assertEqualsCanonicalizing($field_names , $names);
    }

    public static function pages(): array
    {
        return [
            'new patient'      => [ '/patients/create' , [ 'patient_last_appointment_date' , 'patient_birth_day' ] ] ,
            'patient'          => [ '/patients/{patient}/edit' , [ 'patient_last_appointment_date' , 'patient_birth_day' ] ] ,
            'appointments'     => [ '/appointments' , [ 'show_all_appointments_on_this_date' ] ] ,
            'financial report' => [ '/financial' , [ 'financial_report_from_date' , 'financial_report_to_date' ] ] ,
            'new transaction'  => [ '/financial/create' , [ 'financial_transaction_date' ] ] ,
        ];
    }
}
