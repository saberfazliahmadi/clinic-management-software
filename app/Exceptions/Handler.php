<?php

namespace App\Exceptions;

use App\LogTypes\LogTypes;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of the exception types that are not reported.
     *
     * @var string[]
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var string[]
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
        // A question to the guidelines can hold the name of a patient, although the page asks not to type it
        'question',
    ];

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        // The default report of Laravel logs the message and the trace of the exception, which can contain patient data
        $this->reportable(function (Throwable $e) {
            LogTypes::runExceptionLog($e);

            return false;
        });
    }
}
