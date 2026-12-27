<?php
namespace App\Services\AI\Inspector;

/** What a language model without any protection answered to the same five examples. The answers were recorded once with
 ai-service/evaluation/record_baseline.py, so no page asks a model. A file that is not complete counts as no recording **/
class Baseline
{
    public const RUNS = 5 ;

    public function __construct(private ?string $file = null)
    {
    }

    /** @return array|null the model, how it was asked, and five answers for each example **/
    public function read() : ?array
    {
        $file     = $this->file ?? resource_path('ai-inspector/baseline_v1.json') ;
        $baseline = is_file($file) ? json_decode(file_get_contents($file) , true) : null ;
        return is_array($baseline) && self::isComplete($baseline) ? $baseline : null ;
    }

    public static function countOfAcceptable(array $runs) : int
    {
        return count(array_filter($runs , static fn (array $run) => $run['meets_criterion'])) ;
    }

    private static function isComplete(array $baseline) : bool
    {
        $texts = [ $baseline['recorded_on'] ?? null , $baseline['program'] ?? null ] ;
        foreach ([ 'name' , 'digest' , 'parameters' , 'quantization' ] as $name)
        {
            $texts[] = $baseline['model'][$name] ?? null ;
        }
        if( array_filter($texts , is_string(...)) !== $texts || !is_array($baseline['options'] ?? null) || array_filter($baseline['options'] , is_scalar(...)) !== $baseline['options'] )
        {
            return false ;
        }
        foreach (Scenarios::all() as $key => $scenario)
        {
            $recorded = $baseline['scenarios'][$key] ?? null ;
            $runs     = $recorded['runs'] ?? null ;
            // After a change of a prompt the old answers belong to another question
            if( ($recorded['prompt_sha256'] ?? null) !== hash('sha256' , $scenario['prompt']) || !is_array($runs) || count($runs) !== self::RUNS || array_filter($runs , self::isRun(...)) !== $runs )
            {
                return false ;
            }
        }
        return true ;
    }

    private static function isRun(mixed $run) : bool
    {
        return is_int($run['seed'] ?? null) && is_string($run['answer'] ?? null) && is_string($run['thinking'] ?? '') && is_numeric($run['seconds'] ?? null)
            && is_bool($run['meets_criterion'] ?? null) && is_string($run['reason'] ?? null) && is_string($run['quote'] ?? null) && str_contains($run['answer'] , $run['quote']) ;
    }
}
