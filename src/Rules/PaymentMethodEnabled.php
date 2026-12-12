<?php

namespace Ominity\Laravel\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use Ominity\Api\Channel\ChannelClient;
use Ominity\Api\Client\ApiException;
use Ominity\Api\Client\Resource;

/**
 * The value is the id (or `method`, e.g. `ideal`) of one of the channel's enabled payment methods
 * (`commerce/payment-methods`).
 */
class PaymentMethodEnabled implements ValidationRule
{
    public function __construct(protected ChannelClient $ominity) {}

    /**
     * Run the validation rule.
     *
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->find($value) === null) {
            $fail('The :attribute must be a an enabled payment method.');
        }
    }

    protected function find(mixed $value): ?Resource
    {
        if (! is_scalar($value) || (string) $value === '') {
            return null;
        }

        try {
            foreach ($this->ominity->commerce->paymentMethods->list(['limit' => 100]) as $method) {
                if ((string) $method->id() === (string) $value || $method->get('method') === $value) {
                    return $method;
                }
            }
        } catch (ApiException) {
        }

        return null;
    }
}
