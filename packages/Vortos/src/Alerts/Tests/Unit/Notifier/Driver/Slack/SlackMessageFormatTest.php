<?php

declare(strict_types=1);

namespace Vortos\Alerts\Tests\Unit\Notifier\Driver\Slack;

use PHPUnit\Framework\TestCase;
use Vortos\Alerts\Notifier\Driver\HttpNotifierTransportInterface;
use Vortos\Alerts\Notifier\Driver\Slack\SlackNotifier;
use Vortos\Alerts\Notifier\Driver\Webhook\SsrfGuard;
use Vortos\Alerts\Notifier\NotifierMessage;
use Vortos\Alerts\Severity;

final class SlackMessageFormatTest extends TestCase
{
    private const ENV = 'ALERTS_TEST_SLACK_FORMAT_URL';

    protected function tearDown(): void
    {
        unset($_ENV[self::ENV]);
    }

    public function test_the_message_reads_what_is_wrong_then_the_detail_then_what_to_do(): void
    {
        $_ENV[self::ENV] = 'https://hooks.slack.test/services/x';
        $transport = new class implements HttpNotifierTransportInterface {
            /** @var array<string, mixed> */
            public array $payload = [];

            public function send(string $url, array $payload, array $headers = []): bool
            {
                $this->payload = $payload;

                return true;
            }
        };
        $notifier = new SlackNotifier($transport, new SsrfGuard(resolver: static fn (): array => ['203.0.113.10']), self::ENV);

        $notifier->notify(new NotifierMessage(
            idempotencyKey: 'k',
            severity: Severity::Critical,
            title: 'Payments set aside for review',
            body: 'payments_awaiting_review — open: 2',
            fields: ['probe' => 'payment-reviews', 'node' => 'app'],
            links: [],
            runbookUrl: 'https://docs.example/runbook',
            action: 'Resolve them in the admin console.',
        ));

        self::assertSame(
            "*[CRITICAL] Payments set aside for review*\n"
            . "payments_awaiting_review — open: 2\n"
            . "*What to do:* Resolve them in the admin console.\n"
            . "Runbook: https://docs.example/runbook\n"
            . '`probe: payment-reviews · node: app`',
            $transport->payload['text'],
        );
    }
}
