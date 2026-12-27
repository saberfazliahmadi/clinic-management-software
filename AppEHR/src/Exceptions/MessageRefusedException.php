<?php
namespace AppEHR\Exceptions;

use RuntimeException;

/** The provider answered that it does not send this message. The code is the number of the error in the documents of the provider.
 Never put the answer of the provider in the message, because it can contain the address of the patient **/
class MessageRefusedException extends RuntimeException
{
    public function __construct(int $code)
    {
        parent::__construct('The provider refused the message' , $code) ;
    }
}
