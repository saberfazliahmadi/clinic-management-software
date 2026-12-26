<?php
namespace Tests\Feature;

use App\Models\User;
use DOMXPath;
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
