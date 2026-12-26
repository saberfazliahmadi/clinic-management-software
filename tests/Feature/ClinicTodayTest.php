<?php
namespace Tests\Feature;

use App\Models\financial_transaction;
use App\Models\patients_appointment;
use App\Models\User;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The day changes at midnight in Tehran, which is 20:30 in UTC.
 */
class ClinicTodayTest extends TestCase
{
    /** @var User */
    private $clinic_owner ;
    /** @var patients_appointment[] */
    private $appointments ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner = $this->createClinicOwner([ 'financial_management' => 'Visit: 5000' ]);
        foreach ( [ '2027-01-14' => 'Thursday' , '2027-01-15' => 'Friday' ] as $date => $name )
        {
            $this->appointments[$date] = $this->createAppointmentOf(
                $this->createPatientOf($this->clinic_owner , [ 'patient_first_name' => $name.'Patient' ]) , [ 'appointment_date' => $date ]
            );
        }
        $this->actingAs($this->clinic_owner);
    }

    #[DataProvider('moments')]
    public function test_the_list_of_today_belongs_to_the_day_of_the_clinic(string $time_in_utc , string $today , string $shown , string $not_shown)
    {
        $this->travelTo(Carbon::parse($time_in_utc , 'UTC'));

        $page = $this->get('/home')->assertOk();

        $page->assertSee($shown)->assertDontSee($not_shown);
        $page->assertSee($today.' Appointments');
        $this->assertMatchesRegularExpression('/Today Date:\s*<br>\s*'.$today.'/' , $page->getContent());
    }

    public static function moments(): array
    {
        return [
            'last minute of Thursday'                => [ '2027-01-14 20:29:59' , '2027-01-14' , 'ThursdayPatient' , 'FridayPatient' ] ,
            'midnight'                               => [ '2027-01-14 20:30:00' , '2027-01-15' , 'FridayPatient' , 'ThursdayPatient' ] ,
            'after midnight, still Thursday in UTC'  => [ '2027-01-14 20:45:00' , '2027-01-15' , 'FridayPatient' , 'ThursdayPatient' ] ,
            'Friday in both'                         => [ '2027-01-15 09:00:00' , '2027-01-15' , 'FridayPatient' , 'ThursdayPatient' ] ,
        ];
    }

    public function test_an_empty_list_names_the_day_of_the_clinic()
    {
        $this->travelTo(Carbon::parse('2027-01-15 20:45:00' , 'UTC'));

        $this->get('/home')->assertOk()->assertSee('There is not any appointment for today 2027-01-16');
    }

    public function test_a_payment_after_midnight_gets_the_date_and_time_of_the_clinic()
    {
        $this->travelTo(Carbon::parse('2027-01-14 20:45:10' , 'UTC'));
        $appointment_id = $this->appointments['2027-01-15']->appointment_id;

        $this->post('/send_patient_to_doctor_room' , [
            'send_patient_to_doctors_room' => 'true' ,
            'appointment_id'               => $appointment_id ,
            'money_receive'                => [ $appointment_id => [ '5000' ] ] ,
        ])->assertSessionHasNoErrors();

        $transaction = financial_transaction::firstOrFail();
        $this->assertSame([ '2027-01-15' , '00:15:10' ] , [ $transaction->financial_transaction_date , $transaction->financial_transaction_time ]);
    }

    #[DataProvider('settings')]
    public function test_the_time_zone_comes_from_the_environment(?string $setting , string $time_zone)
    {
        $previous = $_SERVER['APP_TIMEZONE'] ?? null;
        unset($_SERVER['APP_TIMEZONE'] , $_ENV['APP_TIMEZONE']);
        putenv('APP_TIMEZONE');
        if( $setting !== null )
        {
            $_SERVER['APP_TIMEZONE'] = $setting;
        }

        $config = require config_path('app.php');
        $_SERVER['APP_TIMEZONE'] = $previous;

        $this->assertSame($time_zone , $config['timezone']);
    }

    public static function settings(): array
    {
        return [
            'not set'   => [ null , 'Asia/Tehran' ] ,
            'other one' => [ 'Europe/Berlin' , 'Europe/Berlin' ] ,
        ];
    }
}
