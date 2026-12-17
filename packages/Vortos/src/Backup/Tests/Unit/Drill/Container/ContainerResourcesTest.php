<?php

declare(strict_types=1);

namespace Vortos\Backup\Tests\Unit\Drill\Container;

use PHPUnit\Framework\TestCase;
use Vortos\Backup\Drill\Container\ContainerResources;
use Vortos\Backup\Drill\Container\ContainerSpec;
use Vortos\Backup\Drill\DrillEnvironment;
use Vortos\Backup\Domain\DatabaseEngine;
use Vortos\Backup\Drill\Driver\Postgres\ContainerizedDatabaseProvisioner;
use Vortos\Backup\Tests\Unit\Drill\FakeContainerRuntime;

/** A drill shares the host with production: it yields CPU, cannot grow past its ceiling, and dies first. */
final class ContainerResourcesTest extends TestCase
{
    public function testADrillYieldsToProductionAndHasNoSwapBeyondItsCeiling(): void
    {
        self::assertSame([
            'CpuShares' => 256,
            'PidsLimit' => 1024,
            'OomScoreAdj' => 500,
            'Memory' => 3 * 1024 ** 3,
            'MemorySwap' => 3 * 1024 ** 3,
            'NanoCpus' => 1_000_000_000,
        ], ContainerResources::forDrill('3g', '1.0')->hostConfig());
    }

    public function testWithoutCeilingsTheDrillStillYieldsAndDiesFirst(): void
    {
        self::assertSame(['CpuShares' => 256, 'PidsLimit' => 1024, 'OomScoreAdj' => 500], ContainerResources::forDrill('', '')->hostConfig());
    }

    public function testSizesAndCoresAreRead(): void
    {
        self::assertSame(512 * 1024 ** 2, ContainerResources::forDrill('512m', '')->memoryBytes);
        self::assertSame(3221225472, ContainerResources::forDrill('3221225472', '')->memoryBytes);
        self::assertSame(2048 * 1024 ** 2, ContainerResources::forDrill('2GiB', '')->memoryBytes);
        self::assertSame(1_500_000_000, ContainerResources::forDrill('', '1.5')->hostConfig()['NanoCpus']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function badSettings(): iterable
    {
        yield 'memory not a size' => ['three gigs', ''];
        yield 'memory too small' => ['100m', ''];
        yield 'cpus not a number' => ['', 'one'];
        yield 'cpus too small' => ['', '0.01'];
    }

    /** @dataProvider badSettings */
    #[\PHPUnit\Framework\Attributes\DataProvider('badSettings')]
    public function testABadSettingIsRefusedRatherThanIgnored(string $memory, string $cpus): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ContainerResources::forDrill($memory, $cpus);
    }

    /** The data tmpfs is charged to the container: a ceiling that cannot hold it would be an OOM kill mid-restore. */
    public function testACeilingThatCannotHoldTheDataTmpfsIsRefused(): void
    {
        $this->expectExceptionMessage('must exceed its 2147483648-byte data tmpfs by at least 256 MiB');

        new ContainerSpec('postgres:18-alpine', 'd', tmpfsPath: '/var/lib/postgresql', tmpfsSizeBytes: 2 * 1024 ** 3, resources: ContainerResources::forDrill('2g', ''));
    }

    public function testTheLogicalDrillContainerCarriesTheLimits(): void
    {
        $runtime = new FakeContainerRuntime(failReady: true);
        $resources = ContainerResources::forDrill('3g', '1');
        $provisioner = new ContainerizedDatabaseProvisioner($runtime, network: 'vortos-drill', readyTimeoutSeconds: 0, resources: $resources);

        try {
            $provisioner->provision(DatabaseEngine::Postgres);
        } catch (\Throwable) {
            // no real database; the spec is what is under test
        }

        self::assertSame($resources, $runtime->lastSpec?->resources);
        self::assertSame('vortos-drill', $runtime->lastSpec->network);
        $provisioner->teardown(new DrillEnvironment('pgsql://x', 'c'));
    }
}
