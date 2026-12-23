<?php

declare(strict_types=1);

namespace Vortos\Pipeline\Builder;

use Vortos\Pipeline\Build\BaseImageDigestResolverInterface;
use Vortos\Pipeline\Build\RegistryBaseImageDigestResolver;
use Vortos\Pipeline\Definition\PipelineDefinition;
use Vortos\Pipeline\Definition\QualityMode;
use Vortos\Pipeline\Model\ActionStep;
use Vortos\Pipeline\Model\BuildMode;
use Vortos\Pipeline\Model\CommandStep;
use Vortos\Pipeline\Model\Matrix;
use Vortos\Pipeline\Model\Permission;
use Vortos\Pipeline\Model\PermissionAccess;
use Vortos\Pipeline\Model\PermissionScope;
use Vortos\Pipeline\Model\Permissions;
use Vortos\Pipeline\Model\Pipeline;
use Vortos\Pipeline\Model\RunnerSpec;
use Vortos\Release\Manifest\Arch;
use Vortos\Pipeline\Model\SplitPackage;
use Vortos\Pipeline\Model\Stage;
use Vortos\Pipeline\Model\StageCatalog;
use Vortos\Pipeline\Model\StageKind;
use Vortos\Pipeline\Model\ReleaseTrigger;
use Vortos\Pipeline\Model\Trigger;
use Vortos\Pipeline\Model\TriggerEvent;
use Vortos\Pipeline\Registry\CiRegistryLoginProviderInterface;
use Vortos\Pipeline\Registry\CiRegistryLoginProviderRegistry;
use Vortos\Pipeline\Registry\RegistryLoginContext;

final class PipelineBuilder
{
    /**
     * Where the CVE scanner keeps its databases and pulled layers: outside the checkout. Its default is inside,
     * and the next image build then sends gigabytes of them as its context and copies them into the image.
     */
    private const SCAN_CACHE_DIR = '${{ runner.temp }}/trivy';

    private readonly BaseImageDigestResolverInterface $baseImageDigestResolver;

    public function __construct(
        private readonly StageGate $gate,
        private readonly ?CiRegistryLoginProviderRegistry $loginProviders = null,
        ?BaseImageDigestResolverInterface $baseImageDigestResolver = null,
    ) {
        $this->baseImageDigestResolver = $baseImageDigestResolver ?? new RegistryBaseImageDigestResolver();
    }

    /**
     * @param list<SplitPackage> $splitPackages
     */
    public function build(PipelineDefinition $definition, array $splitPackages = []): Pipeline
    {
        $stages = $this->buildStages($definition);
        $splitStages = $this->buildSplitStages($definition, $splitPackages);

        return new Pipeline(
            name: 'CI',
            triggers: $this->buildTriggers($definition),
            stages: [...$stages, ...$splitStages, ...$this->pinnedImageStages($definition)],
            permissions: Permissions::readOnly(),
            concurrencyGroup: '${{ github.workflow }}-${{ github.ref }}',
            concurrencyCancelInProgress: true,
        );
    }

    /**
     * RC-5: one on-demand build per pinned image, emitted into its own workflow. The image gets every gate the
     * serving image gets — native arch check, SBOM, CVE gate, keyless signature verified in place — and the
     * job summary states the exact digest reference to commit into the topology. Nothing here deploys: a
     * datastore takes new bytes only through that committed, reviewed digest.
     *
     * @return list<Stage>
     */
    private function pinnedImageStages(PipelineDefinition $definition): array
    {
        if ($definition->pinnedImages === [] || $definition->imageRepository === null) {
            return [];
        }

        $repo = $definition->imageRepository;
        $loginProvider = $this->requireLoginProvider($definition->registryProvider);
        $identityRegexp = \Vortos\Pipeline\Model\PinnedImage::signerIdentityRegexp();
        $oidcIssuer = 'https://token.actions.githubusercontent.com';
        $archScript = new ArchAssertionScript();

        $runner = $this->imageRunner($definition);

        $permissions = (new Permissions([new Permission(PermissionScope::Contents, PermissionAccess::Read)]))
            ->merge($loginProvider->requiredPermissions())
            ->with(new Permission(PermissionScope::IdToken, PermissionAccess::Write));

        $stages = [];
        foreach ($definition->pinnedImages as $pinned) {
            $name = $pinned->name->value;
            $steps = [
                new ActionStep('Checkout', KnownActionFactory::checkout()),
                ...$this->builderSteps($definition),
            ];
            $steps[] = $loginProvider->loginStep(new RegistryLoginContext($definition));

            $with = [
                'context' => $pinned->context->value,
                'file' => $pinned->dockerfile->value,
                'platforms' => $definition->targetArch->value,
                'push' => 'true',
                'provenance' => 'true',
                'sbom' => $definition->emitSbom ? 'true' : 'false',
                'tags' => $pinned->buildTag($repo),
                'labels' => implode("\n", [
                    'org.opencontainers.image.revision=${{ github.sha }}',
                    'org.opencontainers.image.source=${{ github.server_url }}/${{ github.repository }}',
                    'org.opencontainers.image.created=${{ github.event.repository.updated_at }}',
                ]),
            ];
            if ($definition->buildCache) {
                $with['cache-from'] = sprintf('type=gha,scope=pinned-%s', $name);
                $with['cache-to'] = $this->cacheTo($definition, sprintf('type=gha,scope=pinned-%s,mode=max', $name));
            }
            $steps[] = new ActionStep('Build and push', KnownActionFactory::buildPush(), $with, id: 'build');

            $digestRef = $repo . '@${{ steps.build.outputs.digest }}';
            $steps[] = new CommandStep('Verify architecture', $archScript->generate($digestRef, $definition->targetArch), id: 'archcheck');

            if ($definition->emitSbom) {
                array_push($steps, ...$this->sbomSteps($definition, $name, $digestRef));
            }

            $scan = ['image-ref' => $digestRef, 'format' => 'table', 'exit-code' => '1', 'severity' => 'HIGH,CRITICAL', 'ignore-unfixed' => 'true', 'cache-dir' => self::SCAN_CACHE_DIR];
            if ($pinned->scanIgnoreFile !== null) {
                $scan['trivyignores'] = $pinned->scanIgnoreFile;
            }
            $steps[] = new ActionStep('Scan image for vulnerabilities (CVE gate)', KnownActionFactory::trivyImageScan(), $scan);

            $steps[] = new ActionStep('Install Cosign', KnownActionFactory::cosignInstaller());
            $steps[] = new CommandStep('Sign image (keyless, Sigstore)', sprintf('cosign sign --yes %s', $digestRef), id: 'sign');
            $steps[] = new CommandStep(
                'Verify image signature',
                sprintf('cosign verify --certificate-identity-regexp "%s" --certificate-oidc-issuer "%s" %s', $identityRegexp, $oidcIssuer, $digestRef),
                id: 'verify',
            );
            $steps[] = new CommandStep(
                'Report the digest to commit',
                sprintf(
                    'printf %s "%s" "%s" >> "$GITHUB_STEP_SUMMARY"',
                    "'### Pinned image %s\\n\\nSigned and verified. To run it, commit this into the topology (a deliberate recreate):\\n\\n\\`\\`\\`yaml\\nimage: %s\\n\\`\\`\\`\\n'",
                    $name,
                    $digestRef,
                ),
            );

            $stages[] = new Stage(
                id: 'pinned-' . $name,
                displayName: sprintf('Build pinned image %s', $name),
                kind: StageKind::PinnedImage,
                steps: $steps,
                runner: $runner,
                permissions: $permissions,
                timeoutMinutes: max($definition->defaultTimeoutMinutes, 60),
            );
        }

        return $stages;
    }

    /** @return list<Stage> */
    private function buildStages(PipelineDefinition $definition): array
    {
        $stages = [];

        foreach (StageCatalog::standard() as $kind) {
            if ($kind === StageKind::Build) {
                $buildStage = $this->buildImageStage($definition);
                if ($buildStage !== null) {
                    $stages[] = $buildStage;
                }
                continue;
            }

            if (!$this->gate->shouldEmit($kind)) {
                continue;
            }

            $stage = $this->buildStage($kind, $definition);
            if ($stage !== null) {
                $stages[] = $stage;
            }
        }

        return $stages;
    }

    private function buildStage(StageKind $kind, PipelineDefinition $definition): ?Stage
    {
        return match ($kind) {
            StageKind::Test => $this->testStage($definition),
            // Optional quality stages: an app with no PHPStan / no agnosticism tests can turn these
            // off (or run them non-blocking in `warn` mode) rather than ship a red pipeline (G6).
            StageKind::StaticAnalysis => $this->emitsStaticAnalysis($definition) ? $this->staticAnalysisStage($definition) : null,
            StageKind::Agnosticism => $this->emitsAgnosticism($definition) ? $this->agnosticismStage($definition) : null,
            StageKind::Deploy => $this->deployStage($definition),
            default => null,
        };
    }

    /**
     * Shell steps injected into every container-booting job (test, static-analysis, agnosticism),
     * after `composer install` and before the stage command — e.g. `cp .env.example .env` so the DI
     * container can compile `%env()%` references (B6/G6).
     *
     * @return list<CommandStep>
     */
    private function bootstrapSteps(PipelineDefinition $definition): array
    {
        return array_map(
            static fn (array $step): CommandStep => new CommandStep($step['name'], $step['run']),
            $definition->bootstrapSteps,
        );
    }

    private function testStage(PipelineDefinition $definition): Stage
    {
        $steps = [
            new ActionStep('Checkout', KnownActionFactory::checkout()),
            new ActionStep('Setup PHP', KnownActionFactory::setupPhp(), [
                'php-version' => $definition->phpVersion,
                'extensions' => implode(', ', $definition->phpExtensions),
                'coverage' => 'none',
            ]),
            new CommandStep('Install dependencies', 'composer install --no-interaction --prefer-dist --ignore-platform-reqs'),
            ...$this->bootstrapSteps($definition),
        ];

        // RC-4: a topology that reaches the host must hand each env file only to the services
        // config/pipeline.php names. In this job because every deploy-bearing job needs it, so a
        // violation stops the release before an image is built, let alone synced.
        if ($definition->syncComposeTopology) {
            $steps[] = new CommandStep('Check env file audiences in the compose topology', 'php bin/console pipeline:topology:check');
        }

        // App-declared steps (migrations, contract checks, seed, …) run after deps install and
        // before the test command — this is what lets the generated workflow replace a real ci.yml.
        foreach ($definition->testSteps as $step) {
            $steps[] = new CommandStep($step['name'], $step['run']);
        }

        $steps[] = new CommandStep('Run tests', $definition->testCommand);

        return new Stage(
            id: 'tests',
            displayName: 'Tests',
            kind: StageKind::Test,
            steps: $steps,
            runner: new RunnerSpec(overrideVariable: $definition->runnerVariables->checks),
            permissions: Permissions::readOnly(),
            timeoutMinutes: $definition->defaultTimeoutMinutes,
            services: $definition->testServiceContainers,
        );
    }

    private function staticAnalysisStage(PipelineDefinition $definition): Stage
    {
        return new Stage(
            id: 'analyse',
            displayName: 'Static Analysis',
            kind: StageKind::StaticAnalysis,
            steps: [
                new ActionStep('Checkout', KnownActionFactory::checkout()),
                new ActionStep('Setup PHP', KnownActionFactory::setupPhp(), [
                    'php-version' => $definition->phpVersion,
                    'extensions' => implode(', ', $definition->phpExtensions),
                    'coverage' => 'none',
                ]),
                new CommandStep('Install dependencies', 'composer install --no-interaction --prefer-dist --ignore-platform-reqs'),
                ...$this->bootstrapSteps($definition),
                new CommandStep('Run PHPStan', $this->qualityCommand(
                    $definition->staticAnalysisMode,
                    $definition->analyseCommand,
                    'PHPStan',
                )),
            ],
            needs: ['tests'],
            runner: new RunnerSpec(overrideVariable: $definition->runnerVariables->checks),
            permissions: Permissions::readOnly(),
            timeoutMinutes: $definition->defaultTimeoutMinutes,
        );
    }

    private function agnosticismStage(PipelineDefinition $definition): Stage
    {
        return new Stage(
            id: 'agnosticism',
            displayName: 'Agnosticism Lint',
            kind: StageKind::Agnosticism,
            steps: [
                new ActionStep('Checkout', KnownActionFactory::checkout()),
                new ActionStep('Setup PHP', KnownActionFactory::setupPhp(), [
                    'php-version' => $definition->phpVersion,
                    'extensions' => implode(', ', $definition->phpExtensions),
                    'coverage' => 'none',
                ]),
                new CommandStep('Install dependencies', 'composer install --no-interaction --prefer-dist --ignore-platform-reqs'),
                ...$this->bootstrapSteps($definition),
                new CommandStep('Run agnosticism lint', $this->qualityCommand(
                    $definition->agnosticismMode,
                    './vendor/bin/phpunit --testdox --filter Agnosticism',
                    'Agnosticism lint',
                )),
            ],
            needs: ['tests'],
            runner: new RunnerSpec(overrideVariable: $definition->runnerVariables->checks),
            permissions: Permissions::readOnly(),
            timeoutMinutes: $definition->defaultTimeoutMinutes,
        );
    }

    private function emitsStaticAnalysis(PipelineDefinition $definition): bool
    {
        return $definition->emitStaticAnalysis && $definition->staticAnalysisMode->emits();
    }

    private function emitsAgnosticism(PipelineDefinition $definition): bool
    {
        return $definition->emitAgnosticism && $definition->agnosticismMode->emits();
    }

    /**
     * The shell for a quality stage's command. In `enforce` mode the command runs as-is (fail-closed).
     * In `warn` mode it is guarded on the tool being installed (skip cleanly if absent) and made
     * non-failing (issues surface as GitHub warnings), so an app adopting the tool never ships a red
     * pipeline (G6).
     */
    private function qualityCommand(QualityMode $mode, string $command, string $label): string
    {
        if ($mode !== QualityMode::Warn) {
            return $command;
        }

        $tool = $this->toolBinary($command);

        return sprintf(
            'command -v %1$s >/dev/null 2>&1 || { echo "::warning::%2$s tool (%1$s) not installed — stage skipped"; exit 0; }; '
            . '%3$s || echo "::warning::%2$s reported issues (warn mode; not failing the build)"',
            $tool,
            $label,
            $command,
        );
    }

    /** The executable a command invokes — the first whitespace-delimited token. */
    private function toolBinary(string $command): string
    {
        $trimmed = ltrim($command);
        $spacePos = strpos($trimmed, ' ');

        return $spacePos === false ? $trimmed : substr($trimmed, 0, $spacePos);
    }

    private function buildImageStage(PipelineDefinition $definition): ?Stage
    {
        if (!$definition->hasBuildStage()) {
            return null;
        }

        $repo = $definition->imageRepository;
        \assert($repo !== null);

        $loginProvider = $this->requireLoginProvider($definition->registryProvider);
        $loginContext = new RegistryLoginContext($definition);

        $archScript = new ArchAssertionScript();
        $steps = [];

        $steps[] = new ActionStep('Checkout', KnownActionFactory::checkout());

        array_push($steps, ...$this->builderSteps($definition));

        $steps[] = $loginProvider->loginStep($loginContext);

        $archValue = $definition->targetArch->value;

        $buildWith = [
            'context' => '.',
            'file' => $definition->dockerfilePath,
            'platforms' => $archValue,
            'push' => 'true',
            'provenance' => 'true',
            'sbom' => $definition->emitSbom ? 'true' : 'false',
            'tags' => $repo . ':sha-${{ github.sha }}',
            // Explicit when declared. A Dockerfile that gained an ops stage would otherwise build
            // that stage here — `docker build` with no target builds the LAST one — and ship the
            // deploy toolchain in the serving image, silently undoing the split.
            // Stamp the OCI source labels explicitly.
            //
            // Without these, the image still CARRIES org.opencontainers.image.revision — inherited
            // from whatever base image the Dockerfile builds on — so it advertises a commit from
            // somebody else's repository. That is worse than an absent label: it answers "which
            // commit produced this image" confidently and wrongly, and the answer does not even
            // resolve in the repo you would go looking in. Production was found running an image
            // labelled with a SHA that did not exist in the app repository at all.
            //
            // It matters most for the thing this pipeline already invests in: the images are
            // cosign-signed with SBOM and provenance attached. A signature proves the artifact is
            // unmodified, not that it is the source you think — so provenance that misidentifies
            // its own commit undermines the audit trail it exists to provide.
            'labels' => implode("\n", [
                'org.opencontainers.image.revision=${{ github.sha }}',
                'org.opencontainers.image.source=${{ github.server_url }}/${{ github.repository }}',
                'org.opencontainers.image.version=${{ github.ref_name }}',
                'org.opencontainers.image.created=${{ github.event.repository.updated_at }}',
            ]),
        ];

        if ($definition->serveTarget !== null) {
            $buildWith['target'] = $definition->serveTarget;
        }

        if ($definition->baseImageDigest !== null) {
            // Explicit pin is authoritative.
            $buildWith['build-args'] = 'BASE_IMAGE_DIGEST=' . $definition->baseImageDigest;
        } else {
            // R7-5: auto-resolve the base image digest at build time and pass it through env, so
            // reproducibility is guaranteed without the app hand-maintaining a sha256. The resolver
            // step runs before the build and only warns (non-fatal) if resolution is impossible.
            $steps[] = new CommandStep(
                'Resolve base image digest',
                $this->baseImageDigestResolver->generate($definition->dockerfilePath),
                id: 'basedigest',
            );
            $buildWith['build-args'] = 'BASE_IMAGE_DIGEST=${{ env.BASE_IMAGE_DIGEST }}';
        }

        if ($definition->buildCache) {
            // Cache-only, and deliberately so: it never touches the pushed artifact, which is why
            // it can sit alongside signing, SBOM, provenance and a scan gate without weakening any
            // of them. mode=max keeps intermediate stages too, so the expensive rarely-changing
            // layers (custom runtime binary, PECL extensions) survive between runs and only the
            // dependency/source layers rebuild.
            $buildWith['cache-from'] = 'type=gha';
            $buildWith['cache-to'] = $this->cacheTo($definition, 'type=gha,mode=max');
        }

        $steps[] = new ActionStep(
            'Build and push',
            KnownActionFactory::buildPush(),
            $buildWith,
            id: 'build',
        );

        $digestRef = $repo . '@${{ steps.build.outputs.digest }}';
        $steps[] = new CommandStep(
            'Verify architecture',
            $archScript->generate($digestRef, $definition->targetArch),
            id: 'archcheck',
        );

        $steps[] = new CommandStep(
            'Expose digest',
            'echo "digest=${{ steps.build.outputs.digest }}" >> "$GITHUB_OUTPUT"',
            id: 'image',
        );

        if ($definition->emitSbom) {
            array_push($steps, ...$this->sbomSteps($definition, 'app', $digestRef));
        }

        // G2 — CVE scan gate: fail the build (exit-code 1) if the freshly pushed image carries a
        // fixable HIGH/CRITICAL vulnerability. Scans by digest so the exact artifact that will deploy
        // is what is inspected. `ignore-unfixed` keeps the gate actionable (only vulns with an
        // available fix block the release); flip it off to enforce a stricter posture.
        if ($definition->emitScanGate) {
            $steps[] = new ActionStep(
                'Scan image for vulnerabilities (CVE gate)',
                KnownActionFactory::trivyImageScan(),
                [
                    'image-ref' => $digestRef,
                    'format' => 'table',
                    'exit-code' => '1',
                    'severity' => 'HIGH,CRITICAL',
                    'ignore-unfixed' => 'true',
                    'cache-dir' => self::SCAN_CACHE_DIR,
                ],
            );
        }

        // F2 — keyless supply-chain signing: sign the image by digest with an ephemeral Sigstore/Fulcio
        // certificate bound to THIS workflow's OIDC identity (no long-lived key material), then verify
        // the signature in-place. Because the deploy job pulls the identical digest, a signature that
        // fails to verify here fails the build and the cutover never runs. The certificate identity is
        // this repo+workflow; the issuer is GitHub's OIDC provider.
        if ($definition->emitSign) {
            $identityRegexp = '^${{ github.server_url }}/${{ github.repository }}/';
            $oidcIssuer = 'https://token.actions.githubusercontent.com';

            $steps[] = new ActionStep('Install Cosign', KnownActionFactory::cosignInstaller());
            $steps[] = new CommandStep(
                'Sign image (keyless, Sigstore)',
                sprintf('cosign sign --yes %s', $digestRef),
                id: 'sign',
            );
            $steps[] = new CommandStep(
                'Verify image signature',
                sprintf(
                    'cosign verify --certificate-identity-regexp "%s" --certificate-oidc-issuer "%s" %s',
                    $identityRegexp,
                    $oidcIssuer,
                    $digestRef,
                ),
                id: 'verify',
            );
        }

        // ── Deploy-ops image ───────────────────────────────────────────────────────────────────
        // A sibling artifact in the same repository, built from the ops stage: the serving image
        // plus the docker CLI the cutover one-shots shell out to. Published as `:sha-<sha>-ops`, so
        // no second repository, no second credential, and the same retention.
        //
        // It is signed and verified exactly like the serving image — the deploy runs console
        // commands out of it against production data, so an unverified ops image would be a hole
        // straight through the supply chain the serving image is carefully protected by.
        //
        // Its scan runs under its own ignore policy. The deploy toolchain is a pile of Go binaries
        // that attract every Go stdlib CVE, and holding a short-lived container that is unreachable
        // from the internet to the same bar as the request-serving image is what forced the serving
        // gate to be waived in the first place.
        if ($definition->opsTarget !== null) {
            $opsTag = $repo . ':sha-${{ github.sha }}-ops';

            $opsWith = $buildWith;
            $opsWith['target'] = $definition->opsTarget;
            $opsWith['tags'] = $opsTag;
            // Never SBOM/provenance the ops image: it is not the artifact that serves anybody, and
            // attaching them doubles the attestation surface for no consumer.
            $opsWith['sbom'] = 'false';
            $opsWith['provenance'] = 'false';
            if ($definition->buildCache) {
                // Its own scope, for the reason the auxiliary images have theirs: both builds writing the default
                // one means each run keeps only the last writer's index, so the stages the other build needs are
                // rebuilt every time. It still reads the serving scope, whose layers it is built on.
                $opsWith['cache-from'] = "type=gha\ntype=gha,scope=ops";
                $opsWith['cache-to'] = $this->cacheTo($definition, 'type=gha,scope=ops,mode=max');
            }

            $steps[] = new ActionStep('Build and push deploy-ops image', KnownActionFactory::buildPush(), $opsWith, id: 'buildops');

            $opsDigestRef = $repo . '@${{ steps.buildops.outputs.digest }}';

            $steps[] = new CommandStep(
                'Expose deploy-ops digest',
                'echo "opsdigest=${{ steps.buildops.outputs.digest }}" >> "$GITHUB_OUTPUT"',
                id: 'opsimage',
            );

            if ($definition->emitScanGate) {
                $opsScan = [
                    'image-ref' => $opsDigestRef,
                    'format' => 'table',
                    'exit-code' => '1',
                    'severity' => 'HIGH,CRITICAL',
                    'ignore-unfixed' => 'true',
                    'cache-dir' => self::SCAN_CACHE_DIR,
                ];
                if ($definition->opsScanIgnoreFile !== null) {
                    $opsScan['trivyignores'] = $definition->opsScanIgnoreFile;
                }
                $steps[] = new ActionStep(
                    'Scan deploy-ops image for vulnerabilities (CVE gate)',
                    KnownActionFactory::trivyImageScan(),
                    $opsScan,
                );
            }

            if ($definition->emitSign) {
                $steps[] = new CommandStep(
                    'Sign deploy-ops image (keyless, Sigstore)',
                    sprintf('cosign sign --yes %s', $opsDigestRef),
                    id: 'signops',
                );
                $steps[] = new CommandStep(
                    'Verify deploy-ops image signature',
                    sprintf(
                        'cosign verify --certificate-identity-regexp "%s" --certificate-oidc-issuer "%s" %s',
                        '^${{ github.server_url }}/${{ github.repository }}/',
                        'https://token.actions.githubusercontent.com',
                        $opsDigestRef,
                    ),
                    id: 'verifyops',
                );
            }
        }

        // ── Auxiliary images (RC-9) ─────────────────────────────────────────────────────────────
        // Long-running siblings built FROM the exact serving digest (e.g. the backup/scheduler sidecar),
        // published as `:sha-<sha>-<name>` in the same repository — no second registry account or
        // credential. They carry the release's code AND their own privileges (the sidecar holds the backup
        // key), so they get every gate the serving image gets: SBOM, CVE gate (own ignore file only when
        // declared), keyless signature verified in place. The deploy verifies each again before release.
        $auxiliaryOutputs = [];
        foreach ($definition->auxiliaryImages as $auxiliary) {
            $name = $auxiliary->name->value;
            $output = $auxiliary->name->outputName();
            $auxWith = $buildWith;
            unset($auxWith['target']);
            $auxWith['file'] = $auxiliary->dockerfile->value;
            $auxWith['tags'] = sprintf('%s:sha-${{ github.sha }}-%s', $repo, $name);
            $auxWith['build-args'] = sprintf('%s=%s', $auxiliary->releaseImageArg, $digestRef);
            if ($definition->buildCache) {
                // Its own cache scope. A different Dockerfile writing mode=max into the serving image's default
                // scope replaces that scope's index on every run, so the serving build would miss its cache
                // (the custom runtime binary and PECL extensions) and recompile for minutes each deploy.
                $auxWith['cache-from'] = sprintf('type=gha,scope=aux-%s', $name);
                $auxWith['cache-to'] = $this->cacheTo($definition, sprintf('type=gha,scope=aux-%s,mode=max', $name));
            }

            $steps[] = new ActionStep(sprintf('Build and push %s image', $name), KnownActionFactory::buildPush(), $auxWith, id: 'build' . $output);

            $auxDigestRef = sprintf('%s@${{ steps.build%s.outputs.digest }}', $repo, $output);
            $steps[] = new CommandStep(
                sprintf('Expose %s image digest', $name),
                sprintf('echo "digest=${{ steps.build%s.outputs.digest }}" >> "$GITHUB_OUTPUT"', $output),
                id: $output,
            );
            $auxiliaryOutputs[$output] = sprintf('${{ steps.%s.outputs.digest }}', $output);

            if ($definition->emitSbom) {
                array_push($steps, ...$this->sbomSteps($definition, $name, $auxDigestRef));
            }

            // The definition refuses an auxiliary image without the scan gate and signing, so both are
            // unconditional here.
            $auxScan = [
                'image-ref' => $auxDigestRef,
                'format' => 'table',
                'exit-code' => '1',
                'severity' => 'HIGH,CRITICAL',
                'ignore-unfixed' => 'true',
                'cache-dir' => self::SCAN_CACHE_DIR,
            ];
            if ($auxiliary->scanIgnoreFile !== null) {
                $auxScan['trivyignores'] = $auxiliary->scanIgnoreFile;
            }
            $steps[] = new ActionStep(sprintf('Scan %s image for vulnerabilities (CVE gate)', $name), KnownActionFactory::trivyImageScan(), $auxScan);

            $steps[] = new CommandStep(sprintf('Sign %s image (keyless, Sigstore)', $name), sprintf('cosign sign --yes %s', $auxDigestRef), id: 'sign' . $output);
            $steps[] = new CommandStep(
                sprintf('Verify %s image signature', $name),
                sprintf(
                    'cosign verify --certificate-identity-regexp "%s" --certificate-oidc-issuer "%s" %s',
                    '^${{ github.server_url }}/${{ github.repository }}/',
                    'https://token.actions.githubusercontent.com',
                    $auxDigestRef,
                ),
                id: 'verify' . $output,
            );
        }

        $semverTagStep = new CommandStep(
            'Tag with release version',
            "docker buildx imagetools create --tag {$repo}:\${{ github.ref_name }} {$digestRef}",
            condition: "github.ref_type == 'tag'",
        );
        $steps[] = $semverTagStep;

        $runner = $this->imageRunner($definition);

        $basePermissions = new Permissions([
            new Permission(PermissionScope::Contents, PermissionAccess::Read),
        ]);

        $permissions = $basePermissions->merge($loginProvider->requiredPermissions());

        // id-token: write is needed either for OIDC registry/deploy federation OR for keyless Cosign
        // signing (Fulcio exchanges the workflow's OIDC token for a short-lived signing certificate).
        if ($definition->oidc || $definition->emitSign) {
            $permissions = $permissions->with(
                new Permission(PermissionScope::IdToken, PermissionAccess::Write),
            );
        }

        return new Stage(
            id: 'build',
            displayName: 'Build & Push Image',
            kind: StageKind::Build,
            steps: $steps,
            needs: $this->qualityStageIds($definition),
            runner: $runner,
            permissions: $permissions,
            timeoutMinutes: $definition->defaultTimeoutMinutes,
            outputs: [
                'image' => '${{ steps.image.outputs.digest }}',
                ...($definition->opsTarget !== null ? ['opsimage' => '${{ steps.opsimage.outputs.opsdigest }}'] : []),
                ...$auxiliaryOutputs,
            ],
            condition: $this->pushToDeploymentBranchCondition($definition) . " || github.ref_type == 'tag'",
        );
    }

    private function imageRunner(PipelineDefinition $definition): RunnerSpec
    {
        $override = $definition->runnerVariables->build;

        return $definition->buildMode === BuildMode::Native
            // Guaranteed non-null by PipelineDefinition's constructor invariant (native build stage
            // ⇒ explicit runner label); the throw only guards against an unexpected refactor.
            ? new RunnerSpec(
                label: $definition->nativeRunnerLabel
                    ?? throw new \LogicException('Native image build reached without a runner label.'),
                archHint: $definition->targetArch->value,
                overrideVariable: $override,
            )
            : new RunnerSpec(label: 'ubuntu-latest', overrideVariable: $override);
    }

    /** @return list<ActionStep> */
    private function builderSteps(PipelineDefinition $definition): array
    {
        $movable = $definition->runnerVariables->build !== null;

        // A runner of the app's own keeps the builder's state between runs (its layer cache); on a hosted
        // runner there is nothing to keep and both inputs are harmless.
        $steps = [new ActionStep(
            'Set up Docker Buildx',
            KnownActionFactory::setupBuildx(),
            $movable ? ['name' => 'pipeline', 'keep-state' => 'true'] : [],
        )];

        if ($definition->buildMode === BuildMode::BuildxQemu) {
            $steps[] = new ActionStep('Set up QEMU', KnownActionFactory::setupQemu());
        } elseif ($movable) {
            // Moved to a runner of another architecture, a native build has to emulate its target.
            $steps[] = new ActionStep(
                'Set up QEMU',
                KnownActionFactory::setupQemu(),
                condition: sprintf("runner.arch != '%s'", $definition->targetArch === Arch::Arm64 ? 'ARM64' : 'X64'),
            );
        }

        return $steps;
    }

    /**
     * Only hosted runners write the shared cache. A runner of the app's own keeps its layers in the builder,
     * and uploading gigabytes of them over its own connection would take longer than the build.
     */
    private function cacheTo(PipelineDefinition $definition, string $destination): string
    {
        return $definition->runnerVariables->build === null
            ? $destination
            : sprintf("\${{ runner.environment == 'github-hosted' && '%s' || '' }}", $destination);
    }

    /**
     * Keep the SBOM BuildKit attached to the image as a file of the run. It is read back from the registry by
     * digest, so what is kept is the inventory that ships with the image, not a second scan of it: scanning
     * again pulled every image back and catalogued it for a minute each. An image without one fails here.
     *
     * @return list<ActionStep|CommandStep>
     */
    private function sbomSteps(PipelineDefinition $definition, string $name, string $digestRef): array
    {
        return [
            new CommandStep(
                sprintf('Read %s image SBOM', $name),
                implode("\n", [
                    'set -euo pipefail',
                    sprintf('SBOM="$RUNNER_TEMP/sbom-%s.spdx.json"', $name),
                    sprintf("docker buildx imagetools inspect %s --format '{{json .SBOM.SPDX}}' > \"\$SBOM\"", $digestRef),
                    'jq -e \'(.spdxVersion | startswith("SPDX-")) and (.packages | length > 0)\' "$SBOM" > /dev/null \\',
                    sprintf('  || { echo "::error::The %s image carries no SBOM."; exit 1; }', $name),
                ]),
            ),
            new ActionStep(
                sprintf('Keep %s image SBOM', $name),
                KnownActionFactory::uploadArtifact(),
                [
                    'name' => sprintf('sbom-%s.spdx.json', $name),
                    'path' => sprintf('${{ runner.temp }}/sbom-%s.spdx.json', $name),
                    'if-no-files-found' => 'error',
                ],
                continueOnError: $definition->sbomContinueOnError,
            ),
        ];
    }

    private function requireLoginProvider(string $providerKey): CiRegistryLoginProviderInterface
    {
        if ($this->loginProviders === null) {
            throw new \LogicException(
                'PipelineBuilder requires a CiRegistryLoginProviderRegistry to build image stages. ' .
                'Wire one via the constructor or use PipelineExtension.'
            );
        }

        return $this->loginProviders->provider($providerKey);
    }

    private function deployStage(PipelineDefinition $definition): Stage
    {
        $hasBuild = $definition->hasBuildStage();

        return $hasBuild
            ? $this->deployInImageStage($definition)
            : $this->deployOnRunnerStage($definition);
    }

    /**
     * Deploy-on-target: the runner opens SSH to the VPS and runs record-manifest + provision +
     * doctor + deploy INSIDE the built image **on the VPS**, attached to the app's Docker network
     * (G1 + B9). The commands reach the production release-ledger DB by construction, and the
     * arm64-native image runs on the arm64 host — never `docker run` on the amd64 runner.
     *
     * Posture: ssh-key (oidc:false) authenticates with `secrets.VORTOS_DEPLOY_SSH_KEY` and forwards
     * the age KEK; OIDC (default) federates a short-lived SSH certificate from the runner's id-token
     * against a configurable CA (non-secret `vars.*`) — preserving the zero-standing-secret invariant.
     */
    private function deployInImageStage(PipelineDefinition $definition): Stage
    {
        $repo = $definition->imageRepository;
        \assert($repo !== null);

        $digestExpr = '${{ needs.build.outputs.image }}';
        $imageRef = $repo . '@' . $digestExpr;
        $envExpr = '${{ matrix.environment }}';

        $opsImageRef = $definition->opsTarget !== null
            ? $repo . '@${{ needs.build.outputs.opsimage }}'
            : null;

        $remoteScript = (new RemoteDeployScript())->build($definition, $imageRef, $repo, $digestExpr, $envExpr, $opsImageRef);

        $steps = [
            new ActionStep('Checkout', KnownActionFactory::checkout()),
        ];

        if ($definition->emitSign && $definition->verifySignatureBeforeRelease) {
            $steps[] = new ActionStep('Install Cosign', KnownActionFactory::cosignInstaller());

            // cosign reads the signature as an ordinary tag (…​.sig) from the SAME repository. For a
            // private one that needs a login ON THE RUNNER — any registry login inside the deploy's
            // SSH session happens on the target and does nothing for a cosign running here, so
            // without this the verify dies with "UNAUTHORIZED: authentication required".
            $steps[] = $this->requireLoginProvider($definition->registryProvider)
                ->loginStep(new RegistryLoginContext($definition));

            $steps[] = new CommandStep(
                'Verify the image signature before releasing it',
                sprintf(
                    'cosign verify --certificate-identity-regexp "%s" --certificate-oidc-issuer "%s" %s',
                    '^${{ github.server_url }}/${{ github.repository }}/',
                    'https://token.actions.githubusercontent.com',
                    $imageRef,
                ),
            );

            // The ops image runs console commands against production data — migrations, seeds,
            // the cutover itself. Verifying only the serving image would leave the artifact with
            // the most dangerous reach as the one nobody checked.
            // RC-5: a pinned image is trusted only through its signature — its digest is committed and nothing
            // rebuilds it at release — so every application-repository digest the topology references is
            // verified here, read from the checked-out topology itself so the list can never drift from what
            // runs. Finding none while pinned images are declared fails rather than verifying nothing.
            if ($definition->pinnedImages !== []) {
                $pattern = str_replace('.', '\.', $repo) . '@sha256:[a-f0-9]{64}';
                $steps[] = new CommandStep(
                    'Verify every pinned image the topology runs before releasing it',
                    sprintf(
                        "refs=\"\$(grep -oE '%s' %s | sort -u)\"\n"
                        . "if [ -z \"\$refs\" ]; then echo \"::error::pinned images are declared but %s references no %s digest\"; exit 1; fi\n"
                        . "for ref in \$refs; do cosign verify --certificate-identity-regexp \"%s\" --certificate-oidc-issuer \"%s\" \"\$ref\"; done",
                        $pattern,
                        $definition->composeTopologyPath,
                        $definition->composeTopologyPath,
                        $repo,
                        \Vortos\Pipeline\Model\PinnedImage::signerIdentityRegexp(),
                        'https://token.actions.githubusercontent.com',
                    ),
                );
            }

            // RC-9: an auxiliary image runs long-lived with its own privileges (the backup sidecar holds the
            // backup key), so it is verified at release time exactly like the images above.
            foreach ($definition->auxiliaryImages as $auxiliary) {
                $steps[] = new CommandStep(
                    sprintf('Verify the %s image signature before releasing it', $auxiliary->name->value),
                    sprintf(
                        'cosign verify --certificate-identity-regexp "%s" --certificate-oidc-issuer "%s" %s@${{ needs.build.outputs.%s }}',
                        '^${{ github.server_url }}/${{ github.repository }}/',
                        'https://token.actions.githubusercontent.com',
                        $repo,
                        $auxiliary->name->outputName(),
                    ),
                );
            }

            if ($opsImageRef !== null) {
                $steps[] = new CommandStep(
                    'Verify the deploy-ops image signature before releasing it',
                    sprintf(
                        'cosign verify --certificate-identity-regexp "%s" --certificate-oidc-issuer "%s" %s',
                        '^${{ github.server_url }}/${{ github.repository }}/',
                        'https://token.actions.githubusercontent.com',
                        $opsImageRef,
                    ),
                );
            }
        }

        $steps[] = $this->sshSetupStep($definition);
        $steps[] = new CommandStep('Deploy on target over SSH', $this->sshInvocation($remoteScript));

        return new Stage(
            id: 'deploy',
            displayName: 'Deploy',
            kind: StageKind::Deploy,
            steps: $steps,
            needs: [...$this->qualityStageIds($definition), 'build'],
            // The runner only runs an ssh client; it never `docker run`s the arm64 image (B9).
            runner: new RunnerSpec(overrideVariable: $definition->runnerVariables->deploy),
            permissions: $this->deployPermissions($definition),
            environment: '${{ matrix.environment }}',
            timeoutMinutes: $definition->defaultTimeoutMinutes,
            matrix: $this->environmentMatrix($definition),
            condition: $this->pushToDeploymentBranchCondition($definition),
            env: $this->deployConnectionEnv(),
        );
    }

    /**
     * Posture-aware SSH credential setup on the runner. ssh-key posture materialises a 0600 private
     * key from the single CI secret plus a strict known_hosts; OIDC posture federates a short-lived
     * certificate from the id-token against a configurable CA — referencing only non-secret `vars.*`
     * so the zero-standing-secret invariant holds.
     */
    private function sshSetupStep(PipelineDefinition $definition): CommandStep
    {
        if ($definition->oidc) {
            $run = <<<'SH'
                mkdir -p ~/.ssh && chmod 700 ~/.ssh
                printf '%s\n' "${{ vars.VORTOS_DEPLOY_KNOWN_HOSTS }}" > ~/.ssh/known_hosts && chmod 600 ~/.ssh/known_hosts
                # OIDC federation: exchange the runner id-token for a short-lived SSH certificate.
                # Zero standing secrets — the CA endpoint and principals are non-secret vars.
                ID_TOKEN="$(curl -sS -H "Authorization: bearer $ACTIONS_ID_TOKEN_REQUEST_TOKEN" \
                  "$ACTIONS_ID_TOKEN_REQUEST_URL&audience=${{ vars.VORTOS_SSH_CA_AUDIENCE }}" | jq -r '.value')"
                ssh-keygen -q -t ed25519 -N '' -f ~/.ssh/vortos_deploy
                curl -sS -X POST "${{ vars.VORTOS_SSH_CA_URL }}" \
                  -H "Authorization: Bearer $ID_TOKEN" \
                  --data-binary @~/.ssh/vortos_deploy.pub > ~/.ssh/vortos_deploy-cert.pub
                chmod 600 ~/.ssh/vortos_deploy-cert.pub
                SH;
        } else {
            $run = <<<'SH'
                mkdir -p ~/.ssh && chmod 700 ~/.ssh
                printf '%s\n' "${{ secrets.VORTOS_DEPLOY_SSH_KEY }}" > ~/.ssh/vortos_deploy && chmod 600 ~/.ssh/vortos_deploy
                printf '%s\n' "${{ vars.VORTOS_DEPLOY_KNOWN_HOSTS }}" > ~/.ssh/known_hosts && chmod 600 ~/.ssh/known_hosts
                SH;
        }

        return new CommandStep('Set up SSH to the deploy target', $run);
    }

    /**
     * Wrap the remote deploy script in a strict-host-key SSH invocation, piping it to `bash -s` on
     * the VPS via a quoted heredoc. GitHub expands every `${{ … }}` before bash runs, so the script
     * shipped over the channel is fully resolved; the quoted delimiter stops the runner shell from
     * re-expanding it.
     */
    private function sshInvocation(string $remoteScript): string
    {
        // ServerAliveInterval is not optional here.
        //
        // A deploy runs long, mostly-silent steps over ONE ssh session — migrations, provisioning,
        // the health gate, cache warmup. Cache warmup alone can sit quiet for minutes. With no
        // keepalive, an idle NAT/firewall hop between the runner and the box drops the connection
        // and ssh exits 255 with `client_loop: send disconnect: Broken pipe`, failing a deploy that
        // was doing nothing wrong. Observed mid-warmup after ~4 minutes of silence.
        //
        // The failure is also ambiguous in the worst way: the remote script may have completed,
        // partially completed, or not run at all, and the transport cannot say which. Keeping the
        // channel alive removes an entire class of false deploy failures whose blast radius is
        // "someone has to go and find out what actually happened on the box".
        $ssh = 'ssh -i ~/.ssh/vortos_deploy '
            . '-o StrictHostKeyChecking=yes -o UserKnownHostsFile=~/.ssh/known_hosts '
            . '-o ServerAliveInterval=30 -o ServerAliveCountMax=20 '
            . '-p "${VORTOS_DEPLOY_PORT:-22}" "${VORTOS_DEPLOY_USER:-deploy}@${VORTOS_DEPLOY_HOST}"';

        return $ssh . " 'bash -euo pipefail -s' <<'VORTOS_REMOTE'\n" . rtrim($remoteScript, "\n") . "\nVORTOS_REMOTE\n";
    }

    /**
     * Deploy connection coordinates, sourced from the per-environment GitHub `vars.*` context.
     * The deploy job binds `environment: ${{ matrix.environment }}`, so GitHub overlays
     * environment-scoped variables onto repository variables — giving a distinct host/user/port
     * per target environment with zero standing secrets. These are non-secret coordinates, so
     * they live in `vars` (not `secrets`), preserving the OIDC zero-standing-secret invariant.
     * User and port may be left unset upstream; the runtime supplies deploy/22 defaults when the
     * forwarded value is empty (Deploy\...\DeployExtension).
     *
     * @return array<string, string>
     */
    private function deployConnectionEnv(): array
    {
        return [
            'VORTOS_DEPLOY_HOST' => '${{ vars.VORTOS_DEPLOY_HOST }}',
            'VORTOS_DEPLOY_USER' => '${{ vars.VORTOS_DEPLOY_USER }}',
            'VORTOS_DEPLOY_PORT' => '${{ vars.VORTOS_DEPLOY_PORT }}',
        ];
    }

    /**
     * Degenerate path when no image is built (no imageRepository): run on the runner.
     * Without a build there is no image to deploy-in-image, so this exists only so a
     * pipeline without a build stage still emits a coherent (if minimal) deploy job.
     */
    private function deployOnRunnerStage(PipelineDefinition $definition): Stage
    {
        $steps = [
            new ActionStep('Checkout', KnownActionFactory::checkout()),
            new ActionStep('Setup PHP', KnownActionFactory::setupPhp(), [
                'php-version' => $definition->phpVersion,
                'extensions' => implode(', ', $definition->phpExtensions),
                'coverage' => 'none',
            ]),
            new CommandStep('Install dependencies', 'composer install --no-interaction --prefer-dist --ignore-platform-reqs'),
            // R8-9 (B3): destructive/undeclared-DDL gate before the deploy doctor and the deploy itself.
            new CommandStep(
                'Analyze pending migrations (destructive-DDL gate)',
                'php bin/console vortos:migrate:analyze --json',
            ),
            new CommandStep(
                'Run deploy doctor',
                'php bin/console deploy:doctor --env=${{ matrix.environment }} --json',
                env: ['VORTOS_AGE_IDENTITY' => '${{ secrets.VORTOS_AGE_IDENTITY }}'],
            ),
            new CommandStep(
                'Deploy',
                'php bin/console deploy --env=${{ matrix.environment }} --yes --json',
                env: ['VORTOS_AGE_IDENTITY' => '${{ secrets.VORTOS_AGE_IDENTITY }}'],
            ),
        ];

        return new Stage(
            id: 'deploy',
            displayName: 'Deploy',
            kind: StageKind::Deploy,
            steps: $steps,
            needs: $this->qualityStageIds($definition),
            runner: new RunnerSpec(),
            permissions: $this->deployPermissions($definition),
            environment: '${{ matrix.environment }}',
            timeoutMinutes: $definition->defaultTimeoutMinutes,
            matrix: $this->environmentMatrix($definition),
            condition: $this->pushToDeploymentBranchCondition($definition),
            env: $this->deployConnectionEnv(),
        );
    }

    /**
     * Deploy job permissions: read contents, and — only when the deploy credential
     * federates via OIDC (e.g. ssh-ca-oidc) — request an id-token so the runner can mint
     * a short-lived credential. Without this, OIDC deploy is impossible from the workflow.
     */
    private function deployPermissions(PipelineDefinition $definition): Permissions
    {
        $permissions = new Permissions([
            new Permission(PermissionScope::Contents, PermissionAccess::Read),
        ]);

        if ($definition->oidc) {
            $permissions = $permissions->with(
                new Permission(PermissionScope::IdToken, PermissionAccess::Write),
            );
        }

        return $permissions;
    }

    private function environmentMatrix(PipelineDefinition $definition): Matrix
    {
        // Scalar axis: `matrix.environment: [production, staging]`, referenced as the scalar
        // `${{ matrix.environment }}` throughout the deploy job. Emitting objects here
        // (`[{environment: production}]`) while referencing a scalar is what made GitHub resolve a
        // stringified object and fail to initialise the deploy job (B8).
        return new Matrix(
            axisName: 'environment',
            values: $definition->environments,
        );
    }

    /**
     * @param list<SplitPackage> $splitPackages
     * @return list<Stage>
     */
    private function buildSplitStages(PipelineDefinition $definition, array $splitPackages): array
    {
        if ($splitPackages === []) {
            return [];
        }

        $needs = ['tests'];

        return [new Stage(
            id: 'split',
            displayName: 'Monorepo Split',
            kind: StageKind::Split,
            steps: [
                new ActionStep('Checkout', KnownActionFactory::checkout(), [
                    'fetch-depth' => '0',
                ]),
                new ActionStep('Split', KnownActionFactory::monorepoSplit(), [
                    'package_directory' => '${{ matrix.package.local_path }}',
                    'repository_organization' => 'Vortos',
                    'repository_name' => '${{ matrix.package.split_repository }}',
                    'user_name' => 'Sachintha De Silva',
                    'user_email' => 'yslaksura@gmail.com',
                    'tag' => '${{ github.ref_type == \'tag\' && github.ref_name || \'\' }}',
                    'branch' => sprintf('${{ github.ref_type == \'branch\' && github.ref_name || \'%s\' }}', $definition->deploymentBranch),
                ]),
            ],
            needs: $needs,
            runner: new RunnerSpec(),
            permissions: new Permissions([
                new Permission(PermissionScope::Contents, PermissionAccess::Read),
            ]),
            matrix: new Matrix(
                axisName: 'package',
                values: array_map(
                    static fn (SplitPackage $p): array => $p->toArray(),
                    $splitPackages,
                ),
                failFast: false,
            ),
            condition: $definition->releaseTrigger === ReleaseTrigger::Tag
                ? "github.ref_type == 'tag'"
                : sprintf("github.ref == 'refs/heads/%s' || github.ref_type == 'tag'", $definition->deploymentBranch),
        )];
    }

    /** @return list<Trigger> */
    private function buildTriggers(PipelineDefinition $definition): array
    {
        // Tag-only releases must not carry a branch trigger: if the `on:` block matches a branch
        // while the deploy job's condition matches only tags, the workflow runs and deploys
        // nothing, reporting success. Both sides derive from the same declared mode.
        $triggers = [
            $definition->releaseTrigger === ReleaseTrigger::Tag
                ? new Trigger(TriggerEvent::Push, tags: ['*'])
                : new Trigger(TriggerEvent::Push, branches: [$definition->deploymentBranch], tags: ['*']),
        ];

        if ($definition->releaseTrigger->includesPullRequests()) {
            $triggers[] = new Trigger(TriggerEvent::PullRequest);
        }

        return $triggers;
    }

    /** A push to the configured deployment branch (B3). */
    /**
     * The condition a deploy-bearing job carries, derived from the declared release trigger.
     *
     * One source of truth so this can never disagree with the emitted `on:` block. When they did
     * disagree the workflow ran on a tag and then skipped its deploy job — a green run that shipped
     * nothing.
     */
    private function pushToDeploymentBranchCondition(PipelineDefinition $definition): string
    {
        return $definition->releaseTrigger->jobCondition($definition->deploymentBranch);
    }

    /**
     * The upstream quality jobs a build/deploy job must wait on. `analyse` and `agnosticism` are
     * only listed when actually emitted (G6) — otherwise the generated workflow would `needs:` a
     * job that does not exist and refuse to run.
     *
     * @return list<string>
     */
    private function qualityStageIds(PipelineDefinition $definition): array
    {
        $ids = ['tests'];
        if ($this->emitsStaticAnalysis($definition)) {
            $ids[] = 'analyse';
        }
        if ($this->emitsAgnosticism($definition)) {
            $ids[] = 'agnosticism';
        }

        return $ids;
    }
}
