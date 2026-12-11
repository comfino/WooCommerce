<?php

namespace Comfino\Tests\View;

use Comfino\View\ApiKeyField;

/**
 * Masked API key fields (S19, cross-platform spec K1-K9): the stored key is never written into the page, an empty field
 * keeps it, only the test key can be removed and only with its checkbox.
 */
class ApiKeyFieldTest extends \PHPUnit_Framework_TestCase
{
    private const STORED_KEY = 'STORED_KEY_1234567890abcd';

    public function testHintShowsLastFourCharacters(): void
    {
        $this->assertSame('abcd', ApiKeyField::getHint(self::STORED_KEY));
        $this->assertSame('', ApiKeyField::getHint(''));
        $this->assertSame('', ApiKeyField::getHint(null));
        $this->assertSame('', ApiKeyField::getHint('abcd'));
    }

    public function testEmptySubmissionKeepsStoredKey(): void
    {
        $this->assertSame(
            ['action' => ApiKeyField::ACTION_KEEP, 'value' => self::STORED_KEY, 'valid' => true],
            ApiKeyField::resolve('  ', self::STORED_KEY, false, true)
        );
    }

    public function testNewKeyReplacesStoredKey(): void
    {
        $this->assertSame(
            ['action' => ApiKeyField::ACTION_SET, 'value' => 'NEW_KEY', 'valid' => true],
            ApiKeyField::resolve(' NEW_KEY ', self::STORED_KEY, true, false)
        );
    }

    public function testRequiredKeyCannotBeRemoved(): void
    {
        $result = ApiKeyField::resolve('', self::STORED_KEY, true, true);

        $this->assertSame(ApiKeyField::ACTION_KEEP, $result['action']);
        $this->assertSame(self::STORED_KEY, $result['value']);
    }

    public function testRequiredKeyIsMissingWithoutStoredOrNewKey(): void
    {
        $this->assertFalse(ApiKeyField::resolve('', '', false, true)['valid']);
        $this->assertTrue(ApiKeyField::resolve('', '', false, false)['valid']);
    }

    public function testTestKeyIsRemovedOnlyWithCheckbox(): void
    {
        $this->assertSame(
            ['action' => ApiKeyField::ACTION_CLEAR, 'value' => '', 'valid' => true],
            ApiKeyField::resolve('', self::STORED_KEY, true, false)
        );
        $this->assertSame(ApiKeyField::ACTION_KEEP, ApiKeyField::resolve('', self::STORED_KEY, false, false)['action']);
    }

    public function testStoredKeyIsNeverRendered(): void
    {
        $html = ApiKeyField::render('woocommerce_comfino_production_key', self::STORED_KEY, ['title' => 'Key']);

        $this->assertNotContains(self::STORED_KEY, $html);
        $this->assertNotContains('1234567890', $html);
        $this->assertContains('type="password"', $html);
        $this->assertContains('value=""', $html);
        $this->assertContains('autocomplete="new-password"', $html);
        $this->assertContains('spellcheck="false"', $html);
        $this->assertContains('abcd', $html);
        $this->assertNotContains('type="checkbox"', $html, 'The production key has no remove checkbox.');
    }

    public function testRemoveCheckboxOnlyForStoredRemovableKey(): void
    {
        $fieldKey = 'woocommerce_comfino_sandbox_key';

        $html = ApiKeyField::render($fieldKey, self::STORED_KEY, ['title' => 'Test key', 'removable' => true]);

        $this->assertContains('name="' . ApiKeyField::getRemoveFieldName('sandbox_key') . '"', $html);
        $this->assertSame($fieldKey . ApiKeyField::REMOVE_SUFFIX, ApiKeyField::getRemoveFieldName('sandbox_key'));

        $this->assertNotContains(
            'type="checkbox"',
            ApiKeyField::render($fieldKey, '', ['title' => 'Test key', 'removable' => true]),
            'Nothing to remove without a stored key.'
        );
    }
}
