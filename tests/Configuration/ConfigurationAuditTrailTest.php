<?php

namespace Comfino\Tests\Configuration;

use Comfino\Api\SignatureFailureCounter;
use Comfino\Configuration\ConfigurationAuditTrail;
use Comfino\Tests\TestState;

/**
 * S15 audit trail of remote configuration writes and S16 failed-signature counter (non-autoloaded options).
 */
class ConfigurationAuditTrailTest extends \PHPUnit_Framework_TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        TestState::reset();
    }

    public function tearDown(): void
    {
        TestState::reset();

        parent::tearDown();
    }

    public function testRecordsChangedOptionsOnly(): void
    {
        $changes = ConfigurationAuditTrail::record(
            ['COMFINO_DEBUG' => false, 'COMFINO_API_TIMEOUT' => 3, 'COMFINO_STATUS_MAP' => ['ACCEPTED' => 'completed']],
            ['COMFINO_DEBUG' => true, 'COMFINO_API_TIMEOUT' => 3, 'COMFINO_STATUS_MAP' => ['ACCEPTED' => 'processing']]
        );

        $this->assertSame(
            [
                'COMFINO_DEBUG' => ['old' => 'false', 'new' => 'true'],
                'COMFINO_STATUS_MAP' => ['old' => '{"ACCEPTED":"completed"}', 'new' => '{"ACCEPTED":"processing"}'],
            ],
            $changes
        );

        $entries = ConfigurationAuditTrail::getEntries();

        $this->assertCount(1, $entries);
        $this->assertSame($changes, $entries[0]['changes']);
        $this->assertRegExp('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $entries[0]['time']);
    }

    public function testUnchangedWriteIsNotRecorded(): void
    {
        $this->assertSame([], ConfigurationAuditTrail::record(['COMFINO_DEBUG' => true], ['COMFINO_DEBUG' => true]));
        $this->assertSame([], ConfigurationAuditTrail::getEntries());
    }

    public function testKeepsLastFiftyEntries(): void
    {
        for ($i = 1; $i <= ConfigurationAuditTrail::MAX_ENTRIES + 5; $i++) {
            ConfigurationAuditTrail::record(['COMFINO_API_TIMEOUT' => $i - 1], ['COMFINO_API_TIMEOUT' => $i]);
        }

        $entries = ConfigurationAuditTrail::getEntries();

        $this->assertCount(ConfigurationAuditTrail::MAX_ENTRIES, $entries);
        $this->assertSame('6', $entries[0]['changes']['COMFINO_API_TIMEOUT']['new']);
        $this->assertSame(
            '55',
            $entries[ConfigurationAuditTrail::MAX_ENTRIES - 1]['changes']['COMFINO_API_TIMEOUT']['new']
        );
    }

    public function testSignatureFailuresAreCountedPerEndpoint(): void
    {
        $this->assertSame(0, SignatureFailureCounter::getState()['count']);

        SignatureFailureCounter::increment('configuration');
        SignatureFailureCounter::increment('transactionStatus');
        SignatureFailureCounter::increment('configuration');

        $state = SignatureFailureCounter::getState();

        $this->assertSame(3, $state['count']);
        $this->assertSame('configuration', $state['last_endpoint']);
        $this->assertSame(['configuration' => 2, 'transactionStatus' => 1], $state['endpoints']);
        $this->assertNotNull($state['last_at']);

        SignatureFailureCounter::clear();

        $this->assertSame(0, SignatureFailureCounter::getState()['count']);
    }
}
