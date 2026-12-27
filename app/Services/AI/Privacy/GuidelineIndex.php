<?php
namespace App\Services\AI\Privacy;

use App\Models\GuidelineEntry;

/** The confirmed passages of one clinic, as the AI service keeps them in its memory for the search. Nothing is removed from them,
 because a doctor of the clinic read and confirmed every one. The hashes are made in the same way in retrieval/fingerprints.py **/
final class GuidelineIndex implements AiPayload
{
    // The same as in ai-service/contracts/guideline_ask_v1.json
    public const MAX_ENTRIES = 2000 ;
    public const MAX_LETTERS = 600000 ;

    /** @param array<int , array> $entries by their id **/
    private function __construct(private array $entries)
    {
    }

    /** @param array[] $rows with the id and the fields of hashOf() **/
    public static function of(array $rows) : self
    {
        $entries = [] ;
        foreach ($rows as $row)
        {
            $entries[$row['id']] = $row + [ 'sha256' => self::hashOf($row) ] ;
        }
        ksort($entries) ;
        return new self($entries) ;
    }

    public static function ofThisClinic() : self
    {
        $entries = GuidelineEntry::searchable()->where('clinic_id' , findAdminIdFromUsersTable())->with('guideline')->limit(self::MAX_ENTRIES + 1)->get() ;
        return self::of($entries->map(self::rowOf(...))->all()) ;
    }

    public static function rowOf(GuidelineEntry $entry) : array
    {
        return [
            'id'                   => $entry->id ,
            'text'                 => $entry->text() ,
            'section'              => $entry->section === '' ? null : $entry->section ,
            'title'                => $entry->guideline->title ,
            'year'                 => $entry->guideline->publication_year ,
            'language'             => $entry->guideline->language ,
            'kind'                 => $entry->kind ,
            'population'           => $entry->population ,
            'guideline_population' => $entry->guideline->population ,
            'trust_level'          => $entry->trust_level ,
        ] ;
    }

    /** Changes with everything that the search uses. The free texts are hashed first, so that a line break in them can not look like the next field **/
    public static function hashOf(array $row) : string
    {
        return hash('sha256' , implode("\n" , [
            'matabe-ai-guideline-entry-v1' ,
            hash('sha256' , $row['text']) ,
            $row['section'] === null ? '-' : hash('sha256' , $row['section']) ,
            hash('sha256' , $row['title']) ,
            $row['year'] , $row['language'] , $row['kind'] , $row['population'] , $row['guideline_population'] , $row['trust_level'] ,
        ])) ;
    }

    public function version() : string
    {
        $lines = array_map(static fn (array $entry) => $entry['id'].':'.$entry['sha256'] , $this->entries) ;
        return hash('sha256' , implode("\n" , [ 'matabe-ai-guideline-index-v1' , ...array_values($lines) ])) ;
    }

    public function has(mixed $id , mixed $sha256) : bool
    {
        return is_int($id) && isset($this->entries[$id]) && $this->entries[$id]['sha256'] === $sha256 ;
    }

    public function hasId(mixed $id) : bool
    {
        return is_int($id) && isset($this->entries[$id]) ;
    }

    /** @param int $id of a passage in this index **/
    public function row(int $id) : array
    {
        return $this->entries[$id] ;
    }

    public function count() : int
    {
        return count($this->entries) ;
    }

    public function isTooLarge() : bool
    {
        $letters = array_sum(array_map(static fn (array $entry) => mb_strlen($entry['text'].$entry['section'].$entry['title']) , $this->entries)) ;
        return $this->count() > self::MAX_ENTRIES || $letters > self::MAX_LETTERS ;
    }

    public function toArray() : array
    {
        return [ 'version' => $this->version() , 'entries' => array_values($this->entries) ] ;
    }
}
