<?php
namespace App\Services\AI\Results;

use App\Services\AI\Privacy\ScrubbedParts;

/** Turns the codes of the medication check into the texts of the page. An answer that does not fit in every detail to what was
 sent is not used at all. The numbers of the parts become the original texts of the clinic here, which the service never saw **/
final class MedicationReport
{
    // The same lists as in ai-service/contracts/medication_v1.json
    public const SEVERITIES =
    [
        'contraindicated'     => 'Contraindicated' ,
        'not_recommended'     => 'Not recommended' ,
        'depends_on_severity' => 'Depends on the severity' ,
    ];
    public const COVERAGE =
    [
        'checked'          => null ,
        'redacted'         => 'not checked (redacted)' ,
        'unknown_drug'     => 'not checked (the rule base does not know this name)' ,
        'unclear'          => 'not completely checked (a part of it was not understood)' ,
        'dose_not_checked' => 'the daily dose was not checked' ,
    ];
    public const OUTCOMES = [ 'conflict' , 'incomplete' , 'no_rule_matched' ] ;

    // What a line of a proof can say: the kind of each of its values and the sentence for the page
    private const STATEMENTS =
    [
        'takes'               => [ [ 'part' , 'code' ] , 'The patient takes %2$s, because of %1$s.' ] ,
        'prescribed'          => [ [ 'part' , 'code' ] , '%1$s is prescribed and contains %2$s.' ] ,
        'recorded'            => [ [ 'part' , 'code' ] , '%1$s is named in the record and contains %2$s.' ] ,
        'allergic_to'         => [ [ 'part' , 'code' ] , '%1$s names an allergy to %2$s.' ] ,
        'has'                 => [ [ 'part' , 'code' ] , 'The patient has the condition %2$s, because of %1$s.' ] ,
        'has_condition'       => [ [ 'part' , 'code' ] , '%1$s names the condition %2$s.' ] ,
        'above_daily_maximum' => [ [ 'part' , 'code' ] , 'The daily dose of %2$s in %1$s is above the maximum.' ] ,
        'is_a'                => [ [ 'code' , 'code' ] , '%1$s is a kind of %2$s.' ] ,
        'in_class'            => [ [ 'code' , 'code' ] , '%1$s belongs to the class %2$s.' ] ,
        'different'           => [ [ 'any' , 'any' ] , '%1$s and %2$s are not the same.' ] ,
        'finding'             => [ [ 'code' , 'part' , 'part' ] , 'The rule "%1$s" matches %2$s and %3$s.' ] ,
    ];
    private const ADDRESS_OF_A_SOURCE = '~\Ahttps://(?:www\.ema\.europa\.eu|health\.ec\.europa\.eu|dailymed\.nlm\.nih\.gov)/~' ;

    /** @param array<int , string> $texts **/
    private function __construct(private array $texts)
    {
    }

    /** @return array|null what the page shows, or nothing if the answer does not fit **/
    public static function of(array $answer , ScrubbedParts $parts) : ?array
    {
        $report = new self($parts->originalTexts()) ;
        $result = $answer['result'] ?? null ;
        $steps  = $answer['trace']['steps'] ?? null ;
        if( !is_array($result) || !$report->isCoverageValid($result['coverage'] ?? null , $parts->redactedIds()) || !self::isListOf($result['findings'] ?? null , $report->isFindingValid(...))
            || !is_bool($result['allergies_recorded'] ?? null) || !is_string($result['knowledge_version'] ?? null) || !self::isListOf($steps , self::isStepValid(...)) )
        {
            return null ;
        }

        // The outcome follows from the rest. A service that says more than it has checked is not believed
        $statuses = array_column($result['coverage'] , 'status' , 'part') ;
        $outcome  = match (true)
        {
            $result['findings'] !== []                                                     => 'conflict' ,
            $result['allergies_recorded'] && array_unique(array_values($statuses)) === [ 'checked' ] => 'no_rule_matched' ,
            default                                                                        => 'incomplete' ,
        } ;
        if( ($result['outcome'] ?? null) !== $outcome )
        {
            return null ;
        }

        return [
            'outcome'            => $outcome ,
            'findings'           => array_map($report->prepareFinding(...) , $result['findings']) ,
            'not_checked'        => $report->prepareNotChecked($statuses) ,
            'allergies_recorded' => $result['allergies_recorded'] ,
            'knowledge_version'  => $result['knowledge_version'] ,
            'steps'              => $steps ,
        ] ;
    }

    // Every part exactly once, and the parts that were redacted here have to come back as redacted
    private function isCoverageValid(mixed $coverage , array $redacted_ids) : bool
    {
        if( !self::isListOf($coverage , static fn (mixed $entry) => is_array($entry) && is_int($entry['part'] ?? null) && is_string($entry['status'] ?? null) && array_key_exists($entry['status'] , self::COVERAGE)) )
        {
            return false ;
        }
        $statuses = array_column($coverage , 'status' , 'part') ;
        return array_column($coverage , 'part') === array_keys($this->texts)
            && array_filter($redacted_ids , static fn (int $id) => $statuses[$id] !== 'redacted') === [] ;
    }

    private function isFindingValid(mixed $finding) : bool
    {
        $daily   = $finding['daily_milligrams'] ?? null ;
        $maximum = $finding['maximum_milligrams'] ?? null ;
        return is_array($finding)
            && self::isCode($finding['rule'] ?? null)
            && is_string($finding['severity'] ?? null) && isset(self::SEVERITIES[$finding['severity']])
            && is_string($finding['title'] ?? null)
            && is_string($finding['explanation'] ?? null)
            && is_bool($finding['only_if_still_taken'] ?? null)
            && in_array($finding['found_by'] ?? null , [ 'rules' , 'model' ] , true)
            && (($daily === null && $maximum === null) || ((is_int($daily) || is_float($daily)) && (is_int($maximum) || is_float($maximum))))
            && ($finding['sources'] ?? []) !== [] && self::isListOf($finding['sources'] , self::isSourceValid(...))
            && $this->isProofValid($finding['proof'] ?? null , $finding['rule'] , $finding['parts'] ?? null) ;
    }

    private static function isSourceValid(mixed $source) : bool
    {
        return is_array($source) && is_string($source['name'] ?? null) && is_string($source['url'] ?? null) && preg_match(self::ADDRESS_OF_A_SOURCE , $source['url']) === 1 ;
    }

    /** The first line is the finding. All other lines are the reason for exactly one line above them, so there is no circle and no loose end **/
    private function isProofValid(mixed $proof , string $rule , mixed $parts) : bool
    {
        if( $proof === [] || !self::isListOf($proof , $this->isStatementValid(...)) || $proof[0]['predicate'] !== 'finding' || $proof[0]['terms'][0] !== $rule )
        {
            return false ;
        }

        $reasons = [] ;
        foreach ($proof as $place => $line)
        {
            foreach ($line['because'] as $reason)
            {
                if( !is_int($reason) || $reason <= $place )
                {
                    return false ;
                }
                $reasons[] = $reason ;
            }
        }
        sort($reasons) ;

        $parts_of_proof = array_unique([ $this->partOf($proof[0]['terms'][1]) , $this->partOf($proof[0]['terms'][2]) ]) ;
        sort($parts_of_proof) ;
        return $reasons === array_slice(array_keys($proof) , 1) && $parts === $parts_of_proof ;
    }

    private function isStatementValid(mixed $line) : bool
    {
        if( !is_array($line) || !is_string($line['predicate'] ?? null) || !isset(self::STATEMENTS[$line['predicate']]) || !is_array($line['because'] ?? null) || !array_is_list($line['because']) )
        {
            return false ;
        }
        // A fact has neither a rule nor a reason. "different" is a rule that needs no reason
        $rule  = $line['rule'] ?? null ;
        $kinds = self::STATEMENTS[$line['predicate']][0] ;
        if( ($rule !== null && !self::isCode($rule)) || ($rule !== null && $rule !== 'different') !== ($line['because'] !== []) || !self::isListOf($line['terms'] ?? null , self::isCode(...)) || count($line['terms']) !== count($kinds) )
        {
            return false ;
        }
        foreach ($kinds as $place => $kind)
        {
            $is_part = str_starts_with($line['terms'][$place] , 'part_') ;
            if( ($is_part && $this->partOf($line['terms'][$place]) === null) || ($kind !== 'any' && $is_part !== ($kind === 'part')) )
            {
                return false ;
            }
        }
        return true ;
    }

    private static function isStepValid(mixed $step) : bool
    {
        if( !is_array($step) || !self::isCode($step['name'] ?? null) || !in_array($step['status'] ?? null , [ 'ok' , 'skipped' , 'failed' ] , true) || !is_numeric($step['duration_ms'] ?? null) || !is_array($step['details'] ?? null) )
        {
            return false ;
        }
        foreach ($step['details'] as $name => $value)
        {
            // A name of a class can stand for a problem, but there is never a free text
            if( !preg_match('/\A[A-Za-z0-9_]+\z/' , (string) $name) || !(is_int($value) || is_bool($value) || (is_string($value) && preg_match('/\A[A-Za-z0-9_]{1,80}\z/' , $value))) )
            {
                return false ;
            }
        }
        return true ;
    }

    private static function isListOf(mixed $list , callable $is_valid) : bool
    {
        return is_array($list) && array_is_list($list) && array_filter($list , static fn (mixed $entry) => !$is_valid($entry)) === [] ;
    }

    private static function isCode(mixed $value) : bool
    {
        return is_string($value) && preg_match('/\A[a-z0-9_]{1,80}\z/' , $value) === 1 ;
    }

    private function partOf(string $term) : ?int
    {
        return preg_match('/\Apart_([1-9][0-9]{0,5})\z/' , $term , $found) && isset($this->texts[(int) $found[1]]) ? (int) $found[1] : null ;
    }

    private function prepareFinding(array $finding) : array
    {
        $notes = [] ;
        if( isset($finding['daily_milligrams']) )
        {
            $notes[] = 'Daily dose: '.$finding['daily_milligrams'].' mg. Maximum: '.$finding['maximum_milligrams'].' mg.' ;
        }
        if( $finding['only_if_still_taken'] )
        {
            $notes[] = 'This applies only if the drug is still taken.' ;
        }
        if( $finding['found_by'] === 'model' )
        {
            $notes[] = 'At least one of the names was found by the language model and not by the fixed rules.' ;
        }

        return [
            'title'       => $finding['title'] ,
            'severity'    => self::SEVERITIES[$finding['severity']] ,
            'explanation' => $finding['explanation'] ,
            'entries'     => array_map(fn (int $id) => $this->texts[$id] , $finding['parts']) ,
            'notes'       => $notes ,
            'sources'     => array_map(static fn (array $source) => [ 'name' => $source['name'] , 'url' => $source['url'] ] , $finding['sources']) ,
            'proof'       => array_map(fn (array $line) => $this->prepareStatement($line , $finding['title']) , $finding['proof']) ,
        ] ;
    }

    private function prepareStatement(array $line , string $title) : string
    {
        $terms = array_map(fn (string $term) => ($id = $this->partOf($term)) === null ? str_replace('_' , ' ' , $term) : '"'.$this->texts[$id].'"' , $line['terms']) ;
        if( $line['predicate'] !== 'finding' )
        {
            return sprintf(self::STATEMENTS[$line['predicate']][1] , ...$terms) ;
        }
        return $terms[1] === $terms[2] ? sprintf('The rule "%s" matches %s.' , $title , $terms[1]) : sprintf(self::STATEMENTS['finding'][1] , $title , $terms[1] , $terms[2]) ;
    }

    private function prepareNotChecked(array $statuses) : array
    {
        $not_checked = [] ;
        foreach ($statuses as $id => $status)
        {
            if( self::COVERAGE[$status] !== null )
            {
                $not_checked[] = [ 'entry' => $this->texts[$id] , 'reason' => self::COVERAGE[$status] ] ;
            }
        }
        return $not_checked ;
    }
}
