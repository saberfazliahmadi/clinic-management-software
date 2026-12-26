<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class UserSecretsTest extends TestCase
{
    use SubmitsPageForms;

    /** @var User */
    private $clinic_owner ;

    public function setUp(): void
    {
        parent::setUp();

        $this->clinic_owner = $this->createClinicOwner([ 'remember_token' => Str::random(60) ]);
        $this->createStaffOf($this->clinic_owner , config('global.admin_level'))->forceFill([ 'remember_token' => Str::random(60) ])->save();
        // This user never used "remember me"
        $this->createStaffOf($this->clinic_owner , config('global.user_level'))->forceFill([ 'remember_token' => null ])->save();
        $this->actingAs($this->clinic_owner);
    }

    #[DataProvider('pages')]
    public function test_a_settings_page_has_no_login_token_and_no_password_hash(string $address)
    {
        $page = $this->get($address)->assertOk()->getContent();

        foreach ( User::all() as $user )
        {
            $this->assertStringNotContainsString($user->password , $page);
            if( $user->remember_token !== null )
            {
                $this->assertStringNotContainsString($user->remember_token , $page);
            }
        }
    }

    public static function pages(): array
    {
        return [
            'staff'        => [ '/users/edit_group' ] ,
            'own settings' => [ '/users/edit' ] ,
            'password'     => [ '/users/edit_password' ] ,
        ];
    }

    public function test_every_script_of_the_staff_page_finds_its_own_field()
    {
        $dom     = $this->parsePage($this->get('/users/edit_group'));
        $scripts = '';
        foreach ( $dom->query('//script') as $script )
        {
            $scripts .= $script->textContent;
        }
        preg_match_all('/\$\("#(tags_[^"]+)"\)\.tagsInput/' , $scripts , $ids);

        // Two users with the fields of doctors, hypersensitivity, drugs, diets, return dates and prices
        $ids = array_filter($ids[1] , function ($id) { return strpos($id , 'tags_4') !== 0; });
        $this->assertCount(12 , $ids);
        $this->assertSame($ids , array_unique($ids));
        foreach ( $ids as $id )
        {
            $this->assertSame(1 , $dom->query('//*[@id="'.$id.'"]')->length , $id);
        }
    }
}
