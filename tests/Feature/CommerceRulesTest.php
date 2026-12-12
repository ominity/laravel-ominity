<?php

namespace Ominity\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Ominity\Laravel\Facades\Ominity;
use Ominity\Laravel\Tests\TestCase;

class CommerceRulesTest extends TestCase
{
    public function test_vat_numbers_are_checked_on_the_api(): void
    {
        Http::fake([
            self::API.'/commerce/vat-numbers/BE0123456749' => self::hal(['resource' => 'vat_validation', 'vatNumber' => 'BE0123456749', 'isValid' => true]),
            self::API.'/commerce/vat-numbers/BE0999999999' => self::hal(['resource' => 'vat_validation', 'vatNumber' => 'BE0999999999', 'isValid' => false]),
        ]);

        $this->assertTrue(Ominity::vatValidator()->validate('be0123456749'));
        $this->assertFalse(Ominity::vatValidator()->validate('BE0999999999'));
        $this->assertFalse(Ominity::vatValidator()->validate('BE12'));

        Http::assertSentCount(2);
    }

    public function test_payment_method_rules_read_the_channel_payment_methods(): void
    {
        Http::fake([self::API.'/commerce/payment-methods*' => self::hal(['count' => 2, '_embedded' => ['payment_methods' => [
            ['id' => 3, 'method' => 'ideal', 'features' => []],
            ['id' => 4, 'method' => 'creditcard', 'features' => ['mandate' => ['type' => 'creditcard']]],
        ]]])]);

        $validator = validator(
            ['a' => 3, 'b' => 9, 'c' => 4, 'd' => 3],
            ['a' => 'paymentmethod_enabled', 'b' => 'paymentmethod_enabled', 'c' => 'paymentmethod_mandate_support', 'd' => 'paymentmethod_mandate_support'],
        );

        $this->assertSame(['b', 'd'], array_keys($validator->errors()->toArray()));
    }
}
