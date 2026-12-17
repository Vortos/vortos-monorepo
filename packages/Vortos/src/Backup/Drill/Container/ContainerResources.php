<?php

declare(strict_types=1);

namespace Vortos\Backup\Drill\Container;

/**
 * What a drill container may take from the host it shares with production.
 *
 * A restore drill is a second PostgreSQL restoring and replaying the whole database, on the same box as
 * the one serving requests. Uncapped, it competes with production for memory, CPU and process slots, and
 * when memory runs out the kernel chooses what to kill — possibly the production database. So a drill runs
 * at a quarter of the default CPU weight (production wins every contended slice), with a hard memory
 * ceiling and no swap beyond it, a CPU ceiling, a process limit, and an OOM score that makes it the first
 * thing the kernel kills. A drill that hits its ceiling fails as a drill — loudly — rather than slowing the
 * service it exists to protect.
 */
final readonly class ContainerResources
{
    /** Docker's default CPU weight is 1024; a drill gets a quarter of it. */
    public const DRILL_CPU_SHARES = 256;
    /** Positive: chosen before production when memory runs out (production containers run at 0). */
    public const DRILL_OOM_SCORE_ADJ = 500;
    public const DRILL_PIDS_LIMIT = 1024;

    public function __construct(
        /** Hard memory ceiling, swap included (swap is not granted on top); null leaves it unlimited. */
        public ?int $memoryBytes = null,
        /** CPU ceiling in cores, e.g. 1.0; null leaves it unlimited. */
        public ?float $cpus = null,
        public int $cpuShares = self::DRILL_CPU_SHARES,
        public int $pidsLimit = self::DRILL_PIDS_LIMIT,
        public int $oomScoreAdj = self::DRILL_OOM_SCORE_ADJ,
    ) {
        if ($memoryBytes !== null && $memoryBytes < 268435456) {
            throw new \InvalidArgumentException(sprintf('A drill container needs at least 256 MiB of memory, got %d bytes.', $memoryBytes));
        }
        if ($cpus !== null && ($cpus < 0.1 || !is_finite($cpus))) {
            throw new \InvalidArgumentException(sprintf('A drill container needs at least 0.1 CPU, got %s.', (string) $cpus));
        }
        if ($cpuShares < 2 || $cpuShares > 262144) {
            throw new \InvalidArgumentException(sprintf('CPU shares must be 2..262144, got %d.', $cpuShares));
        }
        if ($pidsLimit < 64) {
            throw new \InvalidArgumentException(sprintf('A drill container needs a process limit of at least 64, got %d.', $pidsLimit));
        }
        if ($oomScoreAdj < -1000 || $oomScoreAdj > 1000) {
            throw new \InvalidArgumentException(sprintf('OOM score adjustment must be -1000..1000, got %d.', $oomScoreAdj));
        }
    }

    /**
     * From the deployment's settings: memory as bytes or with a k/m/g suffix ("3g"), CPUs as a decimal
     * ("1.0"). Empty leaves that ceiling off; the priority, OOM score and process limit always apply.
     */
    public static function forDrill(string $memory, string $cpus): self
    {
        return new self(
            memoryBytes: trim($memory) === '' ? null : self::bytes($memory),
            cpus: trim($cpus) === '' ? null : self::cores($cpus),
        );
    }

    /** @return array<string, int> the Docker Engine API HostConfig fields */
    public function hostConfig(): array
    {
        $config = [
            'CpuShares' => $this->cpuShares,
            'PidsLimit' => $this->pidsLimit,
            'OomScoreAdj' => $this->oomScoreAdj,
        ];
        if ($this->memoryBytes !== null) {
            $config['Memory'] = $this->memoryBytes;
            // Equal to Memory: no swap on top, so the ceiling is the ceiling.
            $config['MemorySwap'] = $this->memoryBytes;
        }
        if ($this->cpus !== null) {
            $config['NanoCpus'] = (int) round($this->cpus * 1_000_000_000);
        }

        return $config;
    }

    private static function bytes(string $value): int
    {
        if (preg_match('/^\s*(\d+)\s*([kmg]?)i?b?\s*$/i', $value, $m) !== 1) {
            throw new \InvalidArgumentException(sprintf('Drill memory "%s" is not a size such as 3g or 3221225472.', $value));
        }

        return (int) $m[1] * match (strtolower($m[2])) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };
    }

    private static function cores(string $value): float
    {
        if (preg_match('/^\s*\d+(\.\d+)?\s*$/', $value) !== 1) {
            throw new \InvalidArgumentException(sprintf('Drill CPUs "%s" is not a number of cores such as 1.0.', $value));
        }

        return (float) $value;
    }
}
