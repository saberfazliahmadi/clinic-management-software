<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class SignOutAndPasswordResetTest extends TestCase
{
    use SubmitsPageForms;

    /** @var User */
    private $clinic_owner ;
    /** @var string[] the sent emails as text */
    private $emails = [] ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner = $this->createClinicOwner([ 'email' => 'mary.smith@example.com' ]);
        $this->checkCsrfTokens();

        config([ 'mail.from.address' => 'clinic@example.com' ]);
        Event::listen(MessageSent::class , function (MessageSent $event)
        {
            $this->emails[] = quoted_printable_decode($event->message->toString());
        });
    }

    public function test_the_logout_button_ends_the_session()
    {
        $this->post('/login' , [ '_token' => $this->tokenOf('/login') , 'email' => $this->clinic_owner->email , 'password' => '12345678' ])->assertRedirect('/home');
        $this->assertAuthenticatedAs($this->clinic_owner);
        $page = $this->get('/home');
        $old_session = session()->getId();

        $this->pressButton($page , '//input[@name="logout"]')->assertRedirect('/');

        $this->assertGuest();
        $this->assertNotSame($old_session , session()->getId());
        $this->get('/home')->assertRedirect('/login');
    }

    public function test_a_link_can_not_sign_out_a_user()
    {
        $this->actingAs($this->clinic_owner)->get('/logout')->assertStatus(405);

        $this->assertAuthenticatedAs($this->clinic_owner);
    }

    public function test_the_link_in_the_email_sets_a_new_password_once()
    {
        $this->pressButton($this->get('/password/reset') , '//button[@type="submit"]' , [ 'email' => $this->clinic_owner->email ])->assertSessionHasNoErrors()->assertSessionHas('status');

        $this->assertCount(1 , $this->emails);
        $this->assertMatchesRegularExpression('/^To: .*mary\.smith@example\.com/m' , $this->emails[0]);
        $this->assertMatchesRegularExpression('/^From: .*clinic@example\.com/m' , $this->emails[0]);
        // The text part and the button of the HTML part
        preg_match_all('#'.preg_quote(url('/password/reset') , '#').'/\w+\?email=[^"\s<\])]+#' , $this->emails[0] , $links);
        $this->assertCount(1 , array_unique($links[0]));
        $this->assertStringContainsString('href="'.$links[0][0].'"' , $this->emails[0]);

        $this->setNewPassword($links[0][0] , 'a new password')->assertSessionHasNoErrors()->assertRedirect('/home');
        $this->assertAuthenticatedAs($this->clinic_owner);
        $this->assertTrue(Hash::check('a new password' , $this->clinic_owner->fresh()->password));

        auth()->logout();
        $this->setNewPassword($links[0][0] , 'another password')->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertTrue(Hash::check('a new password' , $this->clinic_owner->fresh()->password));
    }

    public function test_an_unknown_address_gets_no_email()
    {
        $this->pressButton($this->get('/password/reset') , '//button[@type="submit"]' , [ 'email' => 'nobody@example.com' ])->assertSessionHasErrors('email');

        $this->assertSame([] , $this->emails);
    }

    private function setNewPassword(string $link , string $password)
    {
        return $this->pressButton($this->get($link) , '//button[@type="submit"]' , [ 'email' => $this->clinic_owner->email , 'password' => $password , 'password_confirmation' => $password ]);
    }

    private function tokenOf(string $page): string
    {
        return $this->parsePage($this->get($page))->query('//form//input[@name="_token"]/@value')->item(0)->value;
    }
}
