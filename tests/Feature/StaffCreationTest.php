<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class StaffCreationTest extends TestCase
{
    use SubmitsPageForms;

    /** @var User */
    private $clinic_owner ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner = $this->createClinicOwner([ 'name' => 'Dr Mary Smith' ]);
        $this->actingAs($this->clinic_owner);
    }

    #[DataProvider('levelsOfStaff')]
    public function test_the_owner_adds_a_staff_member_with_the_form(string $level)
    {
        $this->checkCsrfTokens();

        $response = $this->pressButton($this->get('/users/create') , '//*[@role="main"]//button[@type="submit"]' , $this->form([ 'level_of_user' => $level ]));

        $response->assertSessionHasNoErrors()->assertRedirect('/users/edit_group');
        $response->assertSessionHas('success_message' , "The New Staff Member Ali Karimi Successfully Added\nThis person can now sign in with the email and the password you typed, and should then change the password");
        $staff = $this->newStaff();
        $this->assertEquals(
            [ $this->clinic_owner->id , $level , 'activated' , 'ali@example.com' , '+989121112233' ] ,
            [ $staff->parent_id , $staff->user_level , $staff->status , $staff->email , $staff->phone ]
        );
        $this->assertTrue(Hash::check('a-long-password' , $staff->password));
        $this->assertAuthenticatedAs($this->clinic_owner);
    }

    public static function levelsOfStaff(): array
    {
        return [
            'user'  => [ '1' ] ,
            'admin' => [ '2' ] ,
        ];
    }

    public function test_the_form_asks_for_nothing_else()
    {
        $dom  = $this->parsePage($this->get('/users/create'));
        $form = '//form[@action="'.route('users.store').'"]' ;

        $names = [];
        foreach ( $dom->query($form.'//*[@name]') as $field )
        {
            $names[] = $field->getAttribute('name');
        }
        $this->assertSame([ '_token' , 'name' , 'email' , 'phone' , 'level_of_user' , 'password' , 'password_confirmation' ] , $names);
        $this->assertSame([ '1' , '2' ] , $this->valuesOf($dom->query($form.'//select[@name="level_of_user"]/option')));
        $this->assertSame(2 , $dom->query($form.'//input[@type="password"]')->length);
    }

    public function test_a_staff_member_starts_with_a_copy_of_the_settings_of_the_clinic()
    {
        $settings = [
            'clinic_doctors_name'           => 'Dr Rose,Dr Stone' ,
            'financial_management'          => 'X-Ray: 7000' ,
            'gap_time_between_appointments' => '25' ,
            'cms_menu_title'                => implode(',' , range(100 , 128)) ,
            'common_drug'                   => 'Aspirin' ,
            'common_diet'                   => '' ,
            'common_return_date'            => 'Next year' ,
            'common_hypersensitivity'       => 'Dust' ,
            'options_for_user'              => serialize([ 'f' ]) ,
            'phone_number'                  => '02112345678' ,
            'contact_address'               => 'Shiraz' ,
            'college_branch'                => 'North' ,
            'company_name'                  => 'Rose Clinic' ,
            'website'                       => 'https://clinic.example/' ,
            'language'                      => 'persian' ,
            'telegram'                      => 'false' ,
        ];
        $this->clinic_owner->update($settings + [ 'notif_sms_credit' => 37 ]);

        $this->post('/users' , $this->form())->assertSessionHasNoErrors();

        $staff = $this->newStaff();
        $this->assertEquals($settings , $staff->only(array_keys($settings)));
        $this->assertEquals(100 , $staff->notif_sms_credit , 'The SMS credit belongs to the owner and is not copied');
    }

    public function test_a_staff_member_signs_in_and_works_in_the_same_clinic_only()
    {
        $this->createPatientOf($this->clinic_owner , [ 'patient_first_name' => 'Sara' , 'patient_last_name' => 'Ours' ]);
        $this->createPatientOf($this->createClinicOwner() , [ 'patient_first_name' => 'Sara' , 'patient_last_name' => 'Theirs' ]);
        $this->post('/users' , $this->form())->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->assertGuest();

        $this->post('/login' , [ 'email' => 'ali@example.com' , 'password' => 'a-long-password' ])->assertRedirect('/home');

        $this->assertAuthenticatedAs($this->newStaff());
        $this->get('/patients/show?search_text=Sara')->assertOk()->assertSee('Ours')->assertDontSee('Theirs');
        $this->post('/patients' , self::patientForm([ 'patient_last_name' => 'Added' ]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('patients_general_infos' , [ 'patient_last_name' => 'Added' , 'patient_dr_related_id' => $this->clinic_owner->id ]);
        $this->put('/users/update_password' , [ '_method' => 'put' , 'password' => 'a-long-password' , 'new_password' => 'another-password' , 're_type_new_password' => 'another-password' ])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('another-password' , $this->newStaff()->password));
    }

    public function test_the_clinic_and_the_status_never_come_from_the_request()
    {
        $other_clinic = $this->createClinicOwner();

        $this->post('/users' , $this->form([ 'parent_id' => $other_clinic->id , 'user_level' => '3' , 'status' => 'banned' , 'id' => '999' , 'notif_sms_credit' => '5000' , 'common_drug' => 'Forged' ]))->assertSessionHasNoErrors();

        $staff = $this->newStaff();
        $this->assertEquals(
            [ $this->clinic_owner->id , '1' , 'activated' , 100 , $this->clinic_owner->common_drug ] ,
            [ $staff->parent_id , $staff->user_level , $staff->status , $staff->notif_sms_credit , $staff->common_drug ]
        );
        $this->assertNotEquals(999 , $staff->id);
    }

    #[DataProvider('wrongFields')]
    public function test_a_wrong_field_is_a_validation_error_and_nothing_is_saved(array $fields , string $wrong_field)
    {
        // Names and emails are unique in the whole installation, because people sign in with them
        $this->createClinicOwner([ 'name' => 'Used Name' , 'email' => 'used@example.com' ]);
        $users = User::count();

        $response = $this->from('/users/create')->post('/users' , $this->form($fields));

        $response->assertRedirect('/users/create');
        $this->assertSame([ $wrong_field ] , array_keys(session('errors')->getBag('default')->messages()));
        $this->assertDatabaseCount('users' , $users);
    }

    public static function wrongFields(): array
    {
        return [
            'no name'                    => [ [ 'name' => '' ] , 'name' ] ,
            'long name'                  => [ [ 'name' => str_repeat('a' , 256) ] , 'name' ] ,
            'name is a list'             => [ [ 'name' => [ 'Ali' ] ] , 'name' ] ,
            'name of another account'    => [ [ 'name' => 'Used Name' ] , 'name' ] ,
            'email of another account'   => [ [ 'email' => 'used@example.com' ] , 'email' ] ,
            'no email'                   => [ [ 'email' => '' ] , 'email' ] ,
            'not an email'               => [ [ 'email' => 'ali' ] , 'email' ] ,
            'no phone'                   => [ [ 'phone' => '' ] , 'phone' ] ,
            'short phone'                => [ [ 'phone' => '1234567' ] , 'phone' ] ,
            'phone with letters'         => [ [ 'phone' => '0912abc2233' ] , 'phone' ] ,
            'no level'                   => [ [ 'level_of_user' => '' ] , 'level_of_user' ] ,
            'guest level'                => [ [ 'level_of_user' => '0' ] , 'level_of_user' ] ,
            'level of an owner'          => [ [ 'level_of_user' => '3' ] , 'level_of_user' ] ,
            'level is a list'            => [ [ 'level_of_user' => [ '1' ] ] , 'level_of_user' ] ,
            'no password'                => [ [ 'password' => '' , 'password_confirmation' => '' ] , 'password' ] ,
            'short password'             => [ [ 'password' => '1234567' , 'password_confirmation' => '1234567' ] , 'password' ] ,
            'different second password'  => [ [ 'password_confirmation' => 'another-password' ] , 'password' ] ,
        ];
    }

    public function test_after_an_error_the_form_keeps_the_typed_values_but_not_the_password()
    {
        $this->from('/users/create')->post('/users' , $this->form([ 'phone' => '123' , 'level_of_user' => '2' ]))->assertSessionHasErrors('phone');

        $page = $this->get('/users/create');

        $page->assertDontSee('a-long-password');
        $dom = $this->parsePage($page);
        $this->assertSame([ 'Ali Karimi' , 'ali@example.com' , '123' ] , $this->valuesOf($dom->query('//form[@action="'.route('users.store').'"]//input[@name="name" or @name="email" or @name="phone"]')));
        $this->assertSame([ '2' ] , $this->valuesOf($dom->query('//select[@name="level_of_user"]/option[@selected]')));
        $this->assertSame([ '' , '' ] , $this->valuesOf($dom->query('//input[@type="password"]')));
    }

    public function test_two_requests_at_the_same_moment_add_the_person_once()
    {
        // The other request saves the same person after the validation of this one
        User::creating(function (User $staff)
        {
            DB::table('users')->insert([ 'name' => $staff->name , 'email' => 'other@example.com' , 'password' => 'x' ]);
        });

        $response = $this->post('/users' , $this->form());

        $response->assertRedirect('/users/edit_group')->assertSessionHas('success_message' , "Another account already uses this name or this email, so nothing was added\nPlease check the list of your staff");
        $this->assertSame([ 'other@example.com' ] , User::where('name' , 'Ali Karimi')->pluck('email')->all());
    }

    #[DataProvider('accountsWithoutThisRight')]
    public function test_only_the_owner_of_the_clinic_adds_staff(string $level)
    {
        $this->actingAs($this->createStaffOf($this->clinic_owner , $level));
        $users = User::count();

        $this->get('/users/create')->assertForbidden();
        $this->post('/users' , $this->form())->assertForbidden();
        // Not even the validation runs, because its messages tell which names are used
        $this->post('/users' , $this->form([ 'name' => 'Dr Mary Smith' ]))->assertForbidden();

        $this->assertDatabaseCount('users' , $users);
    }

    public static function accountsWithoutThisRight(): array
    {
        return [
            'guest level'                                   => [ '0' ] ,
            'user'                                          => [ '1' ] ,
            'admin'                                         => [ '2' ] ,
            'staff who got the level of an owner by hand'   => [ '3' ] ,
        ];
    }

    public function test_a_visitor_has_to_sign_in_first()
    {
        auth()->logout();

        $this->get('/users/create')->assertRedirect('/login');
        $this->post('/users' , $this->form())->assertRedirect('/login');

        $this->assertDatabaseCount('users' , 1);
    }

    public function test_a_request_without_a_csrf_token_adds_nobody()
    {
        $this->checkCsrfTokens();

        $this->post('/users' , $this->form())->assertStatus(419);

        $this->assertDatabaseCount('users' , 1);
    }

    #[DataProvider('visitorsOfTheStaffPage')]
    public function test_the_staff_page_links_to_the_form_for_the_owner_only(bool $is_owner)
    {
        $this->actingAs($is_owner ? $this->clinic_owner : $this->createStaffOf($this->clinic_owner , config('global.super_admin_level')));

        $dom = $this->parsePage($this->get('/users/edit_group'));

        $this->assertSame($is_owner ? 1 : 0 , $dom->query('//a[@href="'.route('users.create').'"]')->length);
    }

    public static function visitorsOfTheStaffPage(): array
    {
        return [
            'owner'                              => [ true ] ,
            'staff with the level of an owner'   => [ false ] ,
        ];
    }

    private function form(array $fields = []): array
    {
        return $fields + [
            'name'                  => 'Ali Karimi' ,
            'email'                 => 'ali@example.com' ,
            'phone'                 => '+989121112233' ,
            'level_of_user'         => '1' ,
            'password'              => 'a-long-password' ,
            'password_confirmation' => 'a-long-password' ,
        ];
    }

    private function newStaff(): User
    {
        return User::where('name' , 'Ali Karimi')->sole();
    }

    private function valuesOf(\DOMNodeList $elements): array
    {
        return array_map(function ($element) { return $element->getAttribute('value'); } , iterator_to_array($elements));
    }
}
