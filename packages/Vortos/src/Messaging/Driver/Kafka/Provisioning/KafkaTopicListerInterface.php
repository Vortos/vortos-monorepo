<?php

declare(strict_types=1);

namespace Vortos\Messaging\Driver\Kafka\Provisioning;

/** The topics a broker holds. Reading them never creates one. */
interface KafkaTopicListerInterface
{
    /**
     * @param array<string, mixed> $transport a registered Kafka transport, for its brokers and sign-in
     *
     * @return list<string>
     */
    public function topics(array $transport, int $timeoutMs): array;
}
