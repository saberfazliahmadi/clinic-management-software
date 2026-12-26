<?php
namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;

/**
 * The services of the clinic as "Service Name: Price", separated by commas.
 */
class CheckValidityOfFinancialManagement implements Rule
{
    /** @var string[] */
    private $wrong_services = [] ;

    public function passes($attribute, $value)
    {
        $this->wrong_services = array_filter(explode(',', $value), function ($service) { return ! $this->isValidService($service) ; });

        return $this->wrong_services === [] ;
    }

    public function message()
    {
        return "The services and prices were not saved.\n"
        ."Write every service like \"Visit: 5000\": a name with letters, a colon and the price.\n"
        ."The price must be a whole number, without a currency, a sign or a decimal point.\n"
        ."Please correct:\n"
        .implode("\n", array_map('trim', $this->wrong_services)) ;
    }

    private function isValidService(string $service) : bool
    {
        // The pages read the price after the first colon
        [$name, $price] = explode(':', $service, 2) + [1 => ''] ;

        // The name needs a letter of any language, so that a price before its name is not accepted.
        // The price has to pass the "integer|min:0" rule of the payments, which uses the same filter.
        // That filter also accepts "+5000" and "-0", but a price has no sign
        return preg_match('/\pL/u', $name)
            && filter_var($price, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) !== false
            && ! preg_match('/[+-]/', $price) ;
    }
}
