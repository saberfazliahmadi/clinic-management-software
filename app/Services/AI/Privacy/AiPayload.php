<?php
namespace App\Services\AI\Privacy;

/** What the client sends. Only a class that scrubs every text itself, or that holds nothing but codes, may implement it.
 The one exception is GuidelineFile: a guideline is no text about a patient, and the form of the upload says that nothing is removed **/
interface AiPayload
{
    public function toArray() : array ;
}
