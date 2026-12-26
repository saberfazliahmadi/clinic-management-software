<?php
namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SubmitsPageForms;
use Tests\TestCase;

class SignInPagesTest extends TestCase
{
    use SubmitsPageForms;

    #[DataProvider('pages')]
    public function test_every_script_and_style_of_the_page_exists(string $address)
    {
        $files = [];
        foreach ( $this->parsePage($this->get($address))->query('//script/@src | //link[contains(@rel , "stylesheet")]/@href') as $file )
        {
            if( strpos($file->value , url('/').'/') === 0 )
            {
                $files[] = parse_url($file->value , PHP_URL_PATH);
            }
        }

        $this->assertNotEmpty($files);
        $this->assertSame([] , array_values(array_filter($files , function ($file) { return !is_file(public_path($file)); })));
    }

    public static function pages(): array
    {
        return [
            'login'          => [ '/login' ] ,
            'register'       => [ '/register' ] ,
            'password reset' => [ '/password/reset' ] ,
        ];
    }
}
