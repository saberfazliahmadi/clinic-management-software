<?php
namespace App\Services\AI\Privacy;

use InvalidArgumentException;

/** Whole texts by their field. It can not be made without scrubbing, and it has no field for a name or a number **/
final class ScrubbedPayload implements AiPayload
{
    public const FIELDS = [ 'note' , 'surgery_history' , 'disease_background' , 'medication_history' , 'allergies_history' , 'more_description' ] ;

    private function __construct(private array $clinical_texts , private array $counts , private array $changed_fields)
    {
    }

    public static function of(#[\SensitiveParameter] array $clinical_texts , PatientIdentifiers $identifiers) : self
    {
        $scrubber       = new PhiScrubber($identifiers) ;
        $scrubbed_texts = $counts = $changed_fields = [] ;
        foreach ($clinical_texts as $field => $text)
        {
            if( !in_array($field , self::FIELDS , true) )
            {
                throw new InvalidArgumentException('This field is not in the list of the clinical texts') ;
            }
            if( trim((string) $text) === '' )
            {
                continue ;
            }

            $scrubbed               = $scrubber->scrub($text) ;
            $scrubbed_texts[$field] = $scrubbed['text'] ;
            foreach ($scrubbed['counts'] as $kind => $count)
            {
                $counts[$kind] = ($counts[$kind] ?? 0) + $count ;
            }
            $scrubbed['counts'] === [] ?: $changed_fields[] = $field ;
        }
        return new self($scrubbed_texts , $counts , $changed_fields) ;
    }

    public function toArray() : array
    {
        return [ 'clinical_texts' => $this->clinical_texts ] ;
    }

    public function clinicalTexts() : array
    {
        return $this->clinical_texts ;
    }

    /** How often something of each kind was removed, without the removed values **/
    public function counts() : array
    {
        return $this->counts ;
    }

    public function changedFields() : array
    {
        return $this->changed_fields ;
    }
}
