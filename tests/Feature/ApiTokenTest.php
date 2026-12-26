<?php
namespace Tests\Feature;

use Tests\TestCase;

class ApiTokenTest extends TestCase
{
    public function test_a_token_opens_the_api_until_it_expires()
    {
        $clinic_owner = $this->createClinicOwner();
        $headers      = [ 'Authorization' => 'Bearer '.$clinic_owner->createToken('phone' , [ '*' ] , now()->addDay())->plainTextToken ];

        $this->getJson('/api/user' , $headers)->assertOk()->assertJson([ 'id' => $clinic_owner->id ])->assertJsonMissing([ 'password' => $clinic_owner->password ]);

        $this->travel(2)->days();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/user' , $headers)->assertUnauthorized();
    }

    public function test_the_api_is_closed_without_a_token()
    {
        $this->getJson('/api/user')->assertUnauthorized();
    }
}
