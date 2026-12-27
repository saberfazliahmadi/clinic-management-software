<?php
namespace AppEHR\Exceptions;

use RuntimeException;

/** The answer is not in the format of the provider, for example an error page. The code is the HTTP status **/
class UnknownAnswerException extends RuntimeException
{
    public function __construct(int $code)
    {
        parent::__construct('The provider did not answer as expected' , $code) ;
    }
}
