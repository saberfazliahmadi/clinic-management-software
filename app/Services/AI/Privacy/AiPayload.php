<?php
namespace App\Services\AI\Privacy;

/** What the client sends. Only a class that scrubs every text itself, or that holds nothing but codes, may implement it.
 The three exceptions are PhotoFile, which only goes to a service in the private network, and GuidelineFile and GuidelineIndex: a guideline is no text about a patient, and the form of the upload says that
 nothing is removed. Of its passages only those are sent for the search that a doctor of the clinic read and confirmed **/
interface AiPayload
{
    public function toArray() : array ;
}
