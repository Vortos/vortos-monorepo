<?php

declare(strict_types=1);

namespace Vortos\Messaging\Driver\Kafka\Health;

use Vortos\Foundation\Health\Attribute\AsHealthCheck;
use Vortos\Foundation\Health\Contract\HealthCheckInterface;
use Vortos\Foundation\Health\Contract\HealthCheckKind;
use Vortos\Foundation\Health\HealthResult;
use Vortos\Messaging\Driver\Kafka\Runtime\KafkaClientConfig;
use Vortos\Messaging\Registry\TransportRegistry;

/**
 * Can each Kafka cluster the application uses be reached, signed in as its clients sign in?
 *
 * MONITORING, NOT READINESS. Events leave through the transactional outbox and are relayed by the
 * worker, so no request waits on Kafka; a broker that is slow or down must not take the app out of
 * rotation. It did: readiness included this check, and a ~1 s metadata stall every 15-60 minutes
 * (2026-12-01) failed readiness and made the edge mark the app down. Kafka outages are reported here
 * (/health/monitor) and by the relay's own backlog signals.
 *
 * ONE WARM CLIENT PER CLUSTER. Building an RdKafka\Producer per check means a new connection and a new
 * SCRAM sign-in every few seconds, which is both the slow path and load on the broker. The client is
 * kept and asked for metadata each time; librdkafka reconnects it by itself. It holds a connection, not
 * data, so it cannot serve a stale answer: every check is a fresh metadata round trip. A client whose
 * request fails is dropped and rebuilt on the next check.
 */
#[AsHealthCheck(critical: false, kind: HealthCheckKind::Monitoring)]
final class KafkaHealthCheck implements HealthCheckInterface
{
    /** @var array<string, \RdKafka\Producer> warm metadata clients, keyed by cluster */
    private array $clients = [];

    public function __construct(private readonly TransportRegistry $transports) {}

    public function name(): string
    {
        return 'kafka';
    }

    public function check(): HealthResult
    {
        $start = hrtime(true);

        $clusters = $this->kafkaClusters();

        if ($clusters === []) {
            return new HealthResult($this->name(), true, 0.0);
        }

        if (!extension_loaded('rdkafka')) {
            return new HealthResult($this->name(), false, 0.0, 'rdkafka extension not loaded', 'kafka_extension_missing');
        }

        // Each distinct broker connection is checked the way its clients reach it, signed in as they are:
        // a check that connected anonymously would fail against a broker that requires sign-in, and report
        // a healthy cluster as down (or, worse, pass against a listener its clients no longer use).
        foreach ($clusters as $name => $transport) {
            try {
                $this->clients[$name] ??= new \RdKafka\Producer(KafkaClientConfig::conf($transport, $name, [
                    'socket.timeout.ms' => '3000',
                    'api.version.request.timeout.ms' => '3000',
                ]));
                $this->clients[$name]->getMetadata(true, null, 3000);
            } catch (\Throwable $e) {
                unset($this->clients[$name]);

                return new HealthResult($this->name(), false, $this->ms($start), KafkaClientConfig::redact($e->getMessage()), 'kafka_unreachable');
            }
        }

        return new HealthResult($this->name(), true, $this->ms($start));
    }

    /**
     * One transport per distinct connection (brokers plus sign-in), keyed by transport name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function kafkaClusters(): array
    {
        $clusters = [];
        $seen = [];

        foreach ($this->transports->all() as $name => $transport) {
            if (!is_array($transport) || !str_starts_with((string) ($transport['dsn'] ?? ''), 'kafka://')) {
                continue;
            }
            $key = hash('sha256', serialize([$transport['dsn'], $transport['security'] ?? []]));
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $clusters[(string) $name] = $transport;
            }
        }

        return $clusters;
    }

    private function ms(int $start): float
    {
        return round((hrtime(true) - $start) / 1_000_000, 2);
    }
}
