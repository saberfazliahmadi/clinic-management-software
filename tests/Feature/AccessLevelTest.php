<?php
namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccessLevelTest extends TestCase
{
    #[DataProvider('pagesAboveTheLevel')]
    public function test_opening_a_page_above_the_level_is_forbidden_without_ban_or_logout(string $level , string $route_name)
    {
        $staff = $this->createStaffOf($this->createClinicOwner() , config($level));

        $this->actingAs($staff)->get($this->urlOf($route_name))->assertForbidden();

        $this->assertAuthenticatedAs($staff);
        $this->assertDatabaseHas('users' , [ 'id' => $staff->id , 'status' => 'activated' ]);
        $this->get(route('home'))->assertOk();
    }

    public static function pagesAboveTheLevel(): array
    {
        return [
            'user opens admin settings'  => [ 'global.user_level'  , 'users.edit' ] ,
            'user opens EHR'             => [ 'global.user_level'  , 'ehr.create' ] ,
            'user opens staff settings'  => [ 'global.user_level'  , 'users.edit.group' ] ,
            'admin opens staff settings' => [ 'global.admin_level' , 'users.edit.group' ] ,
        ];
    }

    public function test_a_forbidden_change_is_not_saved()
    {
        $owner = $this->createClinicOwner();
        $staff = $this->createStaffOf($owner , config('global.user_level'));

        $this->actingAs($staff)->put(route('users.update.group') , [ 'level_of_user' => config('global.super_admin_level') ])->assertForbidden();

        $this->assertDatabaseHas('users' , [ 'id' => $staff->id , 'user_level' => config('global.user_level') ]);
    }

    public function test_a_json_client_gets_a_json_forbidden_response()
    {
        $staff = $this->createStaffOf($this->createClinicOwner() , config('global.user_level'));

        $this->actingAs($staff)->get(route('users.edit' , [ 'client' => 'json' ]))->assertForbidden()->assertJsonStructure([ 'Message' ]);

        $this->assertAuthenticatedAs($staff);
    }

    public function test_a_guest_level_account_can_still_log_out_from_the_forbidden_page()
    {
        $guest_level_user = $this->createStaffOf($this->createClinicOwner() , config('global.guest_level'));

        $this->actingAs($guest_level_user)->get(route('home'))->assertForbidden()->assertSee('action="'.route('logout').'"' , false);
    }

    public function test_the_required_level_still_opens_the_page()
    {
        $owner = $this->createClinicOwner();

        $this->actingAs($this->createStaffOf($owner , config('global.admin_level')))->get(route('users.edit'))->assertOk();
        $this->actingAs($owner)->get(route('users.edit.group'))->assertOk();
    }

    private function urlOf(string $route_name): string
    {
        return $route_name === 'ehr.create' ? route('ehr.create' , 'anyid') : route($route_name);
    }
}
