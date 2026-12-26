<?php
namespace Tests\Feature;

use App\Models\financial_transaction;
use App\Models\User;
use App\Rules\CheckValidityOfFinancialManagement;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

/**
 * The clinic writes its services and prices in the settings as "Visit: 5000,Laser: 40000".
 * The price is sent as the amount of a payment, so the settings may only accept what a payment accepts.
 */
class ServicePricesTest extends TestCase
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

    #[DataProvider('wrongServices')]
    public function test_a_service_without_a_whole_number_as_its_price_is_not_saved(string $service)
    {
        $staff  = $this->createStaffOf($this->clinic_owner , config('global.admin_level'));
        $before = $this->clinic_owner->financial_management;
        $forms  = [
            '/users/update'       => [] ,
            '/users/update_group' => [ 'name_of_user' => $staff->name , 'id_of_user' => encryptDecrypt('encrypt' , $staff->id) , 'status_of_user' => 'activated' , 'level_of_user' => '2' ] ,
        ];

        foreach ( $forms as $address => $fields )
        {
            $response = $this->save($address , 'Laser: 40000,'.$service.',Consultation: 0' , $fields);

            $response->assertRedirect('/users/edit')->assertSessionHasErrors('financial_management');
            $message = $response->getSession()->get('errors')->getBag('default')->first('financial_management');
            $this->assertStringContainsString("\n".$service , $message);
            $this->assertStringNotContainsString('Laser' , $message);
            $this->assertStringNotContainsString('Consultation' , $message);
        }

        $this->assertSame([ $before , $before ] , [ $this->clinic_owner->fresh()->financial_management , $staff->fresh()->financial_management ]);
    }

    public static function wrongServices(): array
    {
        return [
            'currency after the price'     => [ 'Visit: 5000 Toman' ] ,
            'currency before the price'    => [ 'Visit: $5000' ] ,
            'text'                         => [ 'Visit 1: free' ] ,
            // The dot, the slash and the minus sign were removed when saving: 5000.50 became 500050
            'decimal'                      => [ 'Visit: 5000.50' ] ,
            'slash between the thousands'  => [ 'Visit: 5/000' ] ,
            'negative'                     => [ 'Visit: -5000' ] ,
            'space between the thousands'  => [ 'Visit: 5 000' ] ,
            'Persian digits'               => [ 'Visit 1: ۵۰۰۰' ] ,
            'no price'                     => [ 'Visit 1:' ] ,
            'no colon'                     => [ 'Visit 5000' ] ,
            'price before the name'        => [ '5000: Visit' ] ,
            // The price starts after the first colon
            'colon in the name'            => [ 'Visit at 10:30: 5000' ] ,
            'no name'                      => [ ': 5000' ] ,
            'only signs as the name'       => [ '- -: 5000' ] ,
            'only digits as the name'      => [ '123: 5000' ] ,
            'negative, hyphen in the name' => [ 'X-Ray: -5000' ] ,
            'minus zero'                   => [ 'X-Ray: -0' ] ,
            'Persian name, no price'       => [ 'ویزیت:' ] ,
            'Persian name and currency'    => [ 'ویزیت: 5000 تومان' ] ,
            'Persian comma between two'    => [ 'ویزیت: 5000، لیزر: 40000' ] ,
        ];
    }

    public function test_a_comma_between_the_thousands_is_not_saved_as_another_price()
    {
        $this->save('/users/update' , 'Visit: 5,000')->assertSessionHasErrors('financial_management');

        $this->assertStringNotContainsString('Visit: 5,' , $this->clinic_owner->fresh()->financial_management);
    }

    #[DataProvider('correctServices')]
    public function test_every_saved_price_can_be_used_for_a_payment(string $service , int $price)
    {
        $appointment = $this->createAppointmentOf($this->createPatientOf($this->clinic_owner));
        $this->save('/users/update' , 'Laser: 40000,'.$service , [ 'money_console_status' => 'true' ])->assertSessionHasNoErrors();

        $page    = $this->actingAs($this->clinic_owner->fresh())->get(route('home'));
        $options = $this->parsePage($page)->query('//select[@name="money_receive['.$appointment->appointment_id.'][]"]/option');
        $this->assertSame([ 'Laser: 40000' , $service ] , [ trim($options->item(0)->textContent) , trim($options->item(1)->textContent) ]);
        $this->pressButton($page , '//button[@name="send_patient_to_doctor_room"]' , [
            'appointment_id' => $appointment->appointment_id ,
            'money_receive'  => [ $appointment->appointment_id => [ $options->item(1)->getAttribute('value') ] ] ,
        ])->assertSessionHasNoErrors();

        $this->assertEquals($price , financial_transaction::sole()->financial_transaction_amount);
    }

    public static function correctServices(): array
    {
        return [
            'space after the colon'  => [ 'Visit: 5000' , 5000 ] ,
            'no space'               => [ 'Visit:5000' , 5000 ] ,
            'spaces around'          => [ 'Visit : 5000' , 5000 ] ,
            'free'                   => [ 'Visit Type 2: 0' , 0 ] ,
            'large'                  => [ 'Packages Treatment: 18000000' , 18000000 ] ,
            'Persian name'           => [ 'ویزیت: 5000' , 5000 ] ,
            'Persian half-space'     => [ 'عکس‌برداری از دندان 2: 70000' , 70000 ] ,
            'accented letters'       => [ 'Échographie: 300' , 300 ] ,
            'hyphen in the name'     => [ 'X-Ray: 7000' , 7000 ] ,
            'hyphen, Persian name'   => [ 'سی-تی اسکن: 900' , 900 ] ,
        ];
    }

    public function test_the_settings_keep_the_hyphens_and_the_persian_text_of_the_clinic()
    {
        $staff    = $this->createStaffOf($this->clinic_owner , config('global.admin_level'));
        $services = 'X-Ray: 7000,ویزیت: 5000';
        $settings = [ 'common_drug' => 'Co-Trimoxazole,قرص-ب' , 'clinic_doctors_name' => 'Dr Al-Sayed' , 'college_branch' => 'Follow-up' ];

        $this->save('/users/update' , $services , $settings)->assertSessionHasNoErrors();
        $this->save('/users/update_group' , $services , $settings + [ 'name_of_user' => $staff->name , 'id_of_user' => encryptDecrypt('encrypt' , $staff->id) , 'status_of_user' => 'activated' , 'level_of_user' => '2' ])->assertSessionHasNoErrors();

        foreach ( [ $this->clinic_owner , $staff ] as $user )
        {
            $this->assertEquals([ 'financial_management' => $services ] + $settings , $user->fresh()->only([ 'financial_management' , 'common_drug' , 'clinic_doctors_name' , 'college_branch' ]));
        }
    }

    public function test_the_services_of_a_new_clinic_can_be_saved_without_a_change()
    {
        $default = $this->clinic_owner->financial_management;
        $this->assertStringContainsString('Visit Patient 1: 5000,' , $default);
        $this->assertTrue((new CheckValidityOfFinancialManagement())->passes('financial_management' , $default));

        $dom = $this->parsePage($this->get('/users/edit'));
        $this->from('/users/edit')->post('/users/update' , $this->asPhpReceives($this->unchangedFields($dom , route('users.update'))))->assertSessionHasNoErrors();

        $this->assertSame($default , $this->clinic_owner->fresh()->financial_management);
    }

    public function test_the_prices_are_only_offered_in_the_form_that_sends_the_patient()
    {
        $appointment = $this->createAppointmentOf($this->createPatientOf($this->clinic_owner));

        $dom = $this->parsePage($this->get('/appointments/show?show_all_appointments_on_this_date='.now()->toDateString()));

        $this->assertGreaterThan(0 , $dom->query('//form[@id="medical-file-form"]//a[@title="Display EHR Document"]')->length);
        $this->assertSame(0 , $dom->query('//form[@id="medical-file-form"]//select')->length);
        $this->assertSame(1 , $dom->query('//form[@id="header_today_appointments"]//select[@name="money_receive['.$appointment->appointment_id.'][]"]')->length);
    }

    private function save(string $address , string $services , array $fields = []): TestResponse
    {
        return $this->from('/users/edit')->put($address , $fields + [ '_method' => 'put' , 'financial_management' => $services ] + $this->otherSettings());
    }

    private function otherSettings(): array
    {
        $names = array_merge([ 'clinic_doctors_name' , 'common_hypersensitivity' , 'common_drug' , 'common_diet' , 'common_return_date' , 'gap_time_between_appointments' , 'phone_number' , 'college_branch' , 'contact_address' , 'money_console_status' ] , array_map(function ($position) { return 'cms_menu_title_'.$position; } , array_diff(range(0 , 28) , [ 6 ])));

        return array_fill_keys($names , '') ;
    }
}
