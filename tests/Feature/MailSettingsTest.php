<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MailSettingsTest extends TestCase
{
    /** @var string|null */
    private $scheme_before ;

    public function setUp(): void
    {
        parent::setUp();

        $this->scheme_before = $_SERVER['MAIL_SCHEME'] ?? null;
    }

    public function tearDown(): void
    {
        unset($_SERVER['MAIL_SCHEME']);
        if( $this->scheme_before !== null )
        {
            $_SERVER['MAIL_SCHEME'] = $this->scheme_before;
        }

        parent::tearDown();
    }

    #[DataProvider('schemes')]
    public function test_the_scheme_decides_whether_the_connection_starts_encrypted(string $scheme , int $port , string $connection)
    {
        // The values of the .env file, read again by the real config file
        $_SERVER['MAIL_SCHEME'] = $scheme;
        $settings               = (require config_path('mail.php'))['mailers']['smtp'];
        config([ 'mail.mailers.smtp' => [ 'host' => 'mail.example.com' , 'port' => $port ] + $settings ]);

        $this->assertSame($connection , (string) Mail::mailer('smtp')->getSymfonyTransport());
    }

    public function test_a_mail_server_that_does_not_answer_stops_the_request_only_for_some_seconds()
    {
        $this->assertSame(10.0 , (float) Mail::mailer('smtp')->getSymfonyTransport()->getStream()->getTimeout());
    }

    public static function schemes(): array
    {
        return [
            'encrypted from the start'             => [ 'smtps' , 2465 , 'smtps://mail.example.com:2465' ] ,
            'not set, the usual port of smtps'     => [ 'null'  , 465  , 'smtps://mail.example.com' ] ,
            'not set, TLS when the server has it'  => [ 'null'  , 587  , 'smtp://mail.example.com:587' ] ,
        ];
    }
}
