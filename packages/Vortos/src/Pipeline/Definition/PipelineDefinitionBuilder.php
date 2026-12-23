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

final class PipelineDefinitionBuilder
{
    private string $emitter = 'github';
    private string $phpVersion = '8.5';
    private ?string $nodeVersion = null;
    /** @var list<string> */
    private array $phpExtensions = ['redis'];
    /** @var list<string> */
    private array $environments = ['production'];
    private bool $benchmark = false;
    private bool $uiBuild = false;
    private ?string $uiBuildPath = null;
    /** @var list<SplitPackage> */
    private array $splitPackageOverrides = [];
    private int $defaultTimeoutMinutes = 30;
    private Arch $targetArch = Arch::Arm64;
    private ?string $imageRepository = null;
    private BuildMode $buildMode = BuildMode::Native;
    private ?string $nativeRunnerLabel = null;
    private ?RunnerVariables $runnerVariables = null;
    private ?bool $oidc = null;
    private ?DeployPosture $posture = null;
    private ?string $baseImageDigest = null;
    private bool $emitSbom = true;
    private bool $sbomContinueOnError = false;
    private bool $syncComposeTopology = false;
    private bool $syncComposeTopologyApply = false;
    private string $dockerfilePath = 'Dockerfile';
    private ?string $serveTarget = null;
    private ?string $opsTarget = null;
    private ?string $opsScanIgnoreFile = null;
    private bool $emitScanGate = false;
    private bool $emitSign = false;
    private bool $buildCache = false;
    private bool $verifySignatureBeforeRelease = false;
    private string $registryProvider = 'ghcr';
    private string $workflowFilename = 'ci.yml';
    private ?string $workflowName = null;
    private string $testCommand = './vendor/bin/phpunit --testdox';
    private string $analyseCommand = './vendor/bin/phpstan analyse';
    /** @var list<ServiceContainer> */
    private array $testServiceContainers = [];
    /** @var list<array{name: string, run: string}> */
    private array $testSteps = [];
    private string $deploymentBranch = 'main';
    private ReleaseTrigger $releaseTrigger = ReleaseTrigger::Branch;
    private string $remoteDeployDir = '/opt/vortos';
    private string $appNetwork = 'vortos-net';
    /** @var list<DockerNetwork> */
    private array $networks = [];
    /** @var list<string> */
    private array $runtimeEnvFiles = ['/opt/vortos/.env.prod'];
    /** @var list<string> */
    private array $runtimeFileSecretDirs = [];
    private ?string $sealedEnvFile = null;
    private string $sealedEnvRevealScript = 'deploy/secrets/open-env.php';
    /** @var list<array{name: string, run: string}> */
    private array $bootstrapSteps = [];
    private bool $emitStaticAnalysis = true;
    private bool $emitAgnosticism = true;
    private QualityMode $staticAnalysisMode = QualityMode::Enforce;
    private QualityMode $agnosticismMode = QualityMode::Enforce;
    /** @var list<string> */
    private array $preCutoverCommands = [];
    /** @var list<SealedServiceEnv> */
    private array $sealedServiceEnvs = [];

    /** @var list<\Vortos\Pipeline\Model\DerivedServiceEnv> */
    private array $derivedServiceEnvs = [];
    /** @var list<RootOfTrustEnvFile> */
    private array $rootOfTrustEnvFiles = [];
    /** @var list<\Vortos\Pipeline\Model\SealedToolingEnv> */
    private array $sealedToolingEnvs = [];
    private string $composeTopologyPath = 'docker-compose.prod.yaml';
    /** @var list<SyncedHostPath> */
    private array $syncedHostPaths = [];
    /** @var list<HostSystemBind> */
    private array $hostSystemBinds = [];
    /** @var list<AuxiliaryImage> */
    private array $auxiliaryImages = [];
    /** @var list<\Vortos\Pipeline\Model\PinnedImage> */
    private array $pinnedImages = [];

    private ?\Vortos\Pipeline\Model\ProjectPath $hostDeclarationCheck = null;

    public static function create(): self
    {
        return new self();
    }

    public function emitter(string $emitter): self
    {
        $clone = clone $this;
        $clone->emitter = $emitter;

        return $clone;
    }

    public function phpVersion(string $version): self
    {
        $clone = clone $this;
        $clone->phpVersion = $version;

        return $clone;
    }

    public function nodeVersion(string $version): self
    {
        $clone = clone $this;
        $clone->nodeVersion = $version;

        return $clone;
    }

    /** @param list<string> $extensions */
    public function phpExtensions(array $extensions): self
    {
        $clone = clone $this;
        $clone->phpExtensions = $extensions;

        return $clone;
    }

    /** @param list<string> $environments */
    public function environments(array $environments): self
    {
        $clone = clone $this;
        $clone->environments = $environments;

        return $clone;
    }

    public function benchmark(bool $enabled): self
    {
        $clone = clone $this;
        $clone->benchmark = $enabled;

        return $clone;
    }

    public function uiBuild(bool $enabled, ?string $path = null): self
    {
        $clone = clone $this;
        $clone->uiBuild = $enabled;
        $clone->uiBuildPath = $path;

        return $clone;
    }

    /** @param list<SplitPackage> $packages */
    public function splitPackages(array $packages): self
    {
        $clone = clone $this;
        $clone->splitPackageOverrides = $packages;

        return $clone;
    }

    public function defaultTimeoutMinutes(int $minutes): self
    {
        $clone = clone $this;
        $clone->defaultTimeoutMinutes = $minutes;

        return $clone;
    }

    public function targetArch(Arch $arch): self
    {
        $clone = clone $this;
        $clone->targetArch = $arch;

        return $clone;
    }

    public function imageRepository(string $repository): self
    {
        $clone = clone $this;
        $clone->imageRepository = $repository;

        return $clone;
    }

    public function buildMode(BuildMode $mode): self
    {
        $clone = clone $this;
        $clone->buildMode = $mode;

        return $clone;
    }

    /** Let repository variables move the checks, the build or the deploy to another runner, with no commit. */
    public function runnerVariables(RunnerVariables $variables): self
    {
        $clone = clone $this;
        $clone->runnerVariables = $variables;

        return $clone;
    }

    public function nativeRunnerLabel(string $label): self
    {
        $clone = clone $this;
        $clone->nativeRunnerLabel = $label;

        return $clone;
    }

    public function oidc(bool $enabled): self
    {
        $clone = clone $this;
        $clone->oidc = $enabled;

        return $clone;
    }

    /**
     * The deploy credential posture (GAP-H). Accepts the {@see DeployPosture} enum or its string key
     * (ssh-key / ssh-ca-oidc / pull-agent); a custom/unknown credential key coerces to null, leaving the
     * OIDC default conservative (false) unless {@see oidc()} is set explicitly. Keep this aligned with
     * config/deploy.php's `credential`.
     */
    public function posture(DeployPosture|string $posture): self
    {
        $clone = clone $this;
        $clone->posture = $posture instanceof DeployPosture
            ? $posture
            : DeployPosture::tryFromCredential($posture);

        return $clone;
    }

    public function baseImageDigest(string $digest): self
    {
        $clone = clone $this;
        $clone->baseImageDigest = $digest;

        return $clone;
    }

    /**
     * Let an SBOM upload failure be recorded rather than fail the release.
     *
     * The SBOM is a record of what shipped, not a gate on whether it may: by the time it runs the
     * image is built, CVE-scanned and signed. The CVE gate is the step allowed to fail a release.
     */
    public function sbomContinueOnError(bool $enabled): self
    {
        $clone = clone $this;
        $clone->sbomContinueOnError = $enabled;

        return $clone;
    }

    /**
     * Write the compose topology that shipped inside the image onto the deploy host.
     *
     * The topology file travels in the image, whose signature the deploy has already verified, so
     * it carries the same supply-chain guarantee as the code and needs no second transfer channel.
     * Without this the host copy is hand-maintained and drifts silently from the repository.
     *
     * `$apply` writes the file; false reports the drift and changes nothing. Writing it recreates
     * NO containers either way — the blue/green cutover owns the app services, and the datastores
     * are never converged implicitly, because a change as small as a logging option would mean
     * recreating the database and that is a decision rather than a side effect.
     */
    public function syncComposeTopology(bool $enabled, bool $apply = false): self
    {
        $clone = clone $this;
        $clone->syncComposeTopology = $enabled;
        $clone->syncComposeTopologyApply = $apply;

        return $clone;
    }

    public function emitSbom(bool $enabled): self
    {
        $clone = clone $this;
        $clone->emitSbom = $enabled;

        return $clone;
    }

    public function dockerfilePath(string $path): self
    {
        $clone = clone $this;
        $clone->dockerfilePath = $path;

        return $clone;
    }

    /**
     * Split the serving image from the deploy-ops image.
     *
     * `$serveTarget` is the stage that answers requests; `$opsTarget` is that stage plus the docker
     * CLI the cutover one-shots shell out to, published as a `:sha-<sha>-ops` sibling tag. Both are
     * required together — declaring only the ops stage would leave the serving build taking the
     * Dockerfile's last stage, which is the ops stage, defeating the split.
     */
    public function splitOpsImage(string $serveTarget, string $opsTarget, ?string $opsScanIgnoreFile = null): self
    {
        $clone = clone $this;
        $clone->serveTarget = $serveTarget;
        $clone->opsTarget = $opsTarget;
        $clone->opsScanIgnoreFile = $opsScanIgnoreFile;

        return $clone;
    }

    public function serveTarget(?string $target): self
    {
        $clone = clone $this;
        $clone->serveTarget = $target;

        return $clone;
    }

    public function opsTarget(?string $target): self
    {
        $clone = clone $this;
        $clone->opsTarget = $target;

        return $clone;
    }

    public function opsScanIgnoreFile(?string $path): self
    {
        $clone = clone $this;
        $clone->opsScanIgnoreFile = $path;

        return $clone;
    }

    public function emitScanGate(bool $enabled): self
    {
        $clone = clone $this;
        $clone->emitScanGate = $enabled;

        return $clone;
    }

    public function emitSign(bool $enabled): self
    {
        $clone = clone $this;
        $clone->emitSign = $enabled;

        return $clone;
    }

    /** Cache BuildKit layers between runs. Affects build time only, never the pushed artifact. */
    public function buildCache(bool $enabled): self
    {
        $clone = clone $this;
        $clone->buildCache = $enabled;

        return $clone;
    }

    /** Re-verify the image signature in the release job, against the digest it is about to ship. */
    public function verifySignatureBeforeRelease(bool $enabled): self
    {
        $clone = clone $this;
        $clone->verifySignatureBeforeRelease = $enabled;

        return $clone;
    }

    public function registryProvider(string $provider): self
    {
        $clone = clone $this;
        $clone->registryProvider = $provider;

        return $clone;
    }

    public function workflowFilename(string $filename): self
    {
        $clone = clone $this;
        $clone->workflowFilename = $filename;

        return $clone;
    }

    public function workflowName(?string $name): self
    {
        $clone = clone $this;
        $clone->workflowName = $name;

        return $clone;
    }

    public function testCommand(string $command): self
    {
        $clone = clone $this;
        $clone->testCommand = $command;

        return $clone;
    }

    public function analyseCommand(string $command): self
    {
        $clone = clone $this;
        $clone->analyseCommand = $command;

        return $clone;
    }

    /** @param list<ServiceContainer> $containers */
    public function testServiceContainers(array $containers): self
    {
        $clone = clone $this;
        $clone->testServiceContainers = $containers;

        return $clone;
    }

    /** @param list<array{name: string, run: string}> $steps */
    public function testSteps(array $steps): self
    {
        $clone = clone $this;
        $clone->testSteps = $steps;

        return $clone;
    }

    /**
     * Release only when a tag is pushed, or on a push to the deployment branch.
     *
     * Expressed once here because it has to hold in two emitted places at the same time — the
     * workflow's `on:` block and each deploy-bearing job's `if:`. Setting them separately by hand
     * is how a regenerated pipeline ended up triggering on tags while refusing to deploy on them.
     */
    public function releaseTrigger(ReleaseTrigger $trigger): self
    {
        $clone = clone $this;
        $clone->releaseTrigger = $trigger;

        return $clone;
    }

    public function deploymentBranch(string $branch): self
    {
        $clone = clone $this;
        $clone->deploymentBranch = $branch;

        return $clone;
    }

    public function remoteDeployDir(string $dir): self
    {
        $clone = clone $this;
        $clone->remoteDeployDir = $dir;

        return $clone;
    }

    public function appNetwork(string $network): self
    {
        $clone = clone $this;
        $clone->appNetwork = $network;

        return $clone;
    }

    /** Networks the deploy ensures and joins; see {@see PipelineDefinition::$networks}. */
    public function networks(DockerNetwork ...$networks): self
    {
        $clone = clone $this;
        $clone->networks = array_values($networks);

        return $clone;
    }

    /**
     * Absolute env-file paths (on the target host) the blue/green color reads; each is bind-mounted
     * read-only into the deploy one-shot so the nested cutover compose can resolve its `env_file:`
     * (B19). Must match config/deploy.php's RuntimeServiceSpec envFiles.
     *
     * @param list<string> $paths
     */
    public function runtimeEnvFiles(array $paths): self
    {
        $clone = clone $this;
        $clone->runtimeEnvFiles = $paths;

        return $clone;
    }

    /**
     * Host tmpfs directories the deploy one-shot materialises file-shaped secrets into (G8). Must be
     * under /run/ or /dev/shm/.
     *
     * @param list<string> $dirs
     */
    public function runtimeFileSecretDirs(array $dirs): self
    {
        $clone = clone $this;
        $clone->runtimeFileSecretDirs = $dirs;

        return $clone;
    }

    /**
     * Image-relative path to a sealed copy of the runtime env file (e.g. `deploy/secrets/env.prod.sealed`).
     * When set, the deploy decrypts it with VORTOS_AGE_IDENTITY into the target env file before cutover,
     * so the plaintext env is derived from a versioned, encrypted source of truth. Null disables it.
     *
     * @param string $revealScript image-relative path to the app's reveal entrypoint (`php <script> <sealed> <out>`)
     */
    public function sealedEnvFile(?string $path, string $revealScript = 'deploy/secrets/open-env.php'): self
    {
        $clone = clone $this;
        $clone->sealedEnvFile = ($path === null || $path === '') ? null : $path;
        $clone->sealedEnvRevealScript = $revealScript;

        return $clone;
    }

    /** @param list<array{name: string, run: string}> $steps */
    public function bootstrapSteps(array $steps): self
    {
        $clone = clone $this;
        $clone->bootstrapSteps = $steps;

        return $clone;
    }

    /**
     * Convenience: prepend a `cp <from> <to>` bootstrap step so boot-dependent jobs (test,
     * static-analysis, agnosticism) have an env file before the DI container compiles `%env()%`.
     */
    public function prepareEnvFile(string $from = '.env.example', string $to = '.env'): self
    {
        $clone = clone $this;
        $clone->bootstrapSteps = [
            ['name' => 'Prepare application env file', 'run' => sprintf('cp %s %s', $from, $to)],
            ...$clone->bootstrapSteps,
        ];

        return $clone;
    }

    public function emitStaticAnalysis(bool $enabled): self
    {
        $clone = clone $this;
        $clone->emitStaticAnalysis = $enabled;

        return $clone;
    }

    public function emitAgnosticism(bool $enabled): self
    {
        $clone = clone $this;
        $clone->emitAgnosticism = $enabled;

        return $clone;
    }

    public function staticAnalysisMode(QualityMode $mode): self
    {
        $clone = clone $this;
        $clone->staticAnalysisMode = $mode;

        return $clone;
    }

    /**
     * Console commands run on the target after provision and before cutover — the seam for package
     * installers whose portable migration cannot express engine-specific DDL (e.g.
     * `vortos:search:pg:install`) and app-level seeds (e.g. `vortos:auth:seed --prune`).
     *
     * Pass the bare console command; the emitter adds `php bin/console` and the docker wrapper.
     * Commands must be idempotent — they run on every deploy.
     *
     * @param list<string> $commands
     */
    public function preCutoverCommands(array $commands): self
    {
        $clone = clone $this;
        $clone->preCutoverCommands = $commands;

        return $clone;
    }

    /**
     * Secret env files scoped to named compose services (RC-4), materialised by the deploy one-shot
     * before the topology sync. See {@see SealedServiceEnv}.
     */
    public function sealedServiceEnvs(SealedServiceEnv ...$envs): self
    {
        $clone = clone $this;
        $clone->sealedServiceEnvs = array_values($envs);

        return $clone;
    }

    /**
     * Service runtime envs derived from the app-wide sealed env by an allowlist of names (RC-7),
     * materialised by the deploy one-shot before the topology sync. See {@see \Vortos\Pipeline\Model\DerivedServiceEnv}.
     */
    public function derivedServiceEnvs(\Vortos\Pipeline\Model\DerivedServiceEnv ...$envs): self
    {
        $clone = clone $this;
        $clone->derivedServiceEnvs = array_values($envs);

        return $clone;
    }

    /**
     * Host env files holding the identity sealed files are opened with, declared so the topology policy
     * can account for them. See {@see RootOfTrustEnvFile}.
     */
    public function rootOfTrustEnvFiles(RootOfTrustEnvFile ...$files): self
    {
        $clone = clone $this;
        $clone->rootOfTrustEnvFiles = array_values($files);

        return $clone;
    }

    /**
     * Secret env files only the deploy one-shots read — the database owner credential that runs migrations and
     * grants, which no running service may hold. See {@see \Vortos\Pipeline\Model\SealedToolingEnv}.
     */
    public function sealedToolingEnvs(\Vortos\Pipeline\Model\SealedToolingEnv ...$envs): self
    {
        $clone = clone $this;
        $clone->sealedToolingEnvs = array_values($envs);

        return $clone;
    }

    /** Project-relative compose topology checked by `pipeline:topology:check`. */
    public function composeTopologyPath(string $path): self
    {
        $clone = clone $this;
        $clone->composeTopologyPath = $path;

        return $clone;
    }

    /**
     * Project files/directories the topology bind-mounts, copied from the signed image by the topology
     * sync (RC-3). See {@see SyncedHostPath}.
     */
    public function syncedHostPaths(SyncedHostPath ...$paths): self
    {
        $clone = clone $this;
        $clone->syncedHostPaths = array_values($paths);

        return $clone;
    }

    /**
     * Absolute host paths a service bind-mounts that the pipeline does not deliver, declared with
     * audience, access and reason (RC-3). See {@see HostSystemBind}.
     */
    public function hostSystemBinds(HostSystemBind ...$binds): self
    {
        $clone = clone $this;
        $clone->hostSystemBinds = array_values($binds);

        return $clone;
    }

    /**
     * Long-running images built from each release, scanned, signed, verified and run by digest (RC-9).
     * See {@see AuxiliaryImage}.
     */
    public function auxiliaryImages(AuxiliaryImage ...$images): self
    {
        $clone = clone $this;
        $clone->auxiliaryImages = array_values($images);

        return $clone;
    }

    /**
     * Images built on demand into the application repository and run by a committed digest (RC-5).
     * See {@see \Vortos\Pipeline\Model\PinnedImage}.
     */
    /**
     * The host-declaration check script every deploy runs against the host, read-only, warning on drift.
     * See {@see PipelineDefinition::$hostDeclarationCheck}.
     */
    public function hostDeclarationCheck(\Vortos\Pipeline\Model\ProjectPath $script): self
    {
        $clone = clone $this;
        $clone->hostDeclarationCheck = $script;

        return $clone;
    }

    public function pinnedImages(\Vortos\Pipeline\Model\PinnedImage ...$images): self
    {
        $clone = clone $this;
        $clone->pinnedImages = array_values($images);

        return $clone;
    }

    public function agnosticismMode(QualityMode $mode): self
    {
        $clone = clone $this;
        $clone->agnosticismMode = $mode;

        return $clone;
    }

    public function build(): PipelineDefinition
    {
        return new PipelineDefinition(
            emitter: $this->emitter,
            phpVersion: $this->phpVersion,
            nodeVersion: $this->nodeVersion,
            phpExtensions: $this->phpExtensions,
            environments: $this->environments,
            benchmark: $this->benchmark,
            uiBuild: $this->uiBuild,
            uiBuildPath: $this->uiBuildPath,
            splitPackageOverrides: $this->splitPackageOverrides,
            defaultTimeoutMinutes: $this->defaultTimeoutMinutes,
            targetArch: $this->targetArch,
            imageRepository: $this->imageRepository,
            buildMode: $this->buildMode,
            nativeRunnerLabel: $this->nativeRunnerLabel,
            oidc: $this->oidc,
            posture: $this->posture,
            baseImageDigest: $this->baseImageDigest,
            emitSbom: $this->emitSbom,
            sbomContinueOnError: $this->sbomContinueOnError,
            syncComposeTopology: $this->syncComposeTopology,
            syncComposeTopologyApply: $this->syncComposeTopologyApply,
            dockerfilePath: $this->dockerfilePath,
            serveTarget: $this->serveTarget,
            opsTarget: $this->opsTarget,
            opsScanIgnoreFile: $this->opsScanIgnoreFile,
            emitScanGate: $this->emitScanGate,
            emitSign: $this->emitSign,
            buildCache: $this->buildCache,
            verifySignatureBeforeRelease: $this->verifySignatureBeforeRelease,
            registryProvider: $this->registryProvider,
            workflowFilename: $this->workflowFilename,
            workflowName: $this->workflowName,
            testCommand: $this->testCommand,
            analyseCommand: $this->analyseCommand,
            testServiceContainers: $this->testServiceContainers,
            testSteps: $this->testSteps,
            deploymentBranch: $this->deploymentBranch,
            releaseTrigger: $this->releaseTrigger,
            remoteDeployDir: $this->remoteDeployDir,
            appNetwork: $this->appNetwork,
            networks: $this->networks,
            runtimeEnvFiles: $this->runtimeEnvFiles,
            runtimeFileSecretDirs: $this->runtimeFileSecretDirs,
            sealedEnvFile: $this->sealedEnvFile,
            sealedEnvRevealScript: $this->sealedEnvRevealScript,
            bootstrapSteps: $this->bootstrapSteps,
            emitStaticAnalysis: $this->emitStaticAnalysis,
            emitAgnosticism: $this->emitAgnosticism,
            staticAnalysisMode: $this->staticAnalysisMode,
            agnosticismMode: $this->agnosticismMode,
            preCutoverCommands: $this->preCutoverCommands,
            sealedServiceEnvs: $this->sealedServiceEnvs,
            rootOfTrustEnvFiles: $this->rootOfTrustEnvFiles,
            sealedToolingEnvs: $this->sealedToolingEnvs,
            derivedServiceEnvs: $this->derivedServiceEnvs,
            composeTopologyPath: $this->composeTopologyPath,
            syncedHostPaths: $this->syncedHostPaths,
            hostSystemBinds: $this->hostSystemBinds,
            auxiliaryImages: $this->auxiliaryImages,
            pinnedImages: $this->pinnedImages,
            hostDeclarationCheck: $this->hostDeclarationCheck,
            runnerVariables: $this->runnerVariables ?? new RunnerVariables(),
        );
    }
}
