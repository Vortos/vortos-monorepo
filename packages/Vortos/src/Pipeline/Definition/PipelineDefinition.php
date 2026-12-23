<?php

declare(strict_types=1);

namespace Vortos\Pipeline\Definition;

use Vortos\Pipeline\Model\DockerNetwork;
use Vortos\Pipeline\Model\ReleaseTrigger;

use Vortos\Foundation\Deploy\DeployPosture;
use Vortos\Pipeline\Model\AuxiliaryImage;
use Vortos\Pipeline\Model\BuildMode;
use Vortos\Pipeline\Model\HostSystemBind;
use Vortos\Pipeline\Model\RootOfTrustEnvFile;
use Vortos\Pipeline\Model\RunnerVariables;
use Vortos\Pipeline\Model\SealedServiceEnv;
use Vortos\Pipeline\Model\ServiceContainer;
use Vortos\Pipeline\Model\SplitPackage;
use Vortos\Pipeline\Model\SyncedHostPath;
use Vortos\Release\Manifest\Arch;

final readonly class PipelineDefinition
{
    public bool $oidc;

    /**
     * @param list<SealedServiceEnv>   $sealedServiceEnvs
     * @param list<RootOfTrustEnvFile> $rootOfTrustEnvFiles
     * @param list<\Vortos\Pipeline\Model\SealedToolingEnv> $sealedToolingEnvs
     * @param list<\Vortos\Pipeline\Model\DerivedServiceEnv> $derivedServiceEnvs
     * @param list<SyncedHostPath>     $syncedHostPaths
     * @param list<HostSystemBind>     $hostSystemBinds
     * @param list<AuxiliaryImage>     $auxiliaryImages
     * @param list<\Vortos\Pipeline\Model\PinnedImage> $pinnedImages
     * @param list<string>           $phpExtensions
     * @param list<string>           $environments
     * @param list<SplitPackage>     $splitPackageOverrides
     * @param list<ServiceContainer> $testServiceContainers CI sidecars for the test job (db/redis/kafka)
     * @param list<array{name: string, run: string}> $testSteps extra shell steps injected into the test job
     *                                                          (migrations, contract checks, …), after deps install
     * @param list<array{name: string, run: string}> $bootstrapSteps shell steps injected into EVERY
     *                    container-booting job (test, static-analysis, agnosticism) after deps install and
     *                    before the stage command — e.g. `cp .env.example .env` so the DI container can
     *                    compile `%env()%` references. This is what lets the generated CI replace a real ci.yml.
     * @param list<string>           $preCutoverCommands
     * @param list<string>           $runtimeEnvFiles
     * @param list<string>           $runtimeFileSecretDirs
     */
    public function __construct(
        public string $emitter = 'github',
        public string $phpVersion = '8.5',
        public ?string $nodeVersion = null,
        public array $phpExtensions = ['redis'],
        public array $environments = ['production'],
        public bool $benchmark = false,
        public bool $uiBuild = false,
        public ?string $uiBuildPath = null,
        public array $splitPackageOverrides = [],
        public int $defaultTimeoutMinutes = 30,
        public Arch $targetArch = Arch::Arm64,
        public ?string $imageRepository = null,
        public BuildMode $buildMode = BuildMode::Native,
        public ?string $nativeRunnerLabel = null,
        ?bool $oidc = null,
        // ── Deploy posture (GAP-H) ──
        // The credential posture the deploy job runs under. The OIDC default derives from THIS
        // (keyless only for ssh-ca-oidc), not from whether an image repository is set. Null = unknown
        // / custom credential ⇒ oidc defaults conservatively to false unless set explicitly.
        public ?DeployPosture $posture = null,
        public ?string $baseImageDigest = null,
        public bool $emitSbom = true,
        public bool $sbomContinueOnError = false,
        public bool $syncComposeTopology = false,
        public bool $syncComposeTopologyApply = false,
        public string $dockerfilePath = 'Dockerfile',
        /**
         * Dockerfile stage that produces the SERVING image — the one the cutover runs as
         * app/worker. Null builds the Dockerfile's default (last) stage, which is the historical
         * behaviour and correct for a single-image app.
         *
         * Set this whenever {@see $opsTarget} is set: adding a later stage to a Dockerfile silently
         * moves the default target, so leaving this null would ship the ops stage as the serving
         * image — the exact thing the split exists to prevent.
         */
        public ?string $serveTarget = null,
        /**
         * Dockerfile stage that produces the DEPLOY-OPS image, published as a sibling
         * `:sha-<sha>-ops` tag in the same repository.
         *
         * Deploy one-shots need a docker CLI in the image to drive the cutover; the long-running
         * app and worker never invoke one. Building them as one image means the internet-facing
         * container permanently carries the docker CLI and compose plugin, and every Go stdlib CVE
         * published against those binaries fails the scan gate for the serving image — a gate that
         * is supposed to describe the request-serving attack surface.
         *
         * Null keeps the single-image behaviour: one artifact serves traffic and runs the one-shots.
         */
        public ?string $opsTarget = null,
        /**
         * Trivy ignore file applied to the OPS image scan only.
         *
         * The serving image is deliberately given no ignore file: once the deploy toolchain is out
         * of it, a finding there is a real finding. The ops image is short-lived, runs only during a
         * cutover and is not reachable from the internet, so its toolchain findings are reviewed
         * under their own policy rather than the serving image's.
         */
        public ?string $opsScanIgnoreFile = null,
        public bool $emitScanGate = false,
        public bool $emitSign = false,
        /**
         * Emit a BuildKit layer cache (`cache-from`/`cache-to: type=gha`) on the build step.
         *
         * Cache-only: it changes nothing about the pushed artifact, so signing, SBOM, provenance
         * and any scan gate behave identically with it on or off. It exists because compiling a
         * custom runtime binary and PECL extensions on every push is most of the build — one app
         * measured 12 minutes down to 3. Apps that hand-patched this into the generated workflow
         * had it silently deleted by the next `pipeline:generate --force`.
         */
        public bool $buildCache = false,
        /**
         * Re-verify the image signature in the job that actually releases it.
         *
         * The build job already signs and verifies, and deploy depends on build, so an unsigned
         * image cannot reach the release job — that is the primary gate. This is a second one that
         * re-establishes the signature at release time against the exact digest about to ship,
         * rather than trusting that an earlier job in the same run checked something.
         *
         * Runs on the runner, not the target: deploys pull by immutable digest, so there is nothing
         * cosign could tell the production host that it cannot be told here — and shipping a cosign
         * binary into a deliberately slimmed runtime image buys no extra assurance.
         *
         * Requires emitSign, since there is no signature to verify without it.
         */
        public bool $verifySignatureBeforeRelease = false,
        public string $registryProvider = 'ghcr',
        // ── Workflow file targeting (upstream P1-4) ──
        public string $workflowFilename = 'ci.yml',
        public ?string $workflowName = null,
        // ── Test / static-analysis stage configuration (upstream P1-3) ──
        public string $testCommand = './vendor/bin/phpunit --testdox',
        public string $analyseCommand = './vendor/bin/phpstan analyse',
        public array $testServiceContainers = [],
        public array $testSteps = [],
        // ── Deploy/trigger branch (B3) ──
        public string $deploymentBranch = 'main',
        /**
         * What causes a release. Drives BOTH the `on:` block and every deploy-bearing job's `if:`,
         * so the two cannot disagree — a workflow whose trigger matched a tag while its job
         * condition did not ran and deployed nothing while reporting success.
         */
        public ReleaseTrigger $releaseTrigger = ReleaseTrigger::Branch,
        // ── Deploy-on-target coordinates (G1) ──
        public string $remoteDeployDir = '/opt/vortos',
        public string $appNetwork = 'vortos-net',
        /**
         * Networks besides the app network that the deploy creates when missing, and joins its
         * one-shots to where declared — the Docker API proxy's and the edge admin's, kept apart from
         * the app network so the app, the edge and the datastores cannot reach them.
         *
         * @var list<DockerNetwork>
         */
        public array $networks = [],
        // ── Runtime env-files (B19) ──
        // Absolute paths, on the target host, of the env-files the blue/green color reads. The nested
        // cutover compose (generated by RuntimeServiceSpec) references these as `env_file:` while it
        // runs *inside* the deploy one-shot, so the one-shot must bind-mount each of them read-only at
        // the same absolute path. Must match config/deploy.php's RuntimeServiceSpec envFiles.
        public array $runtimeEnvFiles = ['/opt/vortos/.env.prod'],
        // ── Runtime file-secret tmpfs dirs (G8) ──
        // Absolute host tmpfs directories (under /run or /dev/shm) into which the deploy one-shot
        // materialises file-shaped secrets before cutover, and which the color mounts read-only. Each
        // is created (mkdir -p, 0700) and bind-mounted into the one-shot. Empty = no file secrets.
        public array $runtimeFileSecretDirs = [],
        // ── Sealed env materialization ──
        // Image-relative path to a sealed (libsodium sealed-box) copy of the runtime env file, e.g.
        // `deploy/secrets/env.prod.sealed`. When set (and the age-KEK posture is active), the deploy
        // decrypts it with VORTOS_AGE_IDENTITY into `<remoteDeployDir>/.env.prod` BEFORE the colors
        // boot — so the plaintext env is derived from a versioned, encrypted source of truth instead of
        // hand-maintained on the box. Null (default) leaves env delivery untouched (backward compatible).
        //
        // The reveal itself is an app-provided entrypoint script (the plaintext-to-disk materialization
        // is a deploy concern, deliberately NOT in the pure Secrets library): the framework only emits
        // the one-shot that runs it. Default path matches the shipped skeleton convention.
        public ?string $sealedEnvFile = null,
        public string $sealedEnvRevealScript = 'deploy/secrets/open-env.php',
        // ── Per-job bootstrap + quality-stage optionality (B6/G6) ──
        public array $bootstrapSteps = [],
        public bool $emitStaticAnalysis = true,
        public bool $emitAgnosticism = true,
        // ── Quality-stage behaviour (G6): enforce (default) / warn / off. `off` overrides the emit
        //    bools above; `warn` guards on tool presence and never fails the build. ──
        public QualityMode $staticAnalysisMode = QualityMode::Enforce,
        public QualityMode $agnosticismMode = QualityMode::Enforce,
        // ── Extra pre-cutover console commands ──
        // Console commands run in the deploy one-shot on the target, after migrations/provision and
        // before the cutover. This is the seam for install/seed steps that the fixed sequence can't
        // know about: package installers whose portable migration can't express engine-specific DDL
        // (e.g. `vortos:search:pg:install`), and app-level seeds (e.g. `vortos:auth:seed --prune`).
        //
        // Without this seam those commands had to be hand-added to the *generated* workflow file,
        // where the next regeneration silently dropped them. A missing `vortos:search:pg:install`
        // took production down on 2026-07-20: the search table existed with no `search_vector`
        // column, every search query threw, and the resulting closed EntityManagers poisoned worker
        // threads until the whole app 500'd.
        //
        // Each entry is the console command only (no `php bin/console` prefix, no docker wrapper) —
        // the emitter supplies both. Commands must be idempotent: they run on every deploy.
        //
        // @var list<string>
        public array $preCutoverCommands = [],
        // ── Per-service sealed secrets (RC-4) ──
        // Secret env files scoped to named compose services, each materialised by the deploy one-shot
        // (mode + owner exactly as declared) before the topology is synced, failing the deploy if it
        // cannot. Requires the age-KEK posture: under OIDC nothing could open them, and silently
        // skipping a credential is how a service boots without it.
        public array $sealedServiceEnvs = [],
        // Host env files that hold the identity the sealed files are opened with, and so cannot be
        // delivered sealed themselves. Declared only so the topology policy can account for them.
        public array $rootOfTrustEnvFiles = [],
        // Secret env files only the deploy one-shots read (the database owner credential), opened like the
        // service envs and passed as an --env-file after the runtime env; no compose service may mount them.
        public array $sealedToolingEnvs = [],
        // A service's runtime env derived from the app-wide sealed env by an allowlist of names (RC-7),
        // so a node that needs the database but not the payment gateway is never handed the gateway's
        // credentials. Requires sealedEnvFile (the source) and the age-KEK posture, like the above.
        public array $derivedServiceEnvs = [],
        // Project-relative compose topology whose env_file audiences are held to the declarations
        // above. Checked in the gating tests job whenever the topology is synced to the host.
        public string $composeTopologyPath = 'docker-compose.prod.yaml',
        // ── Host bind mounts (RC-3) ──
        // Project files/directories the topology bind-mounts, copied from the signed image onto the host
        // by the topology sync (sha256-compared, declared mode + owner) BEFORE the topology that
        // references them is written. Without this, every relative bind resolved against a host copy
        // nothing updated — the Postgres init dir that grants replication access was two months stale.
        public array $syncedHostPaths = [],
        // Absolute host paths the pipeline deliberately does not deliver (docker socket, container
        // logs, host root), declared with audience, access and reason so the topology policy can refuse
        // any bind mount nobody accounted for.
        public array $hostSystemBinds = [],
        // ── Auxiliary images (RC-9) ──
        // Long-running images built FROM the serving digest each release (e.g. the backup/scheduler
        // sidecar), pushed as sibling `:sha-<sha>-<name>` tags, SBOM-attested, CVE-gated, keyless-signed and
        // re-verified before release, then run from their digest by exactly the declared services and
        // proven live by the deploy. The sidecar holding the backup key used to be the one image nobody
        // scanned, signed or pinned.
        public array $auxiliaryImages = [],
        // ── Pinned images (RC-5) ──
        // Images built on demand (a generated images.yml, on changes to their build context) and run by a
        // digest committed in the compose topology — datastores such as PostgreSQL with config and tools
        // baked in. Unlike auxiliary images they never change bytes as a side effect of a release; the
        // deploy verifies the signature of every application-repository image the topology references.
        public array $pinnedImages = [],
        // ── Host declaration ──
        // A script in the release image that checks the host beneath Docker (packages, swap, users, SSH,
        // firewall, logging) against its declaration: `<script> check --root <dir>` reads only files, exits
        // non-zero on drift and lists it. Every deploy runs it against the host mounted read-only and posts
        // a warning on drift — never a failure: the host is not this release's to change, and a gate on it
        // would only teach people to skip it. Applying the declaration is an operator's reviewed step.
        public ?\Vortos\Pipeline\Model\ProjectPath $hostDeclarationCheck = null,
        /** Repository variables that may move the checks, the build or the deploy to another runner. */
        public RunnerVariables $runnerVariables = new RunnerVariables(),
    ) {
        if ($emitter === '') {
            throw new \InvalidArgumentException('Pipeline emitter must be non-empty.');
        }

        if ($deploymentBranch === '' || preg_match('/\s/', $deploymentBranch) === 1) {
            throw new \InvalidArgumentException(sprintf(
                'Deployment branch must be a non-empty ref name without whitespace, got "%s".',
                $deploymentBranch,
            ));
        }

        if ($remoteDeployDir === '' || self::hasShellMetachar($remoteDeployDir)) {
            throw new \InvalidArgumentException(
                'Remote deploy dir must be a non-empty path with no whitespace or shell metacharacters '
                . '(it is interpolated verbatim into the generated remote deploy script).',
            );
        }

        if ($appNetwork === '' || self::hasShellMetachar($appNetwork)) {
            throw new \InvalidArgumentException(
                'App network must be a non-empty name with no whitespace or shell metacharacters.',
            );
        }

        $seenNetworks = [$appNetwork => true];
        foreach ($networks as $network) {
            // list<DockerNetwork> is a documented contract on a config-built value.
            // @phpstan-ignore instanceof.alwaysTrue
            if (!$network instanceof DockerNetwork) {
                throw new \InvalidArgumentException('Pipeline networks must be DockerNetwork instances.');
            }
            if (isset($seenNetworks[$network->name])) {
                throw new \InvalidArgumentException(sprintf(
                    'Network "%s" is declared twice (the app network is implicit).',
                    $network->name,
                ));
            }
            $seenNetworks[$network->name] = true;
        }
        foreach ($networks as $i => $network) {
            foreach (array_slice($networks, $i + 1) as $other) {
                if ($network->overlaps($other)) {
                    throw new \InvalidArgumentException(sprintf(
                        'Networks "%s" (%s) and "%s" (%s) declare overlapping subnets; Docker would refuse the second.',
                        $network->name,
                        (string) $network->subnet,
                        $other->name,
                        (string) $other->subnet,
                    ));
                }
            }
        }

        foreach ($runtimeEnvFiles as $file) {
            // config/pipeline.php is untyped PHP. These paths are interpolated into a shell command
            // line on the deploy host, so the type check is part of the injection defence, not noise.
            // @phpstan-ignore function.alreadyNarrowedType
            if (!is_string($file) || $file === '' || !str_starts_with($file, '/') || self::hasShellMetachar($file)) {
                throw new \InvalidArgumentException(sprintf(
                    'Runtime env-file paths must be non-empty absolute paths with no whitespace or shell '
                    . 'metacharacters (they are bind-mounted into the deploy one-shot at the same absolute '
                    . 'path the nested cutover compose references); got "%s".',
                    // @phpstan-ignore function.alreadyNarrowedType
                    is_string($file) ? $file : get_debug_type($file),
                ));
            }
        }

        foreach ($runtimeFileSecretDirs as $dir) {
            // See above: same untyped-config-into-a-shell-command boundary.
            // @phpstan-ignore function.alreadyNarrowedType
            if (!is_string($dir) || self::hasShellMetachar($dir)
                || (!str_starts_with($dir, '/run/') && !str_starts_with($dir, '/dev/shm/'))) {
                throw new \InvalidArgumentException(sprintf(
                    'Runtime file-secret dirs must be tmpfs paths under /run/ or /dev/shm/ with no '
                    . 'whitespace or shell metacharacters (so plaintext never persists to disk); got "%s".',
                    // @phpstan-ignore function.alreadyNarrowedType
                    is_string($dir) ? $dir : get_debug_type($dir),
                ));
            }
        }

        // Sealed-env paths are interpolated into the deploy one-shot's `docker run` command line; a
        // shell metacharacter here would break out of it. Reject at definition time (fail closed).
        if ($sealedEnvFile !== null && ($sealedEnvFile === '' || self::hasShellMetachar($sealedEnvFile))) {
            throw new \InvalidArgumentException(
                'Sealed env-file path must be a non-empty path with no whitespace or shell metacharacters.',
            );
        }
        if ($sealedEnvRevealScript === '' || self::hasShellMetachar($sealedEnvRevealScript)) {
            throw new \InvalidArgumentException(
                'Sealed env reveal-script path must be a non-empty path with no whitespace or shell metacharacters.',
            );
        }

        foreach ($preCutoverCommands as $command) {
            if (trim($command) === '') {
                throw new \InvalidArgumentException('Pre-cutover commands must be non-empty strings.');
            }

            // Emitted verbatim into the remote deploy heredoc. Anything that could break out of the
            // command (or be eaten by shell/Compose interpolation) is rejected at definition time
            // rather than producing a subtly broken generated workflow.
            if (preg_match('/[\r\n`$;&|<>()]/', $command) === 1) {
                throw new \InvalidArgumentException(sprintf(
                    'Pre-cutover commands must be a bare console command without shell metacharacters '
                    . '(no newlines, $, backticks, ; & | < > or parentheses); got "%s".',
                    $command,
                ));
            }

            if (str_starts_with(trim($command), 'php ') || str_contains($command, 'bin/console')) {
                throw new \InvalidArgumentException(sprintf(
                    'Pre-cutover commands must be the console command only — the emitter adds the '
                    . '`php bin/console` prefix and the docker wrapper; got "%s".',
                    $command,
                ));
            }
        }

        if ($registryProvider === '') {
            throw new \InvalidArgumentException('Registry provider must be non-empty.');
        }

        if ($workflowFilename === '' || !str_ends_with($workflowFilename, '.yml') || str_contains($workflowFilename, '/')) {
            throw new \InvalidArgumentException(sprintf(
                'Workflow filename must be a bare *.yml name (no path), got "%s".',
                $workflowFilename,
            ));
        }

        if ($testCommand === '' || $analyseCommand === '') {
            throw new \InvalidArgumentException('Test and analyse commands must be non-empty.');
        }

        if ($defaultTimeoutMinutes < 1) {
            throw new \InvalidArgumentException('Default timeout must be at least 1 minute.');
        }

        if ($imageRepository !== null && preg_match('#^[a-z0-9]([a-z0-9._/-]|:[0-9])*$#', $imageRepository) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'Image repository must be a valid registry reference (host/path), got "%s".',
                $imageRepository,
            ));
        }

        if ($baseImageDigest !== null && preg_match('/^sha256:[a-f0-9]{64}$/', $baseImageDigest) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'Base image digest must match sha256:<64 hex>, got "%s".',
                $baseImageDigest,
            ));
        }

        // A native (single-arch, non-emulated) build job runs on a self-provided runner, so its
        // `runs-on` label cannot be guessed by the framework — GitHub's own label is arch- and
        // version-specific (e.g. "ubuntu-24.04-arm"), and a wrong guess silently produces a
        // workflow that no runner ever picks up. Require the app to declare it explicitly.
        if ($imageRepository !== null && $buildMode === BuildMode::Native && ($nativeRunnerLabel ?? '') === '') {
            throw new \InvalidArgumentException(
                'A native build stage requires an explicit runner label. Set "native_runner_label" '
                . 'in config/pipeline.php or the PIPELINE_NATIVE_RUNNER_LABEL env var '
                . '(GitHub-hosted ARM64: "ubuntu-24.04-arm").',
            );
        }

        // GAP-H: the OIDC deploy posture derives from the deploy credential, not from imageRepository.
        // Keyless OIDC is emitted only for the ssh-ca-oidc posture; ssh-key (age-KEK deploy-in-image)
        // and pull-agent must never emit an id-token deploy job. An explicit oidc() always wins; when
        // the posture is unknown (custom credential) the default stays conservative (false).
        $this->oidc = $oidc ?? ($posture?->emitsOidc() ?? false);

        // RC-4. After oidc resolves, because the posture decides whether sealed files can be opened.
        $hostEnvTargets = [];
        foreach ($sealedServiceEnvs as $sealed) {
            // config/pipeline.php is untyped PHP; a wrong shape must fail here, not in the deploy script.
            // @phpstan-ignore instanceof.alwaysTrue
            if (!$sealed instanceof SealedServiceEnv) {
                throw new \InvalidArgumentException(sprintf('sealedServiceEnvs entries must be SealedServiceEnv instances, got %s.', get_debug_type($sealed)));
            }
            $hostEnvTargets[] = $sealed->target->value;
        }
        foreach ($rootOfTrustEnvFiles as $root) {
            // @phpstan-ignore instanceof.alwaysTrue
            if (!$root instanceof RootOfTrustEnvFile) {
                throw new \InvalidArgumentException(sprintf('rootOfTrustEnvFiles entries must be RootOfTrustEnvFile instances, got %s.', get_debug_type($root)));
            }
            $hostEnvTargets[] = $root->target->value;
        }
        foreach ($sealedToolingEnvs as $tooling) {
            // @phpstan-ignore instanceof.alwaysTrue
            if (!$tooling instanceof \Vortos\Pipeline\Model\SealedToolingEnv) {
                throw new \InvalidArgumentException(sprintf('sealedToolingEnvs entries must be SealedToolingEnv instances, got %s.', get_debug_type($tooling)));
            }
            $hostEnvTargets[] = $tooling->target->value;
        }

        foreach ($derivedServiceEnvs as $derived) {
            // @phpstan-ignore instanceof.alwaysTrue
            if (!$derived instanceof \Vortos\Pipeline\Model\DerivedServiceEnv) {
                throw new \InvalidArgumentException(sprintf('derivedServiceEnvs entries must be DerivedServiceEnv instances, got %s.', get_debug_type($derived)));
            }
            $hostEnvTargets[] = $derived->target->value;
        }

        if ($derivedServiceEnvs !== [] && $sealedEnvFile === null) {
            throw new \InvalidArgumentException(
                'derivedServiceEnvs are built from the app-wide sealed env; declare sealedEnvFile, the source they are derived from.',
            );
        }

        if (\count(array_unique($hostEnvTargets)) !== \count($hostEnvTargets)) {
            throw new \InvalidArgumentException(sprintf(
                'Each host env file may be declared once across sealedServiceEnvs, rootOfTrustEnvFiles, sealedToolingEnvs and derivedServiceEnvs, got [%s].',
                implode(', ', $hostEnvTargets),
            ));
        }

        foreach ($hostEnvTargets as $target) {
            if (\in_array(rtrim($remoteDeployDir, '/') . '/' . $target, $runtimeEnvFiles, true)) {
                throw new \InvalidArgumentException(sprintf(
                    'Host env file "%s" is also a runtime env file; a runtime env file reaches every colour, so it cannot be scoped.',
                    $target,
                ));
            }
        }

        if (($sealedServiceEnvs !== [] || $sealedToolingEnvs !== [] || $derivedServiceEnvs !== []) && $this->oidc) {
            throw new \InvalidArgumentException(
                'Sealed service env files need the age-KEK deploy posture to be opened; under OIDC they would '
                . 'be skipped and their services would boot without the credential.',
            );
        }

        if ($composeTopologyPath === '' || str_starts_with($composeTopologyPath, '/')
            || str_contains($composeTopologyPath, '..') || self::hasShellMetachar($composeTopologyPath)) {
            throw new \InvalidArgumentException(sprintf(
                'Compose topology path must be project-relative without traversal or shell metacharacters, got "%s".',
                $composeTopologyPath,
            ));
        }

        // RC-3.
        $synced = [];
        foreach ($syncedHostPaths as $path) {
            // @phpstan-ignore instanceof.alwaysTrue
            if (!$path instanceof SyncedHostPath) {
                throw new \InvalidArgumentException(sprintf('syncedHostPaths entries must be SyncedHostPath instances, got %s.', get_debug_type($path)));
            }
            foreach ($synced as $other) {
                if ($other->path->contains($path->path) || $path->path->contains($other->path)) {
                    throw new \InvalidArgumentException(sprintf(
                        'Synced host paths must not overlap — one copy per file, one owner and mode — got "%s" and "%s".',
                        $other->path->value,
                        $path->path->value,
                    ));
                }
            }
            if ($path->path->value === $composeTopologyPath) {
                throw new \InvalidArgumentException(sprintf('"%s" is the topology itself, which the topology sync already writes.', $composeTopologyPath));
            }
            if (\in_array($path->path->value, $hostEnvTargets, true)) {
                throw new \InvalidArgumentException(sprintf('"%s" is a declared env file; secrets are delivered sealed, never copied in plaintext from the image.', $path->path->value));
            }
            $synced[] = $path;
        }

        if ($synced !== [] && !$syncComposeTopology) {
            throw new \InvalidArgumentException(
                'Synced host paths are delivered by the topology sync; with syncComposeTopology off nothing would copy them, and every mount would read whatever is on the host.',
            );
        }

        $systemPaths = [];
        $deployDir = rtrim($remoteDeployDir, '/');
        foreach ($hostSystemBinds as $bind) {
            // @phpstan-ignore instanceof.alwaysTrue
            if (!$bind instanceof HostSystemBind) {
                throw new \InvalidArgumentException(sprintf('hostSystemBinds entries must be HostSystemBind instances, got %s.', get_debug_type($bind)));
            }
            if (\in_array($bind->path, $systemPaths, true)) {
                throw new \InvalidArgumentException(sprintf('Host system bind "%s" is declared twice.', $bind->path));
            }
            if ($bind->path === $deployDir || str_starts_with($bind->path, $deployDir . '/')) {
                throw new \InvalidArgumentException(sprintf(
                    'Host system bind "%s" is inside the deploy dir; files there come from the release and must be synced paths, or they drift.',
                    $bind->path,
                ));
            }
            $systemPaths[] = $bind->path;
        }

        // RC-9.
        $auxiliaryNames = [];
        $auxiliaryServices = [];
        foreach ($auxiliaryImages as $auxiliary) {
            // @phpstan-ignore instanceof.alwaysTrue
            if (!$auxiliary instanceof AuxiliaryImage) {
                throw new \InvalidArgumentException(sprintf('auxiliaryImages entries must be AuxiliaryImage instances, got %s.', get_debug_type($auxiliary)));
            }
            if (\in_array($auxiliary->name->value, $auxiliaryNames, true)) {
                throw new \InvalidArgumentException(sprintf('Auxiliary image "%s" is declared twice.', $auxiliary->name->value));
            }
            $auxiliaryNames[] = $auxiliary->name->value;
            foreach ($auxiliary->services->names as $service) {
                if (\in_array($service, $auxiliaryServices, true)) {
                    throw new \InvalidArgumentException(sprintf('Compose service "%s" is declared for more than one auxiliary image.', $service));
                }
                $auxiliaryServices[] = $service;
            }
        }

        if ($auxiliaryImages !== []) {
            if ($imageRepository === null) {
                throw new \InvalidArgumentException('Auxiliary images are sibling tags of the release image; set imageRepository.');
            }
            if (!$emitScanGate || !$emitSign) {
                throw new \InvalidArgumentException(
                    'Auxiliary images run long-lived with the release\'s privileges and must be CVE-gated and signed like the serving image; enable emitScanGate and emitSign.',
                );
            }
            if (!$syncComposeTopology) {
                throw new \InvalidArgumentException(
                    'Auxiliary images are run through the synced compose topology; enable syncComposeTopology.',
                );
            }
        }

        // RC-5.
        $pinnedNames = [];
        $pinnedServices = [];
        foreach ($pinnedImages as $pinned) {
            // @phpstan-ignore instanceof.alwaysTrue
            if (!$pinned instanceof \Vortos\Pipeline\Model\PinnedImage) {
                throw new \InvalidArgumentException(sprintf('pinnedImages entries must be PinnedImage instances, got %s.', get_debug_type($pinned)));
            }
            if (\in_array($pinned->name->value, $pinnedNames, true) || \in_array($pinned->name->value, $auxiliaryNames, true)) {
                throw new \InvalidArgumentException(sprintf('Image name "%s" is declared more than once across pinnedImages and auxiliaryImages.', $pinned->name->value));
            }
            $pinnedNames[] = $pinned->name->value;
            foreach ($pinned->services->names as $service) {
                if (\in_array($service, $pinnedServices, true) || \in_array($service, $auxiliaryServices, true)) {
                    throw new \InvalidArgumentException(sprintf('Compose service "%s" is declared for more than one pinned or auxiliary image.', $service));
                }
                $pinnedServices[] = $service;
            }
        }

        if ($pinnedImages !== []) {
            if ($imageRepository === null) {
                throw new \InvalidArgumentException('Pinned images are built into the application repository; set imageRepository.');
            }
            if (!$emitScanGate || !$emitSign || !$verifySignatureBeforeRelease) {
                throw new \InvalidArgumentException(
                    'A pinned image is trusted only through its signature — its digest is committed and nothing rebuilds it at release — so it needs emitScanGate, emitSign and verifySignatureBeforeRelease.',
                );
            }
            if (!$syncComposeTopology) {
                throw new \InvalidArgumentException('Pinned images are run through the synced compose topology; enable syncComposeTopology.');
            }
        }
    }

    /**
     * True if the value contains whitespace or any shell metacharacter. Config path/name fields are
     * interpolated verbatim into the generated remote deploy script and `docker run` command lines,
     * so anything that could break out of a word (or be eaten by shell/Compose interpolation) is
     * rejected at definition time rather than producing a subtly broken — or injectable — workflow.
     */
    private static function hasShellMetachar(string $value): bool
    {
        return preg_match('/[\s`$;&|<>()"\x27\\\\*?!{}\[\]]/', $value) === 1;
    }

    public function hasBuildStage(): bool
    {
        return $this->imageRepository !== null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'benchmark' => $this->benchmark,
            'build_mode' => $this->buildMode->value,
            'app_network' => $this->appNetwork,
            'networks' => array_map(static fn (DockerNetwork $n): array => $n->toArray(), $this->networks),
            'default_timeout_minutes' => $this->defaultTimeoutMinutes,
            'deployment_branch' => $this->deploymentBranch,
            'dockerfile_path' => $this->dockerfilePath,
            'remote_deploy_dir' => $this->remoteDeployDir,
            'emit_agnosticism' => $this->emitAgnosticism,
            'emit_sbom' => $this->emitSbom,
            'sbom_continue_on_error' => $this->sbomContinueOnError,
            'sync_compose_topology' => $this->syncComposeTopology,
            'sync_compose_topology_apply' => $this->syncComposeTopologyApply,
            'emit_scan_gate' => $this->emitScanGate,
            'emit_sign' => $this->emitSign,
            'emit_static_analysis' => $this->emitStaticAnalysis,
            'emitter' => $this->emitter,
            'environments' => $this->environments,
            'oidc' => $this->oidc,
            'php_extensions' => $this->phpExtensions,
            'php_version' => $this->phpVersion,
            'registry_provider' => $this->registryProvider,
            'runtime_env_files' => $this->runtimeEnvFiles,
            'runtime_file_secret_dirs' => $this->runtimeFileSecretDirs,
            'target_arch' => $this->targetArch->value,
            'ui_build' => $this->uiBuild,
        ];

        if ($this->imageRepository !== null) {
            $data['image_repository'] = $this->imageRepository;
        }

        if ($this->nativeRunnerLabel !== null) {
            $data['native_runner_label'] = $this->nativeRunnerLabel;
        }

        if ($this->runnerVariables->toArray() !== []) {
            $data['runner_variables'] = $this->runnerVariables->toArray();
        }

        if ($this->nodeVersion !== null) {
            $data['node_version'] = $this->nodeVersion;
        }

        if ($this->uiBuildPath !== null) {
            $data['ui_build_path'] = $this->uiBuildPath;
        }

        if ($this->splitPackageOverrides !== []) {
            $data['split_packages'] = array_map(
                static fn (SplitPackage $p): array => $p->toArray(),
                $this->splitPackageOverrides,
            );
        }

        if ($this->baseImageDigest !== null) {
            $data['base_image_digest'] = $this->baseImageDigest;
        }

        if ($this->posture !== null) {
            $data['deploy_posture'] = $this->posture->value;
        }

        // Names, paths and audiences only — a declaration never carries secret material.
        if ($this->sealedServiceEnvs !== []) {
            $data['sealed_service_envs'] = array_map(static fn (SealedServiceEnv $s): array => [
                'sealed_path' => $s->sealedPath,
                'target' => $s->target->value,
                'mode' => $s->mode->octal(),
                'owner' => $s->owner->toString(),
                'services' => $s->services->names,
            ], $this->sealedServiceEnvs);
        }

        if ($this->rootOfTrustEnvFiles !== []) {
            $data['root_of_trust_env_files'] = array_map(static fn (RootOfTrustEnvFile $r): array => [
                'target' => $r->target->value,
                'services' => $r->services->names,
            ], $this->rootOfTrustEnvFiles);
        }

        if ($this->sealedToolingEnvs !== []) {
            $data['sealed_tooling_envs'] = array_map(static fn (\Vortos\Pipeline\Model\SealedToolingEnv $t): array => [
                'sealed_path' => $t->sealedPath,
                'target' => $t->target->value,
                'mode' => $t->mode->octal(),
                'owner' => $t->owner->toString(),
            ], $this->sealedToolingEnvs);
        }

        if ($this->derivedServiceEnvs !== []) {
            $data['derived_service_envs'] = array_map(static fn (\Vortos\Pipeline\Model\DerivedServiceEnv $d): array => [
                'target' => $d->target->value,
                'names' => $d->names,
                'mode' => $d->mode->octal(),
                'owner' => $d->owner->toString(),
                'services' => $d->services->names,
            ], $this->derivedServiceEnvs);
        }

        if ($this->syncComposeTopology) {
            $data['compose_topology_path'] = $this->composeTopologyPath;
        }

        if ($this->syncedHostPaths !== []) {
            $data['synced_host_paths'] = array_map(static fn (SyncedHostPath $p): array => [
                'path' => $p->path->value,
                'mode' => $p->mode->octal(),
                'owner' => $p->owner->toString(),
                'services' => $p->services === null ? [] : $p->services->names,
            ], $this->syncedHostPaths);
        }

        if ($this->auxiliaryImages !== []) {
            $data['auxiliary_images'] = array_map(static fn (AuxiliaryImage $a): array => [
                'name' => $a->name->value,
                'dockerfile' => $a->dockerfile->value,
                'release_image_arg' => $a->releaseImageArg,
                'services' => $a->services->names,
                'scan_ignore_file' => $a->scanIgnoreFile,
            ], $this->auxiliaryImages);
        }

        if ($this->pinnedImages !== []) {
            $data['pinned_images'] = array_map(static fn (\Vortos\Pipeline\Model\PinnedImage $p): array => [
                'name' => $p->name->value,
                'dockerfile' => $p->dockerfile->value,
                'context' => $p->context->value,
                'services' => $p->services->names,
                'scan_ignore_file' => $p->scanIgnoreFile,
            ], $this->pinnedImages);
        }

        if ($this->hostDeclarationCheck !== null) {
            $data['host_declaration_check'] = $this->hostDeclarationCheck->value;
        }

        if ($this->hostSystemBinds !== []) {
            $data['host_system_binds'] = array_map(static fn (HostSystemBind $b): array => [
                'path' => $b->path,
                'access' => $b->access->value,
                'services' => $b->services->names,
            ], $this->hostSystemBinds);
        }

        ksort($data);

        return $data;
    }
}
