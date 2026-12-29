<?php
namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DocumentationTest extends TestCase
{
    /** The guides in plain English belong to the README, so they are checked together with it **/
    public static function documents(): array
    {
        $root = dirname(__DIR__ , 2);
        $guides = glob($root.'/docs/plain-english/*.md');
        $documents = [ 'README.md' => [ [ $root.'/README.md' , ...$guides ] ] ];
        foreach ( [ $root.'/ai-service/README.md' , ...array_diff(glob($root.'/docs/*/*.md') , $guides) ] as $file )
        {
            $documents[substr($file , strlen($root) + 1)] = [ [ $file ] ];
        }

        return $documents;
    }

    #[DataProvider('documents')]
    public function test_every_link_leads_to_a_file_or_heading(array $files): void
    {
        $broken = [];
        foreach ( $files as $file )
        {
            preg_match_all('/\]\(([^)\s]+)\)|(?:src|href)="([^"]+)"/' , file_get_contents($file) , $links , PREG_SET_ORDER);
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
                    $broken[] = basename($file).': '.($link[1] ?: $link[2]);
                }
            }
        }

        $this->assertSame([] , $broken);
    }

    public function test_every_design_decision_and_every_guide_is_in_its_list(): void
    {
        $list = file_get_contents(base_path('docs/adr/README.md'));

        foreach ( glob(base_path('docs/adr/0*.md')) as $file )
        {
            $this->assertStringContainsString('('.basename($file).')' , $list);
        }
        $this->assertCount(7 , glob(base_path('docs/adr/0*.md')));

        $readme = file_get_contents(base_path('README.md'));
        $list = file_get_contents(base_path('docs/plain-english/README.md'));
        foreach ( $this->guides() as $file )
        {
            $this->assertStringContainsString('('.basename($file).')' , $list);
            $this->assertStringContainsString('(docs/plain-english/'.basename($file).')' , $readme);
        }
        $this->assertCount(6 , $this->guides());
    }

    public function test_the_limits_of_the_prototype_stay_in_the_readme_and_the_guides(): void
    {
        $readme = file_get_contents(base_path('README.md'));

        foreach ( [ 'not reviewed by a medical professional' , 'not a certified medical device' , 'off by default' , 'it never saw a photo of a patient' ] as $words )
        {
            $this->assertTrue(str_contains($readme , $words) , 'README.md does not say: '.$words);
        }
        foreach ( [ base_path('docs/plain-english/README.md') , ...$this->guides() ] as $file )
        {
            foreach ( [ 'not reviewed by a medical professional' , 'not a certified medical device' , 'off by default' ] as $words )
            {
                $this->assertTrue(str_contains(file_get_contents($file) , $words) , basename($file).' does not say: '.$words);
            }
        }
    }

    private function guides(): array
    {
        return array_filter(glob(base_path('docs/plain-english/*.md')) , fn (string $file) => basename($file) !== 'README.md');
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
