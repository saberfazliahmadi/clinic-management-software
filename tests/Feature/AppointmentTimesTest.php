<?php
namespace Tests\Feature;

use App\Models\patients_general_info;
use App\Models\User;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class AppointmentTimesTest extends TestCase
{
    use SubmitsPageForms;

    /** @var User */
    private $clinic_owner ;
    /** @var patients_general_info */
    private $patient ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner = $this->createClinicOwner();
        $this->patient      = $this->createPatientOf($this->clinic_owner);
        $this->actingAs($this->clinic_owner);
    }

    #[DataProvider('gapTimes')]
    public function test_every_time_of_the_day_is_offered_once(string $minutes , int $number_of_times , string $last_time)
    {
        $this->clinic_owner->update([ 'gap_time_between_appointments' => $minutes ]);

        $times = [];
        foreach ( $this->openTimes()->query('//input[@name="appointment_time"]') as $input )
        {
            $times[] = $input->getAttribute('value');
        }

        $this->assertSame($times , array_values(array_unique($times)));
        $this->assertCount($number_of_times , $times);
        $this->assertSame([ '00:00' , $last_time ] , [ $times[0] , end($times) ]);
        $sorted = $times;
        sort($sorted);
        $this->assertSame($sorted , $times);
    }

    public static function gapTimes(): array
    {
        return [
            'default'                              => [ '15' , 96 , '23:45' ] ,
            'shortest'                             => [ '5' , 288 , '23:55' ] ,
            'longest'                              => [ '60' , 24 , '23:00' ] ,
            'the day is not a multiple of the gap' => [ '50' , 29 , '23:20' ] ,
            'part of a minute'                     => [ '7.5' , 192 , '23:52' ] ,
        ];
    }

    /**
     * Several patients can have the same time on purpose, the color shows how busy it is.
     */
    #[DataProvider('numbersOfBookings')]
    public function test_a_time_can_be_booked_several_times(string $time , int $number_of_bookings , string $color)
    {
        for ( $booking = 1 ; $booking <= $number_of_bookings ; $booking++ )
        {
            $this->post('/appointments' , [
                'choose_time_for_this_patient_id' => encryptDecrypt('encrypt' , $this->patient->patient_id) ,
                'choose_time_for_this_date'       => '2027-01-15' ,
                'appointment_time'                => $time ,
            ])->assertSessionHasNoErrors();
        }

        $this->assertDatabaseCount('patients_appointments' , $number_of_bookings);
        $label = $this->labelOf($time , $this->openTimes());
        $this->assertSame((string) $number_of_bookings , trim($label->getElementsByTagName('span')->item(0)->textContent));
        $this->assertStringContainsString($color , $label->getAttribute('class'));
    }

    public static function numbersOfBookings(): array
    {
        return [
            'first time of the day' => [ '00:00' , 1 , 'alert-warning' ] ,
            'three, orange'         => [ '10:30' , 3 , 'alert-warning' ] ,
            'four, red'             => [ '10:30' , 4 , 'alert-danger' ] ,
        ];
    }

    private function openTimes(): DOMXPath
    {
        return $this->parsePage($this->get('/appointments/create/'.encryptDecrypt('encrypt' , $this->patient->patient_id).'/2027-01-15'));
    }

    private function labelOf(string $time , DOMXPath $dom): DOMElement
    {
        $labels = $dom->query('//label[.//input[@name="appointment_time" and @value="'.$time.'"]]');
        $this->assertSame(1 , $labels->length);

        return $labels->item(0);
    }
}
