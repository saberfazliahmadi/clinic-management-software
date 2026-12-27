<?php
namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DocumentationTest extends TestCase
{
    public static function documents(): array
    {
        $root = dirname(__DIR__ , 2);
        $files = [ $root.'/README.md' , $root.'/ai-service/README.md' , ...glob($root.'/docs/*/*.md') ];

        return array_combine(array_map(fn (string $file) => substr($file , strlen($root) + 1) , $files) , array_map(fn (string $file) => [ $file ] , $files));
    }

    #[DataProvider('documents')]
    public function test_every_link_leads_to_a_file_or_heading(string $file): void
    {
        $text = file_get_contents($file);
        preg_match_all('/\]\(([^)\s]+)\)|(?:src|href)="([^"]+)"/' , $text , $links , PREG_SET_ORDER);

        $broken = [];
        foreach ( $links as $link )
        {
            [ $path , $heading ] = explode('#' , $link[1] ?: $link[2] , 2) + [ 1 => null ];
            if( str_contains($path , '://') || str_starts_with($path , 'mailto:') )
            {
                continue;
            }
            $target = $path === '' ? $file : dirname($file).'/'.$path;
            if( !file_exists($target) || ($heading !== null && !in_array($heading , $this->headingsOf($target) , true)) )
            {
                $broken[] = $link[1] ?: $link[2];
            }
        }

        $this->assertSame([] , $broken);
    }

    public function test_every_design_decision_is_in_the_list(): void
    {
        $list = file_get_contents(base_path('docs/adr/README.md'));

        foreach ( glob(base_path('docs/adr/0*.md')) as $file )
        {
            $this->assertStringContainsString('('.basename($file).')' , $list);
        }
        $this->assertCount(7 , glob(base_path('docs/adr/0*.md')));
    }

    public function test_the_limits_of_the_prototype_stay_in_the_readme(): void
    {
        $readme = file_get_contents(base_path('README.md'));

        foreach ( [ 'not reviewed by a medical professional' , 'not a certified medical device' , 'off by default' , 'it never saw a photo of a patient' ] as $words )
        {
            $this->assertTrue(str_contains($readme , $words) , 'README.md does not say: '.$words);
        }
    }

    /** The names that GitHub gives to headings **/
    private function headingsOf(string $file): array
    {
        preg_match_all('/^#{1,6} (.+?)\s*$/m' , file_get_contents($file) , $headings);
        $names = $count = [];
        foreach ( $headings[1] as $heading )
        {
            $name = str_replace(' ' , '-' , preg_replace('/[^\pL\pN _-]/u' , '' , mb_strtolower($heading)));
            $names[] = isset($count[$name]) ? $name.'-'.$count[$name] : $name;
            $count[$name] = ($count[$name] ?? 0) + 1;
        }

        return $names;
    }
}
