<?php

declare(strict_types=1);

namespace Vortos\Messaging\Registry;

use Vortos\Messaging\Registry\Exception\TransportNotFoundException;

/**
 * Runtime registry of all registered transport definitions.
 *
 * Populated by TransportRegistryCompilerPass at container compile time.
 * Read-only at runtime — never modified after the container is built.
 * Inject this wherever a transport definition needs to be looked up by name.
 */
final readonly class TransportRegistry
{
    public function __construct(
        /** @var array<string, array<string, mixed>> each transport definition's toArray(), by transport name */
        public array $transports
    ) {}

    /** @return array<string, mixed> */
    public function get(string $name): array
    {
        return $this->transports[$name] ?? throw TransportNotFoundException::forName($name);
    }

    public function has(string $name): bool
    {
        return isset($this->transports[$name]);
    }

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        return $this->transports;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map('strval', array_keys($this->transports));
    }
}
