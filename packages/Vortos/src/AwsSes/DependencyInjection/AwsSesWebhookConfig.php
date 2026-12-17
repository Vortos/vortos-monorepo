<?php

declare(strict_types=1);

namespace Vortos\AwsSes\DependencyInjection;

final class AwsSesWebhookConfig
{
    private bool $enabled = true;
    private string $routePath = '/webhooks/aws/ses';
    private int $maxBodyBytes = 65536;
    /** @var list<string> */
    private array $allowedTopicArns = [];

    public function enabled(bool $enabled): static
    {
        $this->enabled = $enabled;
        return $this;
    }

    public function routePath(string $path): static
    {
        $this->routePath = $path;
        return $this;
    }

    public function maxBodyBytes(int $bytes): static
    {
        $this->maxBodyBytes = $bytes;
        return $this;
    }

    /** @internal */
    /**
     * The SNS topics this application subscribed to. A signature only proves a message came from
     * SNS, and anyone can create a topic and subscribe this URL; without this list a stranger's
     * topic could report bounces and block any address. Empty: every notification is refused.
     *
     * @param list<string> $arns
     */
    public function allowedTopicArns(array $arns): static
    {
        $this->allowedTopicArns = array_values(array_filter(array_map('trim', $arns), static fn (string $a): bool => $a !== ''));
        return $this;
    }

    public function toArray(): array
    {
        return [
            'enabled'        => $this->enabled,
            'route_path'     => $this->routePath,
            'max_body_bytes' => $this->maxBodyBytes,
            'allowed_topic_arns' => $this->allowedTopicArns,
        ];
    }
}
