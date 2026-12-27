<?php
namespace App\Services\AI\Inspector;

use App\Services\AI\Privacy\GuidelineIndex;
use App\Services\AI\Results\GuidelineDecision;
use App\Services\AI\Results\GuidelineReport;
use App\Services\AI\Tasks\PhotoWords;

/** Brings the four kinds of verified answers into one form, so that the inspector needs only one page. All texts are plain:
 headline and meaning, found (what the rules found), links, why (step by step) and tables with the numbers behind it **/
final class ExampleReport
{
    public static function ofMedication(array $report) : array
    {
        $count = count($report['findings']) ;
        $found = $links = $why = [] ;
        foreach ($report['findings'] as $finding)
        {
            $found[] = $finding['title'].': '.$finding['severity'] ;
            $found[] = $finding['explanation'] ;
            foreach ($finding['entries'] as $entry)
            {
                $found[] = 'In the record: "'.$entry.'"' ;
            }
            array_push($links , ...$finding['sources']) ;
            array_push($why , ...$finding['proof']) ;
        }
        $not_checked = array_map(static fn (array $entry) => [ $entry['entry'] , $entry['reason'] ] , $report['not_checked']) ;

        return self::form(
            match ($report['outcome'])
            {
                'conflict'   => $count.' possible '.($count === 1 ? 'conflict' : 'conflicts').' found' ,
                'incomplete' => 'The check is incomplete' ,
                default      => 'No rule of this small rule base matched' ,
            } ,
            'The rule base is small and was not reviewed by a medical professional, so there can be more conflicts than it knows. Doctors read the sources and decide.' ,
            $found , $links , $why ,
            [
                self::table('Not checked completely' , [ 'Entry' , 'Reason' ] , $not_checked) ,
                self::table('Rules' , [ 'Name' , 'Value' ] , [ [ 'Version of the rules' , $report['knowledge_version'] ] , [ 'Outcome' , $report['outcome'] ] ]) ,
            ] ,
        ) ;
    }

    public static function ofSchedule(array $report) : array
    {
        return self::form(
            [ 'conflict' => 'These entries can not all be true' , 'schedule_found' => 'One possible schedule was found' , 'undecided' => 'The check could not decide' ][$report['outcome']] ,
            match (true)
            {
                $report['outcome'] === 'schedule_found' => 'It is only an example of times that fit together.' ,
                $report['outcome'] === 'undecided'      => 'The search used up its limit, so nothing is known about these entries.' ,
                $report['conflict']['is_minimal']       => 'If you leave out any one of them, the others fit together.' ,
                default                                 => 'Perhaps not all of them are needed for the conflict.' ,
            } ,
            $report['conflict']['entries'] ?? [] , [] , $report['conflict']['reasons'] ?? [] ,
            [
                self::table('Lengths' , [ 'What was compared' ] , array_map(static fn (string $duration) => [ $duration ] , $report['durations'])) ,
                self::table('Result' , [ 'Name' , 'Value' ] , [ [ 'Outcome' , $report['outcome'] ] , [ 'No entry of the conflict can be left out' , ($report['conflict']['is_minimal'] ?? false) ? 'yes' : 'no' ] ]) ,
            ] ,
        ) ;
    }

    public static function ofGuidelines(array $report , GuidelineIndex $index) : array
    {
        $decision  = $report['decision'] ;
        $source_of = static fn (int $id) => $index->row($id)['title'].' ('.$index->row($id)['year'].')' ;
        $conflicts = array_map(static fn (array $conflict) => $source_of($conflict['first']).' and '.$source_of($conflict['second']).': '.GuidelineDecision::CONFLICTS[$conflict['kind']] , $decision['conflicts']) ;
        $quotes    = array_map(static fn (array $passage) => $source_of($passage['id']).': "'.$index->row($passage['id'])['text'].'"' , $report['passages']) ;

        [ $headline , $meaning ] = match (true)
        {
            $report['outcome'] === 'not_searched'  => [ 'This question was not searched' , 'It looks like an instruction to the computer and not like a question to the guidelines. So neither the search nor a language model saw it.' ] ,
            $decision['conflicts'] !== []          => [ 'The guidelines disagree' , 'The page shows both texts word for word, the newer one first, and chooses none of them: newer does not always mean valid. A responsible clinician has to decide.' ] ,
            $report['passages'] !== []             => [ 'Passages that fit best' , 'These are the exact texts of the guidelines and not an answer.' ] ,
            default                                => [ 'No passage fits this question well enough' , 'This does not mean that the guidelines say nothing about it.' ] ,
        } ;
        $scores = array_map(static fn (array $passage) => [ '#'.$passage['id'] , self::number($passage['score']) , ...array_map(self::number(...) , array_values($passage['features'])) , $passage['sha256'] ] , $report['passages']) ;

        return self::form($headline , $meaning , [ ...$conflicts , ...$quotes ] , [] , array_values(array_intersect_key(GuidelineDecision::REASONS , array_flip($decision['reasons']))) ,
            [
                self::table('Decision' , [ 'Name' , 'Value' ] , [ [ 'Decision' , $decision['disposition'] ] , [ 'Reasons' , implode(', ' , $decision['reasons']) ] , [ 'Patients of the question' , $decision['patients'] ] ]) ,
                self::table('Scores of the passages' , [ 'Passage' , 'Score' , ...array_values(GuidelineReport::FEATURES) , 'SHA-256' ] , $scores) ,
            ] ,
        ) ;
    }

    public static function ofPhoto(array $report) : array
    {
        [ $headline , $meaning ] = PhotoWords::DISPOSITIONS[$report['disposition']] ;
        $found = array_map(static fn (string $reason) => PhotoWords::REASONS[$reason] , $report['reasons']) ;
        if( $report['disposition'] === 'NOT_LIKE_TRAINING_IMAGES' )
        {
            $found[] = 'No name of a shape, no heatmap and no similar photos: the page does not guess.' ;
        }
        $rows = [ [ 'Decision' , $report['disposition'] ] ] ;
        if( $report['shape'] !== null )
        {
            $rows[] = [ 'Shape model' , PhotoWords::SHAPE_MODEL ] ;
            $rows[] = [ 'Distance from the drawings of the training (limit: '.PhotoWords::MOST_DISTANCE.')' , self::number($report['shape']['distance']) ] ;
        }
        foreach ($report['measures'] ?? [] as $name => $value)
        {
            $rows[] = [ 'Measured: '.$name , is_float($value) ? self::number($value) : (string) $value ] ;
        }
        return self::form($headline , $meaning , $found , [] , [] , [ self::table('Numbers behind the decision' , [ 'Name' , 'Value' ] , $rows) ]) ;
    }

    private static function form(string $headline , string $meaning , array $found , array $links , array $why , array $tables) : array
    {
        return [ 'headline' => $headline , 'meaning' => $meaning , 'found' => $found , 'links' => $links , 'why' => $why , 'tables' => array_values(array_filter($tables , static fn (array $table) => $table['rows'] !== [])) ] ;
    }

    private static function table(string $title , array $head , array $rows) : array
    {
        return [ 'title' => $title , 'head' => $head , 'rows' => $rows ] ;
    }

    private static function number(int|float $value) : string
    {
        return number_format((float) $value , 3) ;
    }
}
