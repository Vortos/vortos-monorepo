<?php

declare(strict_types=1);

namespace Vortos\Pipeline\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Vortos\Pipeline\Builder\PipelineBuilder;
use Vortos\Pipeline\Builder\StageGate;
use Vortos\Pipeline\Definition\PipelineDefinition;
use Vortos\Pipeline\Driver\Registry\DockerHubCiLoginProvider;
use Vortos\Pipeline\Model\ActionStep;
use Vortos\Pipeline\Model\AuxiliaryImage;
use Vortos\Pipeline\Model\AuxiliaryImageName;
use Vortos\Pipeline\Model\CommandStep;
use Vortos\Pipeline\Model\ComposeServiceSet;
use Vortos\Pipeline\Model\ProjectPath;
use Vortos\Pipeline\Model\RunnerVariables;
use Vortos\Pipeline\Model\Stage;
use Vortos\Pipeline\Registry\CiRegistryLoginProviderRegistry;

/** Where each job runs, and what one image build may leave behind for the next. */
final class PipelineBuilderRunnerAndCacheTest extends TestCase
{
    public function test_without_variables_every_job_names_its_hosted_runner(): void
    {
        self::assertSame(
            ['tests' => 'ubuntu-latest', 'analyse' => 'ubuntu-latest', 'agnosticism' => 'ubuntu-latest', 'build' => 'ubuntu-24.04-arm', 'deploy' => 'ubuntu-latest'],
            array_map(static fn (Stage $s): string => $s->runner->runsOn(), $this->stages(new RunnerVariables())),
        );
        self::assertSame([], $this->step($this->stages(new RunnerVariables())['build'], 'Set up Docker Buildx')->with);
    }

    public function test_a_variable_moves_its_own_group_and_falls_back_to_the_hosted_runner(): void
    {
        $stages = $this->stages(new RunnerVariables(checks: 'CI_CHECKS', build: 'CI_BUILD', deploy: 'CI_DEPLOY'));

        self::assertSame(
            [
                'tests' => '${{ vars.CI_CHECKS || \'ubuntu-latest\' }}',
                'analyse' => '${{ vars.CI_CHECKS || \'ubuntu-latest\' }}',
                'agnosticism' => '${{ vars.CI_CHECKS || \'ubuntu-latest\' }}',
                'build' => '${{ vars.CI_BUILD || \'ubuntu-24.04-arm\' }}',
                'deploy' => '${{ vars.CI_DEPLOY || \'ubuntu-latest\' }}',
            ],
            array_map(static fn (Stage $s): string => $s->runner->runsOn(), $stages),
        );
    }

    /** The jobs, their order and every step are the same wherever they run. */
    public function test_moving_the_jobs_drops_no_gate(): void
    {
        $names = static fn (array $stages): array => array_map(
            static fn (Stage $s): array => array_map(static fn ($step): string => $step->name, $s->steps),
            $stages,
        );
        $moved = $names($this->stages(new RunnerVariables(checks: 'A', build: 'B', deploy: 'C')));
        $moved['build'] = array_values(array_diff($moved['build'], ['Set up QEMU']));

        self::assertSame($names($this->stages(new RunnerVariables())), $moved);
    }

    public function test_a_movable_native_build_emulates_its_target_only_off_that_architecture(): void
    {
        $build = $this->stages(new RunnerVariables(build: 'CI_BUILD'))['build'];

        self::assertSame("runner.arch != 'ARM64'", $this->step($build, 'Set up QEMU')->condition);
        self::assertSame(['name' => 'pipeline', 'keep-state' => 'true'], $this->step($build, 'Set up Docker Buildx')->with);
        foreach ($this->builds($build) as $name => $step) {
            self::assertStringStartsWith('${{ runner.environment == \'github-hosted\' && \'type=gha', $step->with['cache-to'] ?? '', $name);
        }
    }

    public function test_no_two_builds_write_the_same_cache_scope(): void
    {
        $written = array_map(
            static fn (ActionStep $s): string => $s->with['cache-to'] ?? '',
            array_values($this->builds($this->stages(new RunnerVariables())['build'])),
        );

        self::assertSame(['type=gha,mode=max', 'type=gha,scope=ops,mode=max', 'type=gha,scope=aux-backup,mode=max'], $written);
    }

    /** The scanner's default cache is inside the checkout, where the next build copies it into the image. */
    public function test_every_scan_names_the_platform_and_writes_outside_the_build_context(): void
    {
        $scans = array_filter(
            $this->stages(new RunnerVariables())['build']->steps,
            static fn ($s): bool => $s instanceof ActionStep && $s->action->repo === 'trivy-action',
        );

        self::assertCount(3, $scans);
        foreach ($scans as $scan) {
            self::assertStringStartsWith('${{ runner.temp }}/', $scan->with['cache-dir'] ?? '', $scan->name);
            // Without it the scanner asks for linux/amd64, wherever it runs, and does not find our image.
            self::assertSame('linux/arm64', $scan->env['TRIVY_PLATFORM'] ?? null, $scan->name);
        }
    }

    public function test_the_sbom_kept_is_the_one_attached_to_the_image_and_its_absence_fails_the_build(): void
    {
        $build = $this->stages(new RunnerVariables())['build'];
        foreach (['app' => 'build', 'backup' => 'buildauxbackup'] as $image => $stepId) {
            $read = $this->step($build, sprintf('Read %s image SBOM', $image), CommandStep::class);
            self::assertStringContainsString(sprintf('@${{ steps.%s.outputs.digest }}', $stepId), $read->run);
            self::assertStringContainsString('exit 1', $read->run);
            self::assertSame('error', $this->step($build, sprintf('Keep %s image SBOM', $image))->with['if-no-files-found']);
        }
    }

    public function test_a_variable_name_github_would_refuse_is_refused_here(): void
    {
        foreach (['GITHUB_RUNNER', "X' || 'y", 'lower', ''] as $name) {
            try {
                new RunnerVariables(checks: $name);
                self::fail(sprintf('"%s" was accepted.', $name));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return array<string, Stage> */
    private function stages(RunnerVariables $variables): array
    {
        $pipeline = (new PipelineBuilder(new StageGate(), new CiRegistryLoginProviderRegistry(new ServiceLocator([
            'docker-hub' => static fn (): DockerHubCiLoginProvider => new DockerHubCiLoginProvider(),
        ]))))->build(new PipelineDefinition(
            imageRepository: 'docker.io/acme/app',
            nativeRunnerLabel: 'ubuntu-24.04-arm',
            serveTarget: 'app',
            opsTarget: 'ops',
            emitScanGate: true,
            emitSign: true,
            buildCache: true,
            syncComposeTopology: true,
            registryProvider: 'docker-hub',
            auxiliaryImages: [new AuxiliaryImage(
                new AuxiliaryImageName('backup'),
                new ProjectPath('docker/backup/Dockerfile'),
                'IMAGE',
                new ComposeServiceSet(['backup-scheduler']),
            )],
            runnerVariables: $variables,
        ));
        $stages = [];
        foreach ($pipeline->stages as $stage) {
            $stages[$stage->id] = $stage;
        }

        return $stages;
    }

    /** @return array<string, ActionStep> */
    private function builds(Stage $stage): array
    {
        $builds = [];
        foreach ($stage->steps as $step) {
            if ($step instanceof ActionStep && $step->action->repo === 'build-push-action') {
                $builds[$step->name] = $step;
            }
        }

        return $builds;
    }

    /**
     * @template T of ActionStep|CommandStep
     * @param class-string<T> $type
     * @return T
     */
    private function step(Stage $stage, string $name, string $type = ActionStep::class): ActionStep|CommandStep
    {
        foreach ($stage->steps as $step) {
            if ($step->name === $name && $step instanceof $type) {
                return $step;
            }
        }

        self::fail(sprintf('No step "%s" in %s.', $name, $stage->id));
    }
}
