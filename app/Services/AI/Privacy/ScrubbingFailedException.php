<?php
namespace App\Services\AI\Privacy;

use RuntimeException;

/** Its message never holds the text **/
class ScrubbingFailedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The text could not be scrubbed') ;
    }
}
