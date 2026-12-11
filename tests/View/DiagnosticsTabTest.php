<?php

namespace Comfino\Tests\View;

use Comfino\Api\SignatureFailureCounter;
use Comfino\Configuration\ConfigurationAuditTrail;
use Comfino\Main;
use Comfino\Order\LoanSelection;
use Comfino\PaymentGateway;
use Comfino\Queue\QueueBootstrap;
use Comfino\Queue\QueueDiagnostics;
use Comfino\Tests\Stub\InMemoryQueueStorage;
use Comfino\Tests\TestState;

/**
 * The state section of the Plugin diagnostics tab: connection and queue, plugin files, release check, rejected signed
 * requests, defaulted financing offers and the remote configuration audit trail, all escaped.
 */
class DiagnosticsTabTest extends \PHPUnit_Framework_TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        TestState::reset();

        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=wc-settings&tab=checkout&section=comfino';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_HOST'] = 'comfino-wc-store.test';

        Main::setPluginDirectory(__DIR__ . '/../..');
        Main::setPluginFile(__DIR__ . '/../../comfino-payment-gateway.php');
        QueueBootstrap::setStorage(new InMemoryQueueStorage());
    }

    public function tearDown(): void
    {
        QueueBootstrap::setStorage(null);
        TestState::reset();

        parent::tearDown();
    }

    public function testViewVariablesCollectTheDiagnosticsState(): void
    {
        ConfigurationAuditTrail::record(['COMFINO_DEBUG' => false], ['COMFINO_DEBUG' => true]);
        ConfigurationAuditTrail::record(['COMFINO_API_TIMEOUT' => 3], ['COMFINO_API_TIMEOUT' => 5]);
        SignatureFailureCounter::increment('configuration');
        LoanSelection::recordOccurrence(LoanSelection::CODE_DEFAULTED);
        LoanSelection::recordOccurrence(LoanSelection::CODE_DEFAULTED);

        $variables = PaymentGateway::getDiagnosticsStateVariables();

        $this->assertSame(
            [
                'consistent' => true,
                'release_version' => Main::RELEASE_VERSION,
                'gateway_version' => PaymentGateway::VERSION,
            ],
            $variables['release_files']
        );
        // Newest first.
        $this->assertSame(['COMFINO_API_TIMEOUT'], array_keys($variables['config_audit_entries'][0]['changes']));
        $this->assertSame(['COMFINO_DEBUG'], array_keys($variables['config_audit_entries'][1]['changes']));
        $this->assertSame(1, $variables['signature_failures']['count']);
        // The first occurrence is reported at once, the counter then restarts.
        $this->assertCount(1, $variables['loan_selection_defaults']);
        $this->assertSame(LoanSelection::CODE_DEFAULTED, $variables['loan_selection_defaults'][0]['code']);
        $this->assertSame(1, $variables['loan_selection_defaults'][0]['count']);
        $this->assertArrayHasKey('queue_diagnostics', $variables);
        $this->assertArrayHasKey('queue_drain_url', $variables);
    }

    public function testRendersEveryBlockEscaped(): void
    {
        $html = $this->render([
            'queue_diagnostics' => [
                'queue_enabled' => true,
                'table_ready' => true,
                'pending_cancellations' => 2,
                'pending_reports' => 4,
                'next_scheduled_drain' => '2026-12-09 10:05:00',
                'last_success' => '2026-12-09 10:00:00',
                'last_failure' => '2026-12-09 09:58:00',
                'consecutive_failures' => 3,
                'circuit_open' => true,
                'last_drain' => [
                    'at' => '2026-12-09 10:00:00',
                    'processed' => 7,
                    'requeued' => 1,
                    'dead_lettered' => 0,
                    'not_due' => 2,
                    'remaining' => 3,
                ],
                'pause_reason' => QueueDiagnostics::PAUSE_CREDENTIALS,
            ],
            'queue_drain_url' => 'https://comfino-wc-store.test/wp-json/comfino/processqueue',
            'release_files' => ['consistent' => false, 'release_version' => '4.5.0', 'gateway_version' => '4.4.2'],
            'release_check' => [
                'enabled' => true,
                'last_check_at' => 1796800000,
                'last_success_at' => 1796800000,
                'next_check_at' => 1796880000,
                'failures' => 1,
                'pending' => false,
                'transients_persist' => false,
            ],
            'config_audit_entries' => [
                [
                    'time' => '2026-12-09T10:00:00Z',
                    'changes' => [
                        'COMFINO_WIDGET_CODE' => ['old' => '<b>old</b>', 'new' => '<script>alert(1)</script>'],
                    ],
                ],
            ],
            'signature_failures' => [
                'count' => 5,
                'last_at' => '2026-12-09T09:00:00Z',
                'last_endpoint' => 'configuration',
                'endpoints' => ['configuration' => 4, 'transactionStatus' => 1],
            ],
            'loan_selection_defaults' => [
                ['code' => LoanSelection::CODE_SDK_UNAVAILABLE, 'count' => 6, 'since' => 1796800000],
            ],
        ]);

        foreach ([
            'comfino-diagnostics-connection',
            'comfino-diagnostics-files',
            'comfino-diagnostics-release-check',
            'comfino-diagnostics-signature-failures',
            'comfino-diagnostics-loan-selection',
            'comfino-diagnostics-audit-trail',
        ] as $blockClass) {
            $this->assertContains($blockClass, $html);
        }

        // Connection and queue.
        $this->assertContains('ComfinoPay did not answer several times in a row.', $html);
        $this->assertContains('ComfinoPay rejected the API key.', $html);
        $this->assertContains('sent 7, to retry 1, not due yet 2, given up 0, still waiting 3', $html);
        $this->assertContains('https://comfino-wc-store.test/wp-json/comfino/processqueue', $html);
        // Plugin files.
        $this->assertContains('Plugin files from different releases detected (4.5.0 and 4.4.2).', $html);
        // Release check.
        $this->assertContains(gmdate('Y-m-d H:i:s', 1796880000) . ' UTC', $html);
        $this->assertContains('no (the check relies on its own option)', $html);
        // Rejected signatures.
        $this->assertContains('5 requests with an invalid or missing signature were rejected', $html);
        $this->assertContains('transactionStatus', $html);
        // Defaulted financing offers.
        $this->assertContains('Payment window not loaded', $html);
        $this->assertContains('6 since ' . gmdate('Y-m-d H:i:s', 1796800000) . ' UTC', $html);
        // Audit trail values are escaped.
        $this->assertContains('COMFINO_WIDGET_CODE', $html);
        $this->assertContains('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertNotContains('<script>', $html);
        $this->assertNotContains('<b>old</b>', $html);
    }

    public function testRendersEmptyState(): void
    {
        $html = $this->render([
            'queue_diagnostics' => null,
            'queue_drain_url' => '',
            'release_files' => ['consistent' => true, 'release_version' => '4.5.0', 'gateway_version' => '4.5.0'],
            'release_check' => ['enabled' => false],
            'config_audit_entries' => [],
            'signature_failures' => ['count' => 0, 'last_at' => null, 'last_endpoint' => null, 'endpoints' => []],
            'loan_selection_defaults' => [],
        ]);

        $this->assertContains('The connection and queue state cannot be read.', $html);
        $this->assertContains('All plugin files come from release 4.5.0.', $html);
        $this->assertContains('Disabled on this site', $html);
        $this->assertContains('No request with an invalid or missing signature was received.', $html);
        $this->assertContains('None in the last 30 days.', $html);
        $this->assertContains('No remote configuration changes recorded.', $html);
    }

    public function testConfigurationViewIncludesTheStateSection(): void
    {
        $view = file_get_contents(__DIR__ . '/../../views/admin/configuration.php');

        $this->assertContains("include __DIR__ . '/_configure/diagnostics-state.php';", $view);

        foreach ([
            'release_check',
            'queue_diagnostics',
            'queue_drain_url',
            'release_files',
            'config_audit_entries',
            'signature_failures',
            'loan_selection_defaults',
        ] as $variable) {
            $this->assertRegExp('/@var \S+ \$' . $variable . ' /', $view);
        }
    }

    private function render(array $variables): string
    {
        extract($variables, EXTR_SKIP);

        ob_start();

        include __DIR__ . '/../../views/admin/_configure/diagnostics-state.php';

        return (string) ob_get_clean();
    }
}
