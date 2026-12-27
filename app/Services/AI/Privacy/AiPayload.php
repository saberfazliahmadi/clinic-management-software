<?php
namespace App\Services\AI\Privacy;

/** What the client sends. Only a class that scrubs every text itself, or that holds nothing but codes, may implement it **/
interface AiPayload
{
    public function toArray() : array ;
}
