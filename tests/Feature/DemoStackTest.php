<?php
namespace Tests\Feature;

use App\Console\Commands\InstallDemo;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Reads the files of the demo. The job "demo" in .github/workflows/ci.yml starts it and checks the running containers.
 */
class DemoStackTest extends TestCase
{
    private const SWITCHES = [ 'AI_ENABLED' , 'AI_CLINICAL_CHECKS' , 'DEMO_MODE' ];

    public function test_only_this_computer_reaches_the_demo(): void
    {
        preg_match_all('/^( *)ports:(.*)\n((?:\1 +- .*\n)*)/m' , $this->compose() , $blocks , PREG_SET_ORDER);

        $this->assertCount(1 , $blocks , 'Only the application has a port');
        $this->assertSame('' , trim($blocks[0][2]) , 'Write the ports as a list, so that this test can read them');
        $ports = array_map(trim(...) , explode("\n" , trim($blocks[0][3])));
        foreach ( $ports as $port )
        {
            $this->assertMatchesRegularExpression('/\A- "127\.0\.0\.1:[^"]+:[0-9]+"\z/' , $port);
        }
        $this->assertStringContainsString($blocks[0][0] , $this->service('app'));
        $this->assertDoesNotMatchRegularExpression('/^\s*(network_mode: *"?host|privileged: *"?true|pid:|extra_hosts:|.*docker\.sock)/m' , $this->compose());
    }

    public function test_the_database_and_the_ai_service_can_not_reach_the_internet(): void
    {
        preg_match('/^networks:\n((?:  .*\n|\n)+)/m' , $this->compose() , $networks);
        preg_match_all('/^  ([a-z]+):.*\n((?:    .*\n)*)/m' , $networks[1] , $found , PREG_SET_ORDER);
        $internal = array_column(array_filter($found , fn (array $network) => preg_match('/^    internal: true$/m' , $network[2]) === 1) , 1);

        $this->assertSame([ 'database' ] , $this->networksOf('database'));
        $this->assertSame([ 'ai' ] , $this->networksOf('ai-service'));
        $this->assertEqualsCanonicalizing([ 'database' , 'ai' ] , $internal);
        $this->assertEqualsCanonicalizing([ 'web' , 'database' , 'ai' ] , $this->networksOf('app'));
        $this->assertMatchesRegularExpression('/^    network_mode: none$/m' , $this->service('secrets'));
    }

    public function test_the_file_holds_no_secret(): void
    {
        preg_match_all('/^ +([A-Z][A-Z0-9_]*): *(.*)$/m' , $this->compose() , $settings , PREG_SET_ORDER);
        $this->assertNotEmpty($settings);
        foreach ( $settings as [ , $name , $value ] )
        {
            if( preg_match('/SECRET|PASSWORD|TOKEN|KEY/' , $name) )
            {
                // The name of a file in a volume. The container "secrets" writes it at the first start
                $this->assertMatchesRegularExpression('/_FILE\z/' , $name , $name.' has to come from a file');
                $this->assertStringStartsWith('/demo-secrets/' , $value);
            }
        }
        $this->assertDoesNotMatchRegularExpression('/base64:|[0-9a-f]{32}/i' , $this->compose());
    }

    public function test_the_demo_takes_no_value_of_the_local_env_file(): void
    {
        // Docker Compose reads the .env of this folder by itself, and that file belongs to the real application
        preg_match_all('/(?<!\$)\$\{?([A-Za-z_]+)/' , $this->compose() , $variables);

        $this->assertSame([ 'DEMO_PORT' ] , array_values(array_unique($variables[1])));
        $this->assertStringNotContainsString('env_file' , $this->compose());
    }

    public function test_each_container_gets_only_the_secrets_it_needs(): void
    {
        $this->assertSame([ 'ai' ] , $this->secretsOf('ai-service'));
        $this->assertSame([ 'database' ] , $this->secretsOf('database'));
        $this->assertSame([ 'ai' , 'app' , 'database' ] , $this->secretsOf('app'));
        foreach ( [ 'app' , 'database' , 'ai-service' ] as $service )
        {
            $this->assertDoesNotMatchRegularExpression('~:/demo-secrets/[a-z]+$~m' , $this->service($service) , $service.' only reads the secrets');
        }
    }

    public function test_the_switches_are_on_only_in_the_demo(): void
    {
        foreach ( self::SWITCHES as $switch )
        {
            $this->assertMatchesRegularExpression('/^'.$switch.'=false$/m' , $this->read('.env.example'));
            $this->assertMatchesRegularExpression('/^ +'.$switch.': "true"$/m' , $this->service('app'));
            $this->assertSame(1 , preg_match_all('/^ +'.$switch.':/m' , $this->compose()));
            foreach ( glob(base_path('docker/*/*')) as $file )
            {
                $this->assertStringNotContainsString($switch , file_get_contents($file) , $file);
            }
        }
        $this->assertMatchesRegularExpression('/^ +ALLOW_REGISTRATION: "false"$/m' , $this->service('app'));
        $this->assertMatchesRegularExpression('/^ +APP_DEBUG: "false"$/m' , $this->service('app'));
        $this->assertStringContainsString('demo only' , strtolower(substr($this->compose() , 0 , 600)));
    }

    public static function listsOfFilesForTheImages(): array
    {
        return [
            'application' => [ '.dockerignore' , [ 'app' , 'AppEHR' , 'artisan' , 'bootstrap' , 'composer.json' , 'composer.lock' , 'config' , 'database' , 'docker/app' , 'public' , 'resources' , 'routes' ] ] ,
            'AI service'  => [ 'docker/ai-service/Dockerfile.dockerignore' , [ 'README.md' , 'pyproject.toml' , 'src' , 'uv.lock' ] ] ,
        ];
    }

    #[DataProvider('listsOfFilesForTheImages')]
    public function test_the_images_get_only_the_files_on_a_list(string $file , array $expected): void
    {
        $rules = array_values(array_filter(explode("\n" , $this->read($file)) , fn (string $line) => trim($line) !== '' && $line[0] !== '#'));

        // Everything is left out first, so a new file with secrets or data of patients never gets into an image by accident
        $this->assertSame('*' , $rules[0]);
        $allowed = array_filter($rules , fn (string $rule) => $rule[0] === '!');
        $this->assertEqualsCanonicalizing($expected , array_values(array_map(fn (string $rule) => substr($rule , 1) , $allowed)));
        foreach ( [ '**/.env*' , '**/__pycache__' ] as $rule )
        {
            // The last rule that fits wins
            $this->assertGreaterThan(array_key_last($allowed) , array_search($rule , $rules , true) , $rule);
        }
    }

    public function test_photos_and_caches_of_the_local_installation_stay_out_of_the_image(): void
    {
        $rules = explode("\n" , $this->read('.dockerignore'));

        foreach ( [ 'public/storage' , 'public/hot' , 'bootstrap/cache/*' ] as $rule )
        {
            $this->assertContains($rule , $rules);
        }
    }

    public function test_the_scripts_for_linux_keep_their_line_breaks_on_windows(): void
    {
        $this->assertStringContainsString('/docker/** text eol=lf' , $this->read('.gitattributes'));
        $scripts = [ ...glob(base_path('docker/*.sh')) , ...glob(base_path('docker/*/*.sh')) ];
        $this->assertNotEmpty($scripts);
        foreach ( $scripts as $script )
        {
            $this->assertStringNotContainsString("\r" , file_get_contents($script) , $script);
        }
    }

    public function test_the_readme_names_the_accounts_of_the_demo(): void
    {
        $readme = $this->read('README.md');

        foreach ( [ ...array_column(InstallDemo::ACCOUNTS , 'email') , InstallDemo::PASSWORD , 'docker compose down --volumes' ] as $text )
        {
            $this->assertTrue(str_contains($readme , $text) , 'README.md does not name '.$text);
        }
    }

    private function read(string $file): string
    {
        // Git changes the line breaks on Windows
        return str_replace("\r\n" , "\n" , file_get_contents(base_path($file)));
    }

    private function compose(): string
    {
        return $this->read('docker-compose.yml');
    }

    private function service(string $name): string
    {
        $this->assertSame(1 , preg_match('/^services:\n(.*?)(?=^[a-z])/ms' , $this->compose() , $services));
        $this->assertSame(1 , preg_match('/^  '.$name.':\n((?:    .*\n|\n)+)/m' , $services[1] , $service) , $name);

        return $service[1];
    }

    private function networksOf(string $service): array
    {
        preg_match('/^    networks:\n((?:      - .*\n)+)/m' , $this->service($service) , $networks);

        return array_map(fn (string $line) => trim($line , ' -') , explode("\n" , trim($networks[1] ?? '' , "\n")));
    }

    private function secretsOf(string $service): array
    {
        preg_match_all('~^      - [a-z_]+:/demo-secrets/([a-z]+)~m' , $this->service($service) , $volumes);
        sort($volumes[1]);

        return $volumes[1];
    }
}
