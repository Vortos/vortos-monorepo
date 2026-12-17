<?php

declare(strict_types=1);

namespace Vortos\Deploy\Tests\Unit\Compose;

use PHPUnit\Framework\TestCase;
use Vortos\Deploy\Compose\ComposeFile;
use Vortos\Deploy\Registry\ImageReference;
use Vortos\Deploy\Runtime\ResourceLimits;
use Vortos\Deploy\Runtime\RuntimeServiceSpec;
use Vortos\Deploy\Target\ActiveColor;

final class ComposeFileTest extends TestCase
{
    private static function digestPinnedImage(): ImageReference
    {
        return new ImageReference('myrepo/app', 'latest', 'sha256:' . str_repeat('ab', 32));
    }

    private static function spec(): RuntimeServiceSpec
    {
        return new RuntimeServiceSpec(
            command: ['frankenphp', 'run', '--config', '/etc/frankenphp/Caddyfile'],
            containerPort: 8080,
            envFiles: ['/opt/vortos/.env.prod'],
            workerCommand: ['/usr/bin/supervisord', '-c', '/etc/supervisord.conf'],
            environment: ['SERVER_NAME' => ':8080'],
        );
    }

    public function test_rejects_non_digest_pinned_image(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ComposeFile(
            'project',
            ActiveColor::Blue,
            new ImageReference('repo', 'latest'),
            self::spec(),
        );
    }

    public function test_to_array_structure(): void
    {
        $compose = new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), self::spec());

        $array = $compose->toArray();

        $this->assertArrayHasKey('services', $array);
        $this->assertArrayHasKey('app-blue', $array['services']);
        $this->assertArrayHasKey('worker-blue', $array['services']);
        $this->assertArrayHasKey('networks', $array);
    }

    /**
     * Both colors must carry an explicit descriptor limit. Without one they inherit the Docker
     * daemon's stock soft 'nofile' of 1024, which caps each container at a few hundred concurrent
     * connections and fails as "too many open files" — with idle CPU, and on no dashboard.
     */
    public function test_both_services_declare_raised_descriptor_limits(): void
    {
        $compose = new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), self::spec());

        $services = $compose->toArray()['services'];

        foreach (['app-blue', 'worker-blue'] as $service) {
            $this->assertArrayHasKey('ulimits', $services[$service], $service . ' must declare ulimits');
            $this->assertGreaterThan(
                1024,
                $services[$service]['ulimits']['nofile']['soft'],
                $service . ' must not inherit the stock daemon descriptor limit',
            );
        }
    }

    public function test_explicit_resource_limits_reach_the_rendered_compose(): void
    {
        $spec = new RuntimeServiceSpec(resourceLimits: ResourceLimits::nofile(20000, 30000));
        $compose = new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), $spec);

        $services = $compose->toArray()['services'];

        $expected = ['nofile' => ['soft' => 20000, 'hard' => 30000]];
        $this->assertSame($expected, $services['app-blue']['ulimits']);
        $this->assertSame($expected, $services['worker-blue']['ulimits']);
    }

    public function test_memory_limits_are_absent_unless_declared(): void
    {
        $compose = new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), self::spec());

        $services = $compose->toArray()['services'];

        // Unlimited stays the default: a deployment that has not sized its containers must not have
        // a number invented for it, because a limit set too low presents as a boot loop.
        $this->assertArrayNotHasKey('mem_limit', $services['app-blue']);
        $this->assertArrayNotHasKey('mem_limit', $services['worker-blue']);
    }

    public function test_declared_memory_limits_reach_both_colors_independently(): void
    {
        // The two colors are sized separately on purpose: a process-per-consumer worker grows with
        // the topic count, not with traffic, so it is routinely an order of magnitude larger than
        // the app it serves.
        $spec = new RuntimeServiceSpec(
            resourceLimits: ResourceLimits::defaults()->withMemory(1073741824, 8589934592),
        );
        $compose = new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), $spec);

        $services = $compose->toArray()['services'];

        $this->assertSame(1073741824, $services['app-blue']['mem_limit']);
        $this->assertSame(8589934592, $services['worker-blue']['mem_limit']);
    }

    public function test_only_the_declared_color_gets_a_limit(): void
    {
        $spec = new RuntimeServiceSpec(
            resourceLimits: ResourceLimits::defaults()->withMemory(null, 8589934592),
        );
        $compose = new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), $spec);

        $services = $compose->toArray()['services'];

        $this->assertArrayNotHasKey('mem_limit', $services['app-blue']);
        $this->assertSame(8589934592, $services['worker-blue']['mem_limit']);
    }

    public function test_a_memory_limit_too_small_to_boot_is_refused(): void
    {
        // 32 MiB: far more likely a unit mistake than a decision, and PHP will not finish booting
        // in it — so the limit would surface as a restart loop rather than as a ceiling.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/at least .* bytes/');

        ResourceLimits::defaults()->withMemory(null, 33554432);
    }

    public function test_worker_healthcheck_overrides_inherited_http_check(): void
    {
        // GAP-G: the worker service must always emit an explicit healthcheck so it never inherits the
        // base image's HTTP HEALTHCHECK. Default supervisord worker ⇒ a supervisorctl-based check.
        $array = (new ComposeFile('p', ActiveColor::Blue, self::digestPinnedImage(), self::spec()))->toArray();

        $worker = $array['services']['worker-blue'];
        $this->assertArrayHasKey('healthcheck', $worker);
        $this->assertSame('CMD-SHELL', $worker['healthcheck']['test'][0]);
        $this->assertStringContainsString('supervisorctl', $worker['healthcheck']['test'][1]);
    }

    public function test_app_emits_readiness_healthcheck(): void
    {
        // The app service overrides the base image's liveness-only HTTP check with a real readiness
        // probe of the canonical /health/ready contract on the container port — the signal the worker
        // gates on. Without it the container flips healthy the moment the HTTP server binds.
        $array = (new ComposeFile('p', ActiveColor::Blue, self::digestPinnedImage(), self::spec()))->toArray();

        $health = $array['services']['app-blue']['healthcheck'];
        $this->assertSame('CMD-SHELL', $health['test'][0]);
        $this->assertStringContainsString('curl', $health['test'][1]);
        $this->assertStringContainsString('/health/ready', $health['test'][1]);
        $this->assertStringContainsString('8080', $health['test'][1]);
    }

    public function test_worker_depends_on_app_service_healthy(): void
    {
        // The consumer fan-out must not start until the app color is genuinely ready, else a cold-start
        // stampede races the readiness gate. Compose holds the worker until app is 'service_healthy'.
        $array = (new ComposeFile('p', ActiveColor::Green, self::digestPinnedImage(), self::spec()))->toArray();

        $this->assertSame(
            ['app-green' => ['condition' => 'service_healthy']],
            $array['services']['worker-green']['depends_on'],
        );
    }

    public function test_worker_has_no_depends_on_when_app_healthcheck_disabled(): void
    {
        // A custom non-HTTP app can disable its readiness healthcheck; with no readiness signal to wait
        // on, the worker cannot gate on it and falls back to co-booting (prior behaviour).
        $spec = new RuntimeServiceSpec(
            command: ['some', 'custom', 'server'],
            appHealthcheck: \Vortos\Deploy\Runtime\AppHealthcheck::disabled(),
        );
        $array = (new ComposeFile('p', ActiveColor::Blue, self::digestPinnedImage(), $spec))->toArray();

        $this->assertSame(['disable' => true], $array['services']['app-blue']['healthcheck']);
        $this->assertArrayNotHasKey('depends_on', $array['services']['worker-blue']);
    }

    public function test_custom_worker_emits_disabled_healthcheck(): void
    {
        $spec = new RuntimeServiceSpec(
            command: ['frankenphp', 'run'],
            workerCommand: ['php', 'bin/console', 'messenger:consume'],
        );
        $array = (new ComposeFile('p', ActiveColor::Green, self::digestPinnedImage(), $spec))->toArray();

        $this->assertSame(['disable' => true], $array['services']['worker-green']['healthcheck']);
    }

    public function test_file_secrets_render_read_only_volumes_on_app_and_worker(): void
    {
        $spec = new RuntimeServiceSpec(
            fileSecrets: [
                new \Vortos\Deploy\Runtime\FileSecret('jwt', '/run/secrets/jwt.pem', '/run/vortos-secrets/jwt'),
            ],
        );

        $array = (new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), $spec))->toArray();

        $expected = ['/run/vortos-secrets/jwt:/run/secrets/jwt.pem:ro'];
        self::assertSame($expected, $array['services']['app-blue']['volumes']);
        self::assertSame($expected, $array['services']['worker-blue']['volumes']);
    }

    public function test_no_volumes_key_when_no_file_secrets(): void
    {
        $array = (new ComposeFile('p', ActiveColor::Blue, self::digestPinnedImage(), self::spec()))->toArray();

        self::assertArrayNotHasKey('volumes', $array['services']['app-blue']);
    }

    public function test_renders_real_command_never_a_stub(): void
    {
        $compose = new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), self::spec());
        $array = $compose->toArray();

        // B16: the command is the app's real argv, never the hardcoded `php-server` stub.
        $this->assertSame(
            ['frankenphp', 'run', '--config', '/etc/frankenphp/Caddyfile'],
            $array['services']['app-blue']['command'],
        );
        $this->assertNotSame('php-server', $array['services']['app-blue']['command']);
    }

    public function test_app_color_is_internal_only_no_host_ports(): void
    {
        $compose = new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), self::spec());
        $array = $compose->toArray();

        // Edge-router topology: colors publish NO host ports; they only `expose` the container port.
        $this->assertArrayNotHasKey('ports', $array['services']['app-blue']);
        $this->assertSame(['8080'], $array['services']['app-blue']['expose']);
    }

    public function test_networks_are_external(): void
    {
        $compose = new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), self::spec());
        $array = $compose->toArray();

        $this->assertSame(['external' => true], $array['networks']['vortos-net']);
    }

    public function test_both_services_share_same_image(): void
    {
        $compose = new ComposeFile('vortos-app-green', ActiveColor::Green, self::digestPinnedImage(), self::spec());

        $array = $compose->toArray();
        $this->assertSame(
            $array['services']['app-green']['image'],
            $array['services']['worker-green']['image'],
        );
    }

    public function test_image_is_digest_pinned_in_output(): void
    {
        $compose = new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), self::spec());

        $array = $compose->toArray();
        $this->assertStringContainsString('sha256:', $array['services']['app-blue']['image']);
    }

    public function test_env_file_wired_into_both_services(): void
    {
        $compose = new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), self::spec());

        $array = $compose->toArray();
        // B16: without env_file the color booted with none of its DB/secrets config.
        $this->assertContains('/opt/vortos/.env.prod', $array['services']['app-blue']['env_file']);
        $this->assertContains('/opt/vortos/.env.prod', $array['services']['worker-blue']['env_file']);
    }

    public function test_app_environment_applied_to_app_service_only(): void
    {
        $compose = new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), self::spec());
        $array = $compose->toArray();

        $this->assertSame(':8080', $array['services']['app-blue']['environment']['SERVER_NAME']);
        $this->assertArrayNotHasKey('environment', $array['services']['worker-blue']);
    }

    /** A deployment fact both colors' services need (a shared hub's address) reaches the worker, and only what was declared. */
    public function test_worker_environment_applied_to_worker_service_only(): void
    {
        $spec = new RuntimeServiceSpec(
            command: ['frankenphp', 'run'],
            environment: ['SERVER_NAME' => ':8080', 'HUB' => 'http://hub:8080'],
            workerEnvironment: ['HUB' => 'http://hub:8080'],
        );
        $array = (new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), $spec))->toArray();

        self::assertSame(['HUB' => 'http://hub:8080'], $array['services']['worker-blue']['environment']);
        self::assertSame(':8080', $array['services']['app-blue']['environment']['SERVER_NAME']);
    }

    public function test_no_env_file_when_spec_has_none(): void
    {
        $spec = new RuntimeServiceSpec(
            command: ['frankenphp', 'run'],
            envFiles: [],
        );
        $compose = new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), $spec);

        $array = $compose->toArray();
        $this->assertArrayNotHasKey('env_file', $array['services']['app-blue']);
    }

    public function test_a_locked_spec_hardens_both_colors_and_joins_every_network(): void
    {
        $spec = new RuntimeServiceSpec(
            networks: ['vortos-net', 'vortos-edge'],
            hardening: \Vortos\Deploy\Runtime\ContainerHardening::locked(['/tmp', '/var/www/html/var'], 1000, 1000),
        );
        $compose = (new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), $spec))->toArray();

        foreach (['app-blue', 'worker-blue'] as $service) {
            $this->assertSame(['ALL'], $compose['services'][$service]['cap_drop'], $service);
            $this->assertTrue($compose['services'][$service]['read_only'], $service);
            $this->assertSame(['/tmp:uid=1000,gid=1000,mode=0700', '/var/www/html/var:uid=1000,gid=1000,mode=0700'], $compose['services'][$service]['tmpfs'], $service);
            $this->assertSame(['vortos-net', 'vortos-edge'], $compose['services'][$service]['networks'], $service);
        }

        $this->assertSame(['vortos-net', 'vortos-edge'], array_keys($compose['networks']));
    }

    public function test_an_unhardened_spec_renders_as_before(): void
    {
        $compose = (new ComposeFile('vortos-app-blue', ActiveColor::Blue, self::digestPinnedImage(), self::spec()))->toArray();

        $this->assertArrayNotHasKey('cap_drop', $compose['services']['app-blue']);
        $this->assertArrayNotHasKey('read_only', $compose['services']['worker-blue']);
    }
}
