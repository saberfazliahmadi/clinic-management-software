<?php
namespace App\Services\AI\Privacy;

use App\Services\AI\Tasks\UsagePhrases;
use JsonSerializable;

/** The texts for the medication check, cut into numbered parts: one for every drug and one for every sentence.
 Every field is scrubbed as a whole and then cut, because an address can go over two parts. A part that is not the same
 after the scrubbing is marked as redacted. The list of these parts stays here, so an answer that forgets one is noticed **/
final class ScrubbedParts implements AiPayload , JsonSerializable
{
    // The same limits as in ai-service/contracts/medication_v1.json
    public const MAX_PARTS       = 100 ;
    public const MAX_PRESCRIBED  = 40 ;
    public const MAX_TEXT_LENGTH = 2000 ;
    // The service refuses a request of more than 262144 bytes, without a signature
    public const MAX_BYTES       = 260000 ;

    // A comma between two digits belongs to a number
    private const BETWEEN_DRUGS     = '/[;؛\r\n]|(?<![0-9۰-۹٠-٩])[,،]|[,،](?![0-9۰-۹٠-٩])/u' ;
    private const BETWEEN_SENTENCES = '/[;؛!?؟\r\n]|\.(?![0-9۰-۹٠-٩])/u' ;

    /** @var array<int , array{kind: string , original: string , text: string , usage: ?string , redacted: bool}> **/
    private array $parts = [] ;
    private PhiScrubber $scrubber ;

    private function __construct(PatientIdentifiers $identifiers , private string $age)
    {
        $this->scrubber = new PhiScrubber($identifiers) ;
    }

    /** @param array<string , ?string> $texts the other texts of the patient by their kind **/
    public static function of(#[\SensitiveParameter] string $prescription , #[\SensitiveParameter] array $texts , PatientIdentifiers $identifiers , string $age) : self
    {
        $payload = new self($identifiers , $age) ;
        $payload->addPrescription($prescription) ;
        foreach ($texts as $kind => $text)
        {
            $sentences = self::split(self::BETWEEN_SENTENCES , (string) $text) ;
            $payload->add($kind , $sentences , $sentences , (string) $text , self::BETWEEN_SENTENCES) ;
        }
        return $payload ;
    }

    public function toArray() : array
    {
        $parts = [] ;
        foreach ($this->parts as $id => $part)
        {
            $parts[] = [ 'id' => $id , 'kind' => $part['kind'] , 'text' => $part['text'] , 'usage' => $part['usage'] , 'redacted' => $part['redacted'] ] ;
        }
        return [ 'parts' => $parts , 'age' => $this->age ] ;
    }

    /** With all personal data, only for the page of the clinic
     * @return array<int , string> **/
    public function originalTexts() : array
    {
        return array_map(static fn (array $part) => $part['original'] , $this->parts) ;
    }

    /** @return int[] **/
    public function redactedIds() : array
    {
        return array_keys(array_filter($this->parts , static fn (array $part) => $part['redacted'])) ;
    }

    public function hasMedication() : bool
    {
        return array_intersect([ 'prescribed' , 'medication_history' ] , array_column($this->parts , 'kind')) !== [] ;
    }

    public function isTooLarge() : bool
    {
        $texts = array_column($this->parts , 'text') ;
        return count($texts) > self::MAX_PARTS
            || count(array_keys(array_column($this->parts , 'kind') , 'prescribed' , true)) > self::MAX_PRESCRIBED
            || max([ 0 , ...array_map('mb_strlen' , $texts) ]) > self::MAX_TEXT_LENGTH
            || strlen(json_encode($this->toArray() , JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > self::MAX_BYTES ;
    }

    public function __debugInfo() : array
    {
        return [ 'parts' => count($this->parts) ] ;
    }

    public function jsonSerialize() : array
    {
        return $this->__debugInfo() ;
    }

    private function addPrescription(#[\SensitiveParameter] string $prescription) : void
    {
        $originals = self::split(self::BETWEEN_DRUGS , $prescription) ;
        $drugs     = $usages = [] ;
        foreach ($originals as $original)
        {
            [ $drugs[] , $usages[] ] = UsagePhrases::take($original) ;
        }
        // The space keeps the comma from looking like a part of a number
        $this->add('prescribed' , $originals , $drugs , implode(', ' , $drugs) , self::BETWEEN_DRUGS , $usages) ;
    }

    private function add(string $kind , array $originals , array $texts , string $whole_text , string $separators , array $usages = []) : void
    {
        $scrubbed = self::split($separators , $this->scrubber->scrub($whole_text)['text']) ;
        $expected = array_map([ TextNormalizer::class , 'normalize' ] , $texts) ;
        $count    = count($expected) ;
        if( count($scrubbed) === $count )
        {
            foreach ($scrubbed as $place => $text)
            {
                $this->parts[count($this->parts) + 1] = [ 'kind' => $kind , 'original' => $originals[$place] , 'text' => $text , 'usage' => $usages[$place] ?? null , 'redacted' => $text !== $expected[$place] ] ;
            }
            return ;
        }

        // Something that went over a separator was removed. The parts before and behind it are still the same, all others become one part
        $before = $behind = 0 ;
        $limit  = min($count , count($scrubbed)) ;
        while( $before < $limit && $expected[$before] === $scrubbed[$before] )
        {
            $before++ ;
        }
        while( $behind < $limit - $before && $expected[$count - 1 - $behind] === $scrubbed[count($scrubbed) - 1 - $behind] )
        {
            $behind++ ;
        }
        $same = fn (int $place) => [ 'kind' => $kind , 'original' => $originals[$place] , 'text' => $expected[$place] , 'usage' => $usages[$place] ?? null , 'redacted' => false ] ;
        $rows = [
            ...array_map($same , array_keys(array_slice($expected , 0 , $before))) ,
            [
                'kind'     => $kind ,
                'original' => implode(', ' , array_slice($originals , $before , $count - $before - $behind)) ,
                'text'     => implode(' ' , array_slice($scrubbed , $before , count($scrubbed) - $before - $behind)) ,
                'usage'    => null ,
                'redacted' => true ,
            ] ,
            ...array_map($same , $behind === 0 ? [] : range($count - $behind , $count - 1)) ,
        ] ;
        foreach ($rows as $row)
        {
            $this->parts[count($this->parts) + 1] = $row ;
        }
    }

    /** @return string[] **/
    private static function split(string $separators , #[\SensitiveParameter] string $text) : array
    {
        $parts = preg_split($separators , $text) ;
        if( $parts === false )
        {
            throw new ScrubbingFailedException() ;
        }
        return array_values(array_filter(array_map('trim' , $parts) , static fn (string $part) => $part !== '')) ;
    }
}
