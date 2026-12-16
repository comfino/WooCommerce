<?php

namespace Comfino\Tests\Configuration;

use Comfino\Configuration\PaymentTextRebrand;

/**
 * Only the untouched old defaults are rebranded, whitespace around them is ignored, merchant texts are kept.
 */
class PaymentTextRebrandTest extends \PHPUnit_Framework_TestCase
{
    /**
     * @dataProvider oldDefaults
     */
    public function testOldDefaultsAreRecognizedTrimmed(string $text): void
    {
        $this->assertTrue(PaymentTextRebrand::isOldDefault($text));
        $this->assertTrue(PaymentTextRebrand::isOldDefault("  $text\n"));
    }

    public function oldDefaults(): array
    {
        return array_map(static function (string $text): array {
            return [$text];
        }, PaymentTextRebrand::OLD_DEFAULT_TEXTS);
    }

    /**
     * @dataProvider keptValues
     *
     * @param mixed $text
     */
    public function testOtherValuesAreKept($text): void
    {
        $this->assertFalse(PaymentTextRebrand::isOldDefault($text));
    }

    public function keptValues(): array
    {
        return [['ComfinoPay'], ['Pay in installments'], ['comfino'], ['Comfino rates'], [''], [null], [false], [['Comfino']]];
    }
}
