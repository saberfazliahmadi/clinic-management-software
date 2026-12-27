<?php
namespace App\Services\AI\Results;

/** Either a checked answer of the AI service, or one of these reasons why there is none. There is no third case and no exception **/
final class AiResult
{
    public const DISABLED          = 'disabled' ;
    public const MISCONFIGURED     = 'misconfigured' ;
    // The service failed a moment ago and is not asked again yet
    public const PAUSED            = 'paused' ;
    public const UNREACHABLE       = 'unreachable' ;
    // Something answered, but not our service
    public const NOT_AUTHENTICATED = 'not_authenticated' ;
    // The service does not accept the request, for example because the clocks differ
    public const REFUSED           = 'refused' ;
    // The service works, but it does as much as it can at the moment
    public const BUSY              = 'busy' ;
    public const FAILED            = 'failed' ;
    public const INVALID_ANSWER    = 'invalid_answer' ;
    // Nothing was sent, because of the texts themselves
    public const NO_MEDICATION     = 'no_medication' ;
    public const TOO_LARGE         = 'too_large' ;
    public const EMPTY_FILE        = 'empty_file' ;
    // A photo is sent only inside of the private network
    public const NOT_PRIVATE       = 'not_private' ;
    public const NOT_SCRUBBED      = 'not_scrubbed' ;
    public const NO_PASSAGES       = 'no_passages' ;
    // The service lost the passages again, right after it got them
    public const INDEX_MISSING     = 'index_missing' ;
    // A passage is not the same as before the question
    public const CHANGED           = 'changed' ;

    private function __construct(private ?array $data , private ?string $reason)
    {
    }

    public static function available(array $data) : self
    {
        return new self($data , null) ;
    }

    public static function unavailable(string $reason) : self
    {
        return new self(null , $reason) ;
    }

    public function isAvailable() : bool
    {
        return $this->reason === null ;
    }

    public function data() : array
    {
        return $this->data ?? [] ;
    }

    public function reason() : ?string
    {
        return $this->reason ;
    }
}
