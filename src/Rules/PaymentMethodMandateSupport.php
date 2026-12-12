<?php

namespace Ominity\Laravel\Rules;

use Closure;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The value is one of the channel's enabled payment methods that can create a mandate (`features.mandate`).
 */
class PaymentMethodMandateSupport extends PaymentMethodEnabled
{
    /**
     * Run the validation rule.
     *
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $method = $this->find($value);

        if ($method === null || empty($method->get('features.mandate'))) {
            $fail('The :attribute must be a a payment method that supports mandates.');
        }
    }
}
