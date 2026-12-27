<?php
namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class AccessLevelTest extends TestCase
{
    use SubmitsPageForms;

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
            'user adds staff'            => [ 'global.user_level'  , 'users.create' ] ,
            'admin adds staff'           => [ 'global.admin_level' , 'users.create' ] ,
            'user opens activity log'    => [ 'global.user_level'  , 'users.show.logs' ] ,
            'admin opens activity log'   => [ 'global.admin_level' , 'users.show.logs' ] ,
            'user opens guidelines'      => [ 'global.user_level'  , 'guidelines.index' ] ,
            'user adds a guideline'      => [ 'global.user_level'  , 'guidelines.create' ] ,
            'user asks the guidelines'   => [ 'global.user_level'  , 'guidelines.ask' ] ,
            'user opens AI status'       => [ 'global.user_level'  , 'ai.status' ] ,
            'admin opens AI status'      => [ 'global.admin_level' , 'ai.status' ] ,
        ];
    }

    public function test_a_forbidden_change_is_not_saved()
    {
        $owner = $this->createClinicOwner();
        $staff = $this->createStaffOf($owner , config('global.user_level'));

        $this->actingAs($staff)->put(route('users.update.group') , [ 'level_of_user' => config('global.super_admin_level') ])->assertForbidden();

        $this->assertDatabaseHas('users' , [ 'id' => $staff->id , 'user_level' => config('global.user_level') ]);
    }

    #[DataProvider('newLevels')]
    public function test_the_owner_gives_staff_only_the_levels_user_and_admin(string $new_level , bool $is_accepted)
    {
        $owner = $this->createClinicOwner();
        $staff = $this->createStaffOf($owner , $new_level === '2' ? '1' : '2');
        $this->actingAs($owner);
        $page  = $this->get('/users/edit_group');
        $form  = '//form[@action="'.route('users.update.group').'"]' ;

        $response = $this->pressButton($page , $form.'//button[@type="submit"]' , [ 'status_of_user' => 'activated' , 'level_of_user' => $new_level ] + $this->unchangedFields($this->parsePage($page) , route('users.update.group')));

        $is_accepted ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('level_of_user');
        $this->assertEquals($is_accepted ? $new_level : '2' , $staff->fresh()->user_level);
    }

    public static function newLevels(): array
    {
        return [
            'guest' => [ '0' , false ] ,
            'user'  => [ '1' , true ] ,
            'admin' => [ '2' , true ] ,
            'owner' => [ '3' , false ] ,
        ];
    }

    #[DataProvider('currentLevels')]
    public function test_the_staff_page_offers_only_these_levels(string $current_level , array $offered_levels , array $selected_level)
    {
        $owner = $this->createClinicOwner();
        // Its level is not the one of the next account in the list
        $this->createStaffOf($owner , '1');
        $staff = $this->createStaffOf($owner , $current_level);

        $dom = $this->parsePage($this->actingAs($owner)->get('/users/edit_group'));

        $select = '//select[@id="level_of_user_'.$staff->id.'"]' ;
        $this->assertSame($offered_levels , $this->valuesOf($dom->query($select.'/option[not(@disabled)]')));
        $this->assertSame($selected_level , $this->valuesOf($dom->query($select.'/option[@selected]')));
        // The browser does not send the form before the owner chose a level
        $this->assertSame(1 , $dom->query($select.'[@required]')->length);
    }

    public static function currentLevels(): array
    {
        return [
            'user'                         => [ '1' , [ '1' , '2' ] , [ '1' ] ] ,
            'admin'                        => [ '2' , [ '1' , '2' ] , [ '2' ] ] ,
            'guest, from an older version' => [ '0' , [ '1' , '2' ] , [ '' ] ] ,
            'owner level, set by hand'     => [ '3' , [ '1' , '2' ] , [ '' ] ] ,
        ];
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

    private function valuesOf(\DOMNodeList $elements): array
    {
        return array_map(function ($element) { return $element->getAttribute('value'); } , iterator_to_array($elements));
    }

    private function urlOf(string $route_name): string
    {
        return $route_name === 'ehr.create' ? route('ehr.create' , 'anyid') : route($route_name);
    }
}
