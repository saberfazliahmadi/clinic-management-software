<?php
namespace App\Services\AI\Privacy;

/** A question to the guidelines of the clinic. It belongs to no patient, so only the patterns such as phone numbers are removed.
 A name can not be found here: the page asks the staff not to type one **/
final class GuidelineQuestion implements AiPayload
{
    // The service takes 500, because a placeholder can be longer than what it replaces
    public const MAX_LETTERS = 300 ;

    private function __construct(private string $text , private int $removed , private string $version)
    {
    }

    /** @param string $version of the passages that the clinic has now **/
    public static function of(#[\SensitiveParameter] string $question , string $version) : self
    {
        $scrubbed = (new PhiScrubber(new PatientIdentifiers()))->scrub($question) ;
        return new self($scrubbed['text'] , array_sum($scrubbed['counts']) , $version) ;
    }

    /** What the service gets **/
    public function text() : string
    {
        return $this->text ;
    }

    public function removedParts() : int
    {
        return $this->removed ;
    }

    public function toArray() : array
    {
        return [ 'question' => $this->text , 'version' => $this->version ] ;
    }
}
