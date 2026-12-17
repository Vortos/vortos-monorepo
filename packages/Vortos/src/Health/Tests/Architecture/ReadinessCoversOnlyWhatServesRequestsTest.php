<?php

declare(strict_types=1);

namespace Vortos\Health\Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Vortos\AwsSes\Driver\Ses\Health\SesHealthCheck;
use Vortos\Foundation\Health\Attribute\AsHealthCheck;
use Vortos\Foundation\Health\Contract\HealthCheckKind;
use Vortos\Messaging\Driver\Kafka\Health\KafkaHealthCheck;

/**
 * Readiness answers "can this instance serve a request now". Kafka (events leave through the outbox) and
 * SES (mail leaves through the outbox) are on no request's path; when they gated readiness, a 1 s broker
 * stall or a slow external API call took the whole app out of rotation (2026-12-01, 13 blips in 4 h).
 * They are monitored, and a failure there is a degradation, not an outage.
 */
final class ReadinessCoversOnlyWhatServesRequestsTest extends TestCase
{
    /** @return iterable<string, array{class-string}> */
    public static function offRequestPathDependencies(): iterable
    {
        yield 'kafka' => [KafkaHealthCheck::class];
        yield 'ses' => [SesHealthCheck::class];
    }

    /** @param class-string $class */
    #[\PHPUnit\Framework\Attributes\DataProvider('offRequestPathDependencies')]
    public function test_is_monitored_not_a_readiness_gate(string $class): void
    {
        $attributes = (new \ReflectionClass($class))->getAttributes(AsHealthCheck::class);
        self::assertCount(1, $attributes);
        $attribute = $attributes[0]->newInstance();

        self::assertSame(HealthCheckKind::Monitoring, $attribute->kind);
        self::assertFalse($attribute->critical);
    }
}
