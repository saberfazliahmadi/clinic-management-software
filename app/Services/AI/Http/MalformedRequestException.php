<?php
namespace App\Services\AI\Http;

use InvalidArgumentException;

/** Its message never holds the value **/
class MalformedRequestException extends InvalidArgumentException
{
}
