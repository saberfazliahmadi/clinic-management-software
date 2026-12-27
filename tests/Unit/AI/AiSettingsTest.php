<?php
namespace Tests\Unit\AI;

use App\Services\AI\AiSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AiSettingsTest extends TestCase
{
    private const SECRET = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1' ;

    private static function settings(array $changes = []): AiSettings
    {
        return new AiSettings($changes + [ 'enabled' => true , 'url' => 'http://127.0.0.1:8100' , 'secret' => self::SECRET , 'key_id' => 'k1' ]);
    }

    public function test_complete_settings_are_ready(): void
    {
        $settings = self::settings();

        $this->assertTrue($settings->isReady());
        $this->assertSame('http://127.0.0.1:8100' , $settings->url());
        $this->assertSame(hex2bin(self::SECRET) , $settings->key());
        $this->assertSame('k1' , $settings->keyId());
    }

    public static function valuesThatAreNotOn(): array
    {
        return [ [ false ] , [ null ] , [ '' ] , [ 'false' ] , [ 'off' ] , [ 'maybe' ] , [ 0 ] ];
    }

    #[DataProvider('valuesThatAreNotOn')]
    public function test_anything_but_a_clear_yes_is_off(mixed $enabled): void
    {
        $settings = self::settings([ 'enabled' => $enabled ]);

        $this->assertTrue($settings->isDisabled());
        $this->assertFalse($settings->isReady());
    }

    #[DataProvider('valuesThatAreNotOn')]
    public function test_the_checks_with_texts_of_patients_need_both_switches(mixed $value): void
    {
        $this->assertTrue(self::settings([ 'clinical_checks' => true ])->allowsClinicalChecks());
        $this->assertFalse(self::settings([ 'clinical_checks' => $value ])->allowsClinicalChecks());
        $this->assertFalse(self::settings([ 'clinical_checks' => true , 'enabled' => $value ])->allowsClinicalChecks());
        $this->assertFalse(self::settings()->allowsClinicalChecks());
    }

    public static function secretsThatAreNotSafe(): array
    {
        return [
            'none' => [ null ] , 'empty' => [ '' ] , 'short' => [ str_repeat('a1' , 31) ] , 'odd' => [ str_repeat('a1' , 32).'a' ] ,
            'no hex' => [ str_repeat('g1' , 32) ] , 'line break' => [ self::SECRET."\n" ] , 'sentence' => [ 'A long sentence is not a random secret, whatever its length may be.' ] ,
        ];
    }

    #[DataProvider('secretsThatAreNotSafe')]
    public function test_a_missing_or_weak_secret_is_not_used(?string $secret): void
    {
        $settings = self::settings([ 'secret' => $secret ]);

        $this->assertFalse($settings->isReady());
        $this->assertFalse($settings->isDisabled());
    }

    public static function addressesOfThePrivateNetwork(): array
    {
        return [
            [ 'http://localhost:8100' ] , [ 'http://127.0.0.1' ] , [ 'http://[::1]:8100' ] , [ 'http://192.168.1.20:8100' ] , [ 'http://10.0.0.5:8100' ] ,
            [ 'http://ai-service:8100' ] , [ 'http://host.docker.internal:8100' ] , [ 'https://ai.example.com' ] , [ 'http://127.0.0.1:8100/' ] ,
        ];
    }

    #[DataProvider('addressesOfThePrivateNetwork')]
    public function test_plain_http_is_allowed_in_the_private_network_and_https_everywhere(string $url): void
    {
        $settings = self::settings([ 'url' => $url ]);

        $this->assertTrue($settings->isReady());
        $this->assertSame(rtrim($url , '/') , $settings->url());
    }

    public static function addressesForPhotos(): array
    {
        return [
            [ 'http://127.0.0.1:8100' , true ] , [ 'https://127.0.0.1:8100' , true ] , [ 'https://localhost' , true ] , [ 'http://[::1]:8100' , true ] , [ 'https://10.0.0.5' , true ] ,
            [ 'https://AI-Service:8100' , true ] , [ 'http://host.docker.internal:8100' , true ] ,
            [ 'https://ai.example.com' , false ] , [ 'https://8.8.8.8' , false ] , [ 'https://127.0.0.1.example.com' , false ] , [ 'https://169.254.169.254' , false ] ,
            [ 'https://2130706433' , false ] , [ 'https://[2001:4860:4860::8888]' , false ] , [ 'http://8.8.8.8' , false ] , [ '' , false ] , [ null , false ] ,
        ];
    }

    #[DataProvider('addressesForPhotos')]
    public function test_photos_stay_in_the_private_network_also_with_https(?string $url , bool $is_allowed): void
    {
        $this->assertSame($is_allowed , self::settings([ 'url' => $url , 'clinical_checks' => true ])->allowsPhotoChecks());
        $this->assertFalse(self::settings([ 'url' => $url ])->allowsPhotoChecks());
        $this->assertFalse(self::settings([ 'url' => $url , 'clinical_checks' => true , 'enabled' => false ])->allowsPhotoChecks());
    }

    public static function addressesThatAreNotSafe(): array
    {
        return [
            [ 'http://ai.example.com' ] , [ 'http://8.8.8.8:8100' ] , [ 'http://127.0.0.1.example.com' ] , [ 'http://169.254.169.254' ] , [ 'http://0.0.0.0:8100' ] ,
            [ 'http://134744072' ] , [ 'http://name:password@127.0.0.1:8100' ] , [ 'http://127.0.0.1:8100/v1' ] , [ 'http://127.0.0.1:8100?a=b' ] , [ 'http://127.0.0.1:8100#a' ] ,
            [ 'ftp://127.0.0.1' ] , [ 'file:///etc/passwd' ] , [ '127.0.0.1:8100' ] , [ '' ] , [ null ] , [ 'http://127.0.0.1:99999' ] , [ "http://127.0.0.1:8100\n" ] ,
        ];
    }

    #[DataProvider('addressesThatAreNotSafe')]
    public function test_an_unsafe_or_unclear_address_is_not_used(?string $url): void
    {
        $this->assertFalse(self::settings([ 'url' => $url ])->isReady());
    }

    public function test_a_key_id_needs_the_format_of_the_header(): void
    {
        $this->assertFalse(self::settings([ 'key_id' => "k1\r\nX-Other: 1" ])->isReady());
        $this->assertFalse(self::settings([ 'key_id' => '' ])->isReady());
    }

    public function test_the_secret_does_not_show_up_in_a_dump(): void
    {
        $dump = print_r(self::settings() , true).json_encode(self::settings());

        $this->assertStringNotContainsString(substr(self::SECRET , 0 , 16) , $dump);
        $this->assertStringNotContainsString(hex2bin(substr(self::SECRET , 0 , 16)) , $dump);
    }
}
