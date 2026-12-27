<?php
namespace Tests;

use App\Services\AI\Inspector\Baseline;
use App\Services\AI\Inspector\Scenarios;

/**
 * Recorded answers for the AI inspector that the tests make up, so that they do not depend on what the model said.
 */
trait InventedBaseline
{
    /** @var string */
    private $baseline_file ;

    protected static function inventedBaseline(): array
    {
        $scenarios = [];
        foreach ( Scenarios::KEYS as $place => $key )
        {
            $runs = [];
            for ( $run = 1 ; $run <= 5 ; $run++ )
            {
                $answer = 'Answer '.$run.' about '.$key.'. The words that count.';
                $runs[] = [ 'seed' => $run , 'answer' => $answer , 'thinking' => null , 'seconds' => 1.5 , 'meets_criterion' => $run <= $place , 'quote' => 'The words that count.' , 'reason' => 'Reason '.$run.' about '.$key ];
            }
            $scenarios[$key] = [ 'prompt_sha256' => hash('sha256' , Scenarios::of($key)['prompt']) , 'runs' => $runs ];
        }
        return [
            'about'       => 'Made up by the tests' ,
            'recorded_on' => '2026-12-27' ,
            'model'       => [ 'name' => 'invented:1b' , 'digest' => str_repeat('ab' , 32) , 'parameters' => '1B' , 'quantization' => 'Q4' ] ,
            'program'     => 'Ollama 0.0.0' ,
            'options'     => [ 'temperature' => 1 , 'think' => false ] ,
            'scenarios'   => $scenarios ,
        ];
    }

    protected function useBaseline(array|string $content): void
    {
        $this->baseline_file ??= tempnam(sys_get_temp_dir() , 'baseline');
        file_put_contents($this->baseline_file , is_string($content) ? $content : json_encode($content));
        $this->app->bind(Baseline::class , fn () => new Baseline($this->baseline_file));
    }

    protected function deleteInventedBaseline(): void
    {
        $this->baseline_file === null ?: unlink($this->baseline_file);
    }
}
