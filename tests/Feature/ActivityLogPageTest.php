<?php
namespace Tests\Feature;

use App\Models\User;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class ActivityLogPageTest extends TestCase
{
    use SubmitsPageForms;

    /** @var User */
    private $clinic_owner ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner = $this->createClinicOwner([ 'name' => 'Leila Owner' ]);
        $this->actingAs($this->clinic_owner);
    }

    public function test_the_owner_sees_who_did_what_and_when()
    {
        $admin   = $this->createClinicOwner([ 'name' => 'Mina Admin' , 'parent_id' => $this->clinic_owner->id , 'user_level' => '2' ]);
        $patient = $this->createPatientOf($this->clinic_owner , [ 'patient_first_name' => 'Wolfgang' , 'patient_last_name' => 'Zimmermann' , 'patient_mobile_number' => '09359998877' , 'patient_last_appointment_date' => null ]);
        $this->saveEntry([ 'actor_user_id' => $admin->id , 'action' => 'patient.create' , 'entity_type' => 'Patient' , 'entity_id' => $patient->patient_id , 'created_at' => '2026-12-24 23:59:58' ]);
        $this->saveEntry([ 'actor_user_id' => $admin->id , 'action' => 'ehr.view' , 'entity_type' => 'EHR' , 'entity_id' => 7 , 'created_at' => '2026-12-25 08:05:00' ]);
        $this->saveEntry([ 'action' => 'appointment.cancel' , 'entity_type' => 'Appointment' , 'entity_id' => 45 , 'created_at' => '2026-12-26 10:15:00' ]);

        $response = $this->get('/users/activities_logs');

        $this->assertSame([
            [ '2026-12-26 10:15:00' , 'Leila Owner' , 'Canceled an appointment' , 'Appointment #45' ] ,
            [ '2026-12-25 08:05:00' , 'Mina Admin' , 'Opened a saved health record' , 'EHR #7' ] ,
            [ '2026-12-24 23:59:58' , 'Mina Admin' , 'Added a patient' , 'Patient #'.$patient->patient_id ] ,
        ] , $this->rowsOn($this->parsePage($response)));
        $response->assertDontSee('Wolfgang')->assertDontSee('Zimmermann')->assertDontSee('09359998877');
    }

    public function test_every_action_has_its_own_description()
    {
        foreach ( array_keys(\App\Models\ActivityLog::ACTIONS) as $action )
        {
            $this->saveEntry([ 'action' => $action ]);
        }

        $descriptions = array_column($this->rowsOn($this->parsePage($this->get('/users/activities_logs'))) , 2);

        $this->assertCount(32 , array_unique($descriptions));
        $this->assertSame([] , preg_grep('/\./' , $descriptions));
    }

    public function test_an_account_that_was_deleted_is_shown_with_its_number()
    {
        $staff   = $this->createStaffOf($this->clinic_owner , '1');
        $removed = $this->createStaffOf($this->clinic_owner , '1');
        $this->saveEntry([ 'actor_user_id' => $staff->id ]);
        $this->saveEntry([ 'actor_user_id' => $removed->id ]);
        $staff->delete();
        DB::table('users')->where('id' , $removed->id)->delete();

        $rows = $this->rowsOn($this->parsePage($this->get('/users/activities_logs')));

        $this->assertSame([ 'Deleted user #'.$removed->id , 'Deleted user #'.$staff->id ] , array_column($rows , 1));
    }

    public function test_a_clinic_sees_only_its_own_activity()
    {
        $other_owner = $this->createClinicOwner([ 'name' => 'Jean Sibelius' ]);
        // More than one page, so that nothing of it can hide behind the first one
        foreach ( range(1001 , 1060) as $entity_id )
        {
            $this->saveEntry([ 'clinic_id' => $other_owner->id , 'actor_user_id' => $other_owner->id , 'entity_id' => $entity_id ]);
            $entity_id % 25 !== 0 ?: $this->saveEntry([ 'entity_id' => $entity_id - 1000 ]);
        }

        foreach ( [ '' , '?page=1' , '?clinic_id='.$other_owner->id , '?client=json' ] as $query )
        {
            $response = $this->get('/users/activities_logs'.$query)->assertOk()->assertDontSee('Sibelius')->assertDontSee('#10');
            strpos($query , 'json') ?: $this->assertSame([ 'Patient #50' , 'Patient #25' ] , array_column($this->rowsOn($this->parsePage($response)) , 3));
        }
        $this->assertSame([] , $this->rowsOn($this->parsePage($this->get('/users/activities_logs?page=2'))));

        $this->assertCount(50 , $this->rowsOn($this->parsePage($this->actingAs($other_owner)->get('/users/activities_logs'))));
        $this->assertCount(10 , $this->rowsOn($this->parsePage($this->get('/users/activities_logs?page=2'))));
    }

    public function test_the_newest_fifty_entries_are_on_the_first_page()
    {
        foreach ( range(1 , 120) as $entity_id )
        {
            // The clock of the server was set back, the order stays the one in which it happened
            $this->saveEntry([ 'entity_id' => $entity_id , 'created_at' => now()->subMinutes($entity_id) ]);
        }

        $first_page = $this->parsePage($this->get('/users/activities_logs'));

        $this->assertSame($this->patientsFrom(120 , 71) , array_column($this->rowsOn($first_page) , 3));
        $links = $first_page->query('//ul[@class="pagination"]//a[@rel="next"]');
        $this->assertGreaterThan(0 , $links->length);
        $second_page = $this->parsePage($this->get($links->item(0)->getAttribute('href')));
        $this->assertSame($this->patientsFrom(70 , 21) , array_column($this->rowsOn($second_page) , 3));
        $this->assertSame($this->patientsFrom(20 , 1) , array_column($this->rowsOn($this->parsePage($this->get('/users/activities_logs?page=3'))) , 3));
    }

    public function test_a_clinic_without_activity_gets_a_message()
    {
        $this->get('/users/activities_logs')->assertOk()->assertSee('No activity has been recorded yet');
    }

    public function test_a_json_client_gets_only_the_names_of_the_users()
    {
        $this->saveEntry([]);

        $response = $this->get('/users/activities_logs?client=json')->assertOk();

        $this->assertSame([ 'id' => $this->clinic_owner->id , 'name' => 'Leila Owner' ] , $response->json('data.activity_logs.data.0.actor'));
        $response->assertDontSee($this->clinic_owner->email);
    }

    public function test_only_the_owner_of_the_clinic_opens_the_log()
    {
        $this->get('/users/activities_logs')->assertOk();
        // Level 3 of a staff member can only be set by hand in the database, it does not make them the owner
        foreach ( [ '0' , '1' , '2' , '3' ] as $level )
        {
            $this->actingAs($this->createStaffOf($this->clinic_owner , $level))->get('/users/activities_logs')->assertForbidden();
        }
        auth()->logout();
        $this->get('/users/activities_logs')->assertRedirect('/login');
    }

    public function test_the_menu_links_to_the_log_for_the_owner_only()
    {
        $link = '//a[@href="'.route('users.show.logs').'"]' ;

        $this->assertSame(1 , $this->parsePage($this->get('/home'))->query($link)->length);
        foreach ( [ '1' , '2' , '3' ] as $level )
        {
            $this->assertSame(0 , $this->parsePage($this->actingAs($this->createStaffOf($this->clinic_owner , $level))->get('/home'))->query($link)->length);
        }
    }

    public function test_an_error_of_the_database_leads_to_a_message()
    {
        \Illuminate\Support\Facades\Schema::drop('activity_logs');

        $this->get('/users/activities_logs')->assertRedirect('/home')->assertSessionHas('success_message' , 'We have an error to show the activity log');
    }

    private function saveEntry(array $values): void
    {
        DB::table('activity_logs')->insert($values + [
            'clinic_id'     => $this->clinic_owner->id ,
            'actor_user_id' => $this->clinic_owner->id ,
            'action'        => 'patient.create' ,
            'route_name'    => 'patients.store' ,
            'method'        => 'POST' ,
            'entity_type'   => 'Patient' ,
            'entity_id'     => 1 ,
            'created_at'    => now() ,
        ]);
    }

    private function patientsFrom(int $first , int $last): array
    {
        return array_map(function ($entity_id) { return 'Patient #'.$entity_id; } , range($first , $last));
    }

    private function rowsOn(DOMXPath $dom): array
    {
        return array_map(function ($row) use ($dom)
        {
            return array_map(function ($cell) { return trim($cell->textContent); } , iterator_to_array($dom->query('td' , $row)));
        } , iterator_to_array($dom->query('//table[@id="activity_log"]/tbody/tr')));
    }
}
