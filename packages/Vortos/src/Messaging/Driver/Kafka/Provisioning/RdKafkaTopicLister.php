<?php

declare(strict_types=1);

namespace Vortos\Messaging\Driver\Kafka\Provisioning;

use Vortos\Messaging\Driver\Kafka\Runtime\KafkaClientConfig;

/** Reads the broker's topic list through a metadata request, signed in as the transport is. */
final class RdKafkaTopicLister implements KafkaTopicListerInterface
{
    public function topics(array $transport, int $timeoutMs): array
    {
        $producer = new \RdKafka\Producer(KafkaClientConfig::conf($transport, 'topics-check', ['socket.timeout.ms' => (string) max(1000, $timeoutMs)]));
        $metadata = $producer->getMetadata(true, null, $timeoutMs);

        $topics = [];
        foreach ($metadata->getTopics() as $topic) {
            // A topic the broker reports with an error (being deleted, leader unavailable) is not one to rely on.
            if ($topic->getErr() === \RD_KAFKA_RESP_ERR_NO_ERROR) {
                $topics[] = $topic->getTopic();
            }
        }

        return $topics;
    }
}
