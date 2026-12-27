<?php
namespace Tests\Feature;

use App\Models\User;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use SubmitsPageForms;

    public function test_the_label_of_a_gender_is_the_value_that_is_saved()
    {
        $labels = [];
        foreach ( $this->genders($this->parsePage($this->get('/register'))) as $input )
        {
            $labels[$input->getAttribute('value')] = trim($input->parentNode->textContent);
        }

        $this->assertSame([ 'Male' => 'Male' , 'Female' => 'Female' ] , $labels);
    }

    public function test_a_new_clinic_is_registered()
    {
        $this->post('/register' , $this->form([ 'gender' => 'Female' ]))->assertSessionHasNoErrors()->assertRedirect('/home');

        $this->assertAuthenticatedAs(User::where([ 'name' => 'Dr Mary Smith' , 'gender' => 'Female' ])->firstOrFail());
    }

    public function test_the_person_who_registers_owns_a_new_clinic_and_can_open_its_settings()
    {
        // A request can not join another clinic or choose a level
        $this->post('/register' , $this->form([ 'parent_id' => $this->createClinicOwner()->id , 'user_level' => '1' , 'status' => 'banned' ]))->assertRedirect('/home');

        $owner = User::where('name' , 'Dr Mary Smith')->sole();
        $this->assertEquals([ null , config('global.super_admin_level') , 'activated' ] , [ $owner->parent_id , $owner->user_level , $owner->status ]);
        auth()->forgetGuards();
        $this->actingAs($owner);
        foreach ( [ '/home' , '/users/edit' , '/users/edit_group' , '/users/create' ] as $page )
        {
            $this->get($page)->assertOk();
        }
    }

    public function test_existing_accounts_keep_their_level()
    {
        $account = $this->createClinicOwner([ 'user_level' => config('global.user_level') ]);

        $this->post('/register' , $this->form())->assertRedirect('/home');

        $this->assertEquals(config('global.user_level') , $account->fresh()->user_level);
    }

    public function test_a_name_that_is_already_used_is_a_validation_error()
    {
        $this->createClinicOwner([ 'name' => 'Dr Mary Smith' ]);

        $response = $this->from('/register')->post('/register' , $this->form([ 'gender' => 'Female' ]));

        $response->assertRedirect('/register')->assertSessionHasErrors([ 'name' => 'The name has already been taken.' ]);
        $this->assertCount(1 , session('errors')->all());
        $this->assertDatabaseCount('users' , 1);
        $this->assertGuest();
        // The user corrects the name and sends the form again, so the rest has to stay as it was
        $page = $this->parsePage($this->get('/register'));
        $this->assertSame([ 'Female' ] , $this->checkedGenders($page));
        $this->assertSame('mary@example.com' , $page->query('//input[@name="email"]')->item(0)->getAttribute('value'));
    }

    public function test_a_new_form_has_one_selected_gender()
    {
        $this->assertSame([ 'Male' ] , $this->checkedGenders($this->parsePage($this->get('/register'))));
    }

    #[DataProvider('requestsToRegister')]
    public function test_a_closed_registration_makes_no_clinic(string $method , array $client)
    {
        config([ 'auth.allow_registration' => false ]);

        $response = $this->call($method , '/register' , $client + ( $method === 'POST' ? $this->form() : [] ));

        $response->assertForbidden();
        $message = 'Registration is closed on this server. The owner of your clinic can add an account for you.' ;
        $client === [] ? $response->assertSee($message)->assertDontSee('<form' , false) : $response->assertExactJson([ 'Message' => $message ]);
        $this->assertDatabaseCount('users' , 0);
        $this->assertGuest();
    }

    public static function requestsToRegister(): array
    {
        return [
            'page, html' => [ 'GET'  , [] ] ,
            'page, json' => [ 'GET'  , [ 'client' => 'json' ] ] ,
            'form, html' => [ 'POST' , [] ] ,
            'form, json' => [ 'POST' , [ 'client' => 'json' ] ] ,
        ];
    }

    #[DataProvider('pagesOfGuests')]
    public function test_the_link_to_the_registration_is_only_shown_when_it_is_open(string $page)
    {
        foreach ( [ 1 => true , 0 => false ] as $links => $is_open )
        {
            config([ 'auth.allow_registration' => $is_open ]);

            $dom = $this->parsePage($this->get($page));

            $this->assertSame($links , $dom->query('//a[@href="'.route('register').'"]')->length);
            $this->assertSame(1 , $dom->query('//a[@href="'.route('login').'"]')->length);
        }
    }

    public static function pagesOfGuests(): array
    {
        return [
            'start page'     => [ '/' ] ,
            'login'          => [ '/login' ] ,
            'password reset' => [ '/password/reset' ] ,
        ];
    }

    public function test_existing_accounts_and_new_staff_do_not_need_an_open_registration()
    {
        config([ 'auth.allow_registration' => false ]);
        $owner = $this->createClinicOwner([ 'email' => 'owner@clinic.test' , 'password' => bcrypt('a-long-password') ]);

        $this->post('/login' , [ 'email' => 'owner@clinic.test' , 'password' => 'a-long-password' ])->assertRedirect('/home');
        $this->post('/users' , [ 'name' => 'Ali Karimi' , 'email' => 'ali@clinic.test' , 'phone' => '09121112233' , 'level_of_user' => '1' , 'password' => 'a-long-password' , 'password_confirmation' => 'a-long-password' ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users' , [ 'email' => 'ali@clinic.test' , 'parent_id' => $owner->id ]);
    }

    #[DataProvider('valuesOfTheSetting')]
    public function test_only_a_clear_yes_opens_the_registration(?string $value , bool $is_open)
    {
        $before = $_SERVER['ALLOW_REGISTRATION'] ?? null;
        try
        {
            // The value of the .env file, read again by the real config file
            unset($_SERVER['ALLOW_REGISTRATION']);
            if( $value !== null )
            {
                $_SERVER['ALLOW_REGISTRATION'] = $value;
            }

            $this->assertSame($is_open , (require config_path('auth.php'))['allow_registration']);
        }
        finally
        {
            unset($_SERVER['ALLOW_REGISTRATION']);
            if( $before !== null )
            {
                $_SERVER['ALLOW_REGISTRATION'] = $before;
            }
        }
    }

    public static function valuesOfTheSetting(): array
    {
        return [
            'not in the file, as before the setting existed' => [ null    , true  ] ,
            'true'                                           => [ 'true'  , true  ] ,
            'one'                                            => [ '1'     , true  ] ,
            'false'                                          => [ 'false' , false ] ,
            'zero'                                           => [ '0'     , false ] ,
            'off'                                            => [ 'off'   , false ] ,
            'no'                                             => [ 'no'    , false ] ,
            'empty'                                          => [ ''      , false ] ,
            'null'                                           => [ 'null'  , false ] ,
            'a typing mistake'                               => [ 'flase' , false ] ,
        ];
    }

    private function form(array $fields = []): array
    {
        return $fields + [
            'name'                  => 'Dr Mary Smith' ,
            'email'                 => 'mary@example.com' ,
            'password'              => 'a-long-password' ,
            'password_confirmation' => 'a-long-password' ,
            'gender'                => 'Male' ,
            'dob'                   => '1985-05-06' ,
            'phone'                 => '09121112233' ,
        ];
    }

    private function genders(DOMXPath $dom): \DOMNodeList
    {
        return $dom->query('//input[@type="radio" and @name="gender"]');
    }

    private function checkedGenders(DOMXPath $dom): array
    {
        $checked = [];
        foreach ( $this->genders($dom) as $input )
        {
            if( $input->hasAttribute('checked') )
            {
                $checked[] = $input->getAttribute('value');
            }
        }

        return $checked;
    }
}
