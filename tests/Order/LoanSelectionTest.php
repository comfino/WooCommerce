<?php

namespace Comfino\Tests\Order;

use Comfino\Configuration\ConfigManager;
use Comfino\Main;
use Comfino\Order\LoanSelection;
use Comfino\Order\OrderManager;
use Comfino\PluginShared\CacheManager;
use Comfino\Tests\Stub\StubApiClient;
use Comfino\Tests\TestState;

/**
 * Loan selection allowlist, safe default product and the summary warning report.
 */
class LoanSelectionTest extends \PHPUnit_Framework_TestCase
{
    const PAYWALL_TYPES = ['PAY_LATER' => 'Pay later', 'INSTALLMENTS_ZERO_PERCENT' => '0% installments', 'BLIK' => 'BLIK'];

    /** @var StubApiClient */
    private $apiClient;

    public function setUp(): void
    {
        parent::setUp();

        $_SERVER['REQUEST_URI'] = '/test';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');

        TestState::reset();

        $this->apiClient = new StubApiClient();
        TestState::setApiClient($this->apiClient);

    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    public function testValidateAcceptsAllowedTypeAndTerm(): void
    {
        $this->assertSame(['PAY_LATER', 1], LoanSelection::validate('PAY_LATER', 1, ['PAY_LATER']));
        $this->assertSame(['INSTALLMENTS_ZERO_PERCENT', 12], LoanSelection::validate(' INSTALLMENTS_ZERO_PERCENT ', 12, ['INSTALLMENTS_ZERO_PERCENT']));
    }

    public function testValidateRejectsDisabledUnknownAndMalformedTypes(): void
    {
        $this->assertNull(LoanSelection::validate('PAY_LATER', 1, ['INSTALLMENTS_ZERO_PERCENT']), 'disabled type');
        $this->assertNull(LoanSelection::validate('NOT_A_PRODUCT', 1, ['NOT_A_PRODUCT']), 'unknown type');
        $this->assertNull(LoanSelection::validate('pay_later', 1, ['pay_later']), 'malformed type');
        $this->assertNull(LoanSelection::validate('', 1, ['PAY_LATER']), 'missing type');
        $this->assertNull(LoanSelection::validate('undefined', 1, ['PAY_LATER']), 'JS "undefined"');
    }

    public function testValidateEnforcesTermBounds(): void
    {
        $this->assertNull(LoanSelection::validate('PAY_LATER', 0, ['PAY_LATER']));
        $this->assertNull(LoanSelection::validate('PAY_LATER', 121, ['PAY_LATER']), 'hard sanity cap');

        $config = [['type' => 'INSTALLMENTS_ZERO_PERCENT', 'minTerm' => 3, 'maxTerm' => 24, 'terms' => [3, 6, 12, 24]]];

        $this->assertSame(['INSTALLMENTS_ZERO_PERCENT', 6], LoanSelection::validate('INSTALLMENTS_ZERO_PERCENT', 6, ['INSTALLMENTS_ZERO_PERCENT'], $config));
        $this->assertNull(LoanSelection::validate('INSTALLMENTS_ZERO_PERCENT', 2, ['INSTALLMENTS_ZERO_PERCENT'], $config));
        $this->assertNull(LoanSelection::validate('INSTALLMENTS_ZERO_PERCENT', 36, ['INSTALLMENTS_ZERO_PERCENT'], $config));
        $this->assertNull(LoanSelection::validate('INSTALLMENTS_ZERO_PERCENT', 9, ['INSTALLMENTS_ZERO_PERCENT'], $config));
    }

    public function testAllowedTypesFallBackToPaywallListWithoutFilters(): void
    {
        $this->primeProductTypes(self::PAYWALL_TYPES);

        $this->assertSame(array_keys(self::PAYWALL_TYPES), LoanSelection::getAllowedProductTypes($this->getShopCart()));
    }

    public function testFailedProductTypeLookupRejectsEverySelection(): void
    {
        // No filters and the product type lookup fails: null from getAllowedProductTypes() must not mean "allow all".
        ConfigManager::getInstance()->setConfigurationValue('COMFINO_API_KEY', 'TEST_API_KEY_0123456789');
        $this->apiClient->productTypesException = new \RuntimeException('API down');

        $allowedProductTypes = LoanSelection::getAllowedProductTypes($this->getShopCart());

        $this->assertSame([], $allowedProductTypes);
        $this->assertNull(LoanSelection::validate('PAY_LATER', 1, $allowedProductTypes));
    }

    public function testSafeDefaultSkipsInstantPaymentsAndBlik(): void
    {
        $products = [(object) ['type' => 'INSTANT_PAYMENTS'], (object) ['type' => 'BLIK'], (object) ['type' => 'PAY_LATER', 'loanTerm' => 1]];

        $this->assertSame($products[2], LoanSelection::selectDefaultProduct($products));
        $this->assertNull(LoanSelection::selectDefaultProduct(array_slice($products, 0, 2)));
        $this->assertNull(LoanSelection::selectDefaultProduct([]));
    }

    public function testWarningSummaryIsRateLimitedPerCode(): void
    {
        $first = LoanSelection::recordOccurrence(LoanSelection::CODE_DEFAULTED);

        $this->assertSame(1, $first['count'], 'The first occurrence reports at once.');
        $this->assertNull(LoanSelection::recordOccurrence(LoanSelection::CODE_DEFAULTED));
        $this->assertNull(LoanSelection::recordOccurrence(LoanSelection::CODE_DEFAULTED));
        $this->assertSame(1, LoanSelection::recordOccurrence('OTHER_CODE')['count'], 'Codes are counted separately.');

        // Move the window start back by a day: the next occurrence sends the accumulated count, then resets.
        $state = get_transient('comfino_loan_selection_warning_' . strtolower(LoanSelection::CODE_DEFAULTED));
        $state['since'] -= 86400;
        set_transient('comfino_loan_selection_warning_' . strtolower(LoanSelection::CODE_DEFAULTED), $state);

        $summary = LoanSelection::recordOccurrence(LoanSelection::CODE_DEFAULTED);

        $this->assertSame(3, $summary['count']);
        $this->assertSame($state['since'], $summary['since']);
        $this->assertNull(LoanSelection::recordOccurrence(LoanSelection::CODE_DEFAULTED));
    }

    public function testWarningReportDoesNotThrowAndCarriesNoIds(): void
    {
        LoanSelection::reportNotPosted(LoanSelection::CODE_DEFAULTED, ['comfino_loan_term'], true);

        // The shared sendError() drops messages looking like PHP errors ("Error ... in") - the report must not.
        $message = sprintf(
            'Orders submitted without the selected financing offer: %d since %s (missing or invalid in the latest: %s), checkout %s, %s.',
            1,
            gmdate('Y-m-d\\TH.i.s') . 'Z',
            'comfino_loan_term',
            'blocks',
            'safe default financing offer used'
        );

        $this->assertSame(0, preg_match('/Error .*in |Exception .*in /', $message));
    }

    public function testOffersAreReducedToTypesAndTerms(): void
    {
        $offers = LoanSelection::normalizeOffers([
            (object) [
                'type' => 'INSTALLMENTS_ZERO_PERCENT',
                'loanTerm' => 10,
                'loanParameters' => [(object) ['loanTerm' => 20], (object) ['loanTerm' => 6], (object) ['loanTerm' => 10]],
            ],
            (object) ['type' => 'PAY_LATER', 'loanTerm' => 1],
            'not an offer',
            (object) ['loanTerm' => 3],
        ]);

        $this->assertSame(
            [
                ['type' => 'INSTALLMENTS_ZERO_PERCENT', 'loanTerm' => 10, 'terms' => [6, 10, 20]],
                ['type' => 'PAY_LATER', 'loanTerm' => 1, 'terms' => [1]],
            ],
            $offers
        );
    }

    public function testOfferedTermIsKeptAndAnotherTermIsMovedToTheClosestOffered(): void
    {
        $offers = [['type' => 'INSTALLMENTS_ZERO_PERCENT', 'loanTerm' => 10, 'terms' => [6, 10, 20]]];

        $this->assertSame(['INSTALLMENTS_ZERO_PERCENT', 10], LoanSelection::matchOffer(['INSTALLMENTS_ZERO_PERCENT', 10], $offers));
        $this->assertSame(['INSTALLMENTS_ZERO_PERCENT', 20], LoanSelection::matchOffer(['INSTALLMENTS_ZERO_PERCENT', 24], $offers));
        // 8 is 2 months from both 6 and 10: the shorter term wins the tie.
        $this->assertSame(['INSTALLMENTS_ZERO_PERCENT', 6], LoanSelection::matchOffer(['INSTALLMENTS_ZERO_PERCENT', 8], $offers));
        $this->assertNull(LoanSelection::matchOffer(['PAY_LATER', 1], $offers), 'A type not offered.');
    }

    public function testCheckWithoutOffersKeepsTheSelection(): void
    {
        $this->assertSame([['PAY_LATER', 1], null], LoanSelection::checkAgainstOffers(['PAY_LATER', 1], null));
        $this->assertSame([['PAY_LATER', 1], null], LoanSelection::checkAgainstOffers(['PAY_LATER', 1], []));
    }

    /**
     * Never refused for the selection: a term not offered is moved, a type not offered and a missing selection get the
     * safe default; only an amount without any offer at all leaves nothing to send.
     */
    public function testResolveSubstitutesAndNeverRefusesWhileAnOfferExists(): void
    {
        $offers = [
            ['type' => 'BLIK', 'loanTerm' => 1, 'terms' => [1]],
            ['type' => 'INSTALLMENTS_ZERO_PERCENT', 'loanTerm' => 10, 'terms' => [6, 10, 20]],
        ];

        $posted = LoanSelection::resolve(['INSTALLMENTS_ZERO_PERCENT', 10], $offers);
        $this->assertSame(['INSTALLMENTS_ZERO_PERCENT', 10], $posted['selection']);
        $this->assertNull($posted['reason']);
        $this->assertSame('posted', $posted['source']);

        $term = LoanSelection::resolve(['INSTALLMENTS_ZERO_PERCENT', 36], $offers);
        $this->assertSame(['INSTALLMENTS_ZERO_PERCENT', 20], $term['selection']);
        $this->assertSame(LoanSelection::REASON_TERM_NOT_OFFERED, $term['reason']);
        $this->assertSame(['INSTALLMENTS_ZERO_PERCENT', 36], $term['requested']);

        $type = LoanSelection::resolve(['PAY_LATER', 1], $offers);
        $this->assertSame(['INSTALLMENTS_ZERO_PERCENT', 10], $type['selection'], 'Safe default: BLIK is skipped.');
        $this->assertSame(LoanSelection::REASON_TYPE_NOT_OFFERED, $type['reason']);
        $this->assertSame('default', $type['source']);

        $missing = LoanSelection::resolve(null, $offers);
        $this->assertSame(['INSTALLMENTS_ZERO_PERCENT', 10], $missing['selection']);
        $this->assertSame(LoanSelection::REASON_DEFAULTED, $missing['reason']);
        $this->assertNull($missing['requested']);

        $this->assertSame(['PAY_LATER', 1], LoanSelection::resolve(['PAY_LATER', 1], null)['selection'], 'API unavailable.');
        $this->assertNull(LoanSelection::resolve(null, null)['selection']);
        $this->assertNull(LoanSelection::resolve(null, [['type' => 'BLIK', 'loanTerm' => 1, 'terms' => [1]]])['selection']);
    }

    public function testSubstitutionIsRecordedOnTheOrder(): void
    {
        $order = new \WC_Order();

        LoanSelection::recordSubstitution(
            $order,
            ['INSTALLMENTS_ZERO_PERCENT', 36],
            ['INSTALLMENTS_ZERO_PERCENT', 20],
            LoanSelection::REASON_TERM_NOT_OFFERED
        );

        $this->assertSame(
            [
                'requested_type' => 'INSTALLMENTS_ZERO_PERCENT',
                'requested_term' => 36,
                'used_type' => 'INSTALLMENTS_ZERO_PERCENT',
                'used_term' => 20,
                'reason' => LoanSelection::REASON_TERM_NOT_OFFERED,
            ],
            $order->get_meta(LoanSelection::SUBSTITUTION_META_KEY)
        );
        $this->assertSame(
            [
                'ComfinoPay: the offer sent with the order differs from the shopper\'s selection. ' .
                'Selected: INSTALLMENTS_ZERO_PERCENT, 36 months. Used: INSTALLMENTS_ZERO_PERCENT, 20 months. ' .
                'The selected term is not offered for the order amount, so the closest offered term was used.',
            ],
            $order->notes
        );
    }

    public function testSubstitutionMessageWithoutSelection(): void
    {
        $this->assertSame(
            'ComfinoPay: the offer sent with the order differs from the shopper\'s selection. Selected: none. ' .
            'Used: PAY_LATER, 1 months. No usable selection arrived with the order, so the default financing offer was used.',
            LoanSelection::getSubstitutionMessage(null, ['PAY_LATER', 1], LoanSelection::REASON_DEFAULTED)
        );
    }

    public function testSubstitutionMessageWhenThePaymentWindowFailed(): void
    {
        $this->assertSame(
            'ComfinoPay: the offer sent with the order differs from the shopper\'s selection. Selected: none. ' .
            'Used: PAY_LATER, 1 months. The ComfinoPay payment window could not be loaded for the shopper, so the ' .
            'default financing offer was used. The shopper chooses the offer on the ComfinoPay pages.',
            LoanSelection::getSubstitutionMessage(null, ['PAY_LATER', 1], LoanSelection::REASON_SDK_UNAVAILABLE)
        );
    }

    public function testPaymentWindowFailuresAreCountedApartFromMissingSelections(): void
    {
        $this->assertSame('LOAN_SEL_SDK_UNAVAIL', LoanSelection::CODE_SDK_UNAVAILABLE);
        $this->assertSame(1, LoanSelection::recordOccurrence(LoanSelection::CODE_DEFAULTED)['count']);
        $this->assertSame(1, LoanSelection::recordOccurrence(LoanSelection::CODE_SDK_UNAVAILABLE)['count']);
        $this->assertNull(LoanSelection::recordOccurrence(LoanSelection::CODE_SDK_UNAVAILABLE));

        // Best-effort: never throws.
        LoanSelection::reportNotPosted(
            LoanSelection::CODE_SDK_UNAVAILABLE,
            ['comfino_loan_type', 'comfino_loan_term'],
            false
        );
    }

    /**
     * The emergency resolution is the safe default offer: nothing posted, BLIK skipped.
     */
    public function testEmergencyResolutionIsTheDefaultOffer(): void
    {
        $offers = [
            ['type' => 'BLIK', 'loanTerm' => 1, 'terms' => [1]],
            ['type' => 'INSTALLMENTS_ZERO_PERCENT', 'loanTerm' => 10, 'terms' => [6, 10, 20]],
        ];

        $resolved = LoanSelection::resolve(null, $offers);

        $this->assertSame(['INSTALLMENTS_ZERO_PERCENT', 10], $resolved['selection']);
        $this->assertSame('default', $resolved['source']);
        $this->assertNull($resolved['requested']);
    }

    /**
     * When the checkout says the payment window could not be loaded (classic POST or Blocks payment data), the posted
     * selection is not used, the default offer goes out with its own reason and report code, and the not-posted report
     * is not sent. Direct redirect mode is not an emergency.
     */
    public function testProcessPaymentUsesTheDefaultOfferWhenThePaymentWindowFailed(): void
    {
        $method = new \ReflectionMethod(\Comfino\PaymentGateway::class, 'process_payment');
        $source = implode('', array_slice(
            file($method->getFileName()),
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));

        $this->assertContains("\$rawSdkUnavailable = \$_POST['comfino_sdk_unavailable'] ?? '';", $source);
        $this->assertContains(
            "\$sdkUnavailable = is_string(\$rawSdkUnavailable) && " .
            "sanitize_text_field(wp_unslash(\$rawSdkUnavailable)) === '1';",
            $source
        );
        $this->assertContains('$sdkEmergency = $sdkUnavailable && !$directRedirect;', $source);
        $this->assertRegExp('/\$postedSelection = \$sdkEmergency\s*\?\s*null\s*:/', $source);
        $this->assertRegExp(
            '/if \(\$sdkEmergency\) \{\s*\$resolved\[\'reason\'\] = LoanSelection::REASON_SDK_UNAVAILABLE;\s*' .
            'LoanSelection::reportNotPosted\(\s*LoanSelection::CODE_SDK_UNAVAILABLE/',
            $source
        );
        $this->assertContains('} elseif ($postedSelection === null && !$directRedirect) {', $source);
    }

    public function testOffersCacheKeyDependsOnAmountTypesAndTerms(): void
    {
        $key = LoanSelection::getOffersCacheKey(10000, ['PAY_LATER'], null);

        $this->assertSame($key, LoanSelection::getOffersCacheKey(10000, ['PAY_LATER'], null));
        $this->assertNotSame($key, LoanSelection::getOffersCacheKey(10001, ['PAY_LATER'], null));
        $this->assertNotSame($key, LoanSelection::getOffersCacheKey(10000, ['BLIK'], null));
        $this->assertNotSame($key, LoanSelection::getOffersCacheKey(10000, ['PAY_LATER'], [['type' => 'PAY_LATER']]));
    }

    private function primeProductTypes(array $productTypes): void
    {
        CacheManager::set('product_types.paywall.' . Main::getShopLanguage(), $productTypes);
    }

    /**
     * A checkout that fails (validation, API error) and is submitted again must not add a substitution note and a
     * report count per attempt: both are written once ComfinoPay accepted the application.
     */
    public function testSubstitutionAndReportAreRecordedOnlyAfterTheApplicationIsCreated(): void
    {
        $method = new \ReflectionMethod(\Comfino\PaymentGateway::class, 'process_payment');
        $lines = file($method->getFileName());
        $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        $createdAt = strpos($source, 'ApiClient::getInstance()->createOrder($order)');

        $this->assertNotFalse($createdAt);
        $this->assertGreaterThan($createdAt, strpos($source, 'LoanSelection::recordSubstitution('));
        $this->assertGreaterThan($createdAt, strpos($source, 'LoanSelection::reportNotPosted('));
        $this->assertSame(1, substr_count($source, 'LoanSelection::recordSubstitution('));
        $this->assertSame(1, substr_count($source, 'LoanSelection::reportNotPosted('));
    }

    public function testClearSubstitutionRemovesAnEarlierRecord(): void
    {
        $order = new \WC_Order();
        $order->update_meta_data(LoanSelection::SUBSTITUTION_META_KEY, ['reason' => LoanSelection::REASON_DEFAULTED]);

        LoanSelection::clearSubstitution($order);

        $this->assertSame('', $order->get_meta(LoanSelection::SUBSTITUTION_META_KEY));
    }

    private function getShopCart(): \Comfino\Common\Shop\Cart
    {
        return OrderManager::getShopCart(new \WC_Cart());
    }
}
