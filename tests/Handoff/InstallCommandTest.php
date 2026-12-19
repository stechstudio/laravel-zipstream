<?php

namespace STS\ZipStream\Tests\Handoff;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Filesystem\Filesystem;
use Orchestra\Testbench\TestCase;
use STS\ZipStream\Handoff\Server;
use STS\ZipStream\ZipStreamServiceProvider;

class InstallCommandTest extends TestCase
{
    const RELEASES = 'https://github.com/stechstudio/zipstream-server/releases/download';

    protected string $tmp;

    protected array $history = [];

    protected MockHandler $mock;

    protected FakeServer $server;

    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp = realpath(sys_get_temp_dir()).'/zs-install-'.bin2hex(random_bytes(4));
        mkdir($this->tmp);
        config([
            'zipstream.handoff.enabled' => true,
            'zipstream.handoff.local.path' => $this->tmp.'/zipstream',
            'zipstream.handoff.key' => 'app1',
            'zipstream.handoff.secret' => 'secret1',
        ]);

        $this->mock = new MockHandler();
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $this->app->instance('zipstream.handoff.http', new Client(['handler' => $stack]));

        $this->server = new FakeServer();
        $this->app->instance(Server::class, $this->server);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->tmp);

        parent::tearDown();
    }

    /** Queue one release's checksums.txt and .gz, as GitHub would serve them. */
    protected function release(string $binary, ?string $checksums = null): void
    {
        $gz = gzencode($binary, 9);
        $checksums ??= hash('sha256', $gz)."  zipstream-local-linux-amd64.gz\n"
            .hash('sha256', $binary)."  zipstream-local-linux-amd64\n";

        $this->mock->append(new Response(200, [], $checksums), new Response(200, [], $gz));
    }

    protected function install(string $version, string $binary = 'binary'): void
    {
        config(['zipstream.handoff.local.version' => $version]);
        $this->release($binary);
        $this->artisan('zipstream:install')->assertExitCode(0);
    }

    protected function bin(string $file = ''): string
    {
        return $this->tmp.'/zipstream/bin'.($file === '' ? '' : '/'.$file);
    }

    /** Everything in bin/ except the lock file. */
    protected function binFiles(): array
    {
        return array_values(array_diff(scandir($this->bin()), ['.', '..', '.lock']));
    }

    protected function running(string $build, ?string $hash = null): array
    {
        return ['versions' => [1], 'build' => $build, 'config_hash' => $hash ?? $this->server->configHash(), 'active' => 0];
    }

    public function test_fresh_install()
    {
        $this->release('the binary');

        $this->artisan('zipstream:install')
            ->expectsOutputToContain('Installed zipstream-server 1.2.1.')
            ->assertExitCode(0);

        $this->assertSame([
            self::RELEASES.'/v1.2.1/checksums.txt',
            self::RELEASES.'/v1.2.1/zipstream-local-linux-amd64.gz',
        ], array_map(fn ($t) => (string) $t['request']->getUri(), $this->history));
        $this->assertSame('the binary', file_get_contents($this->bin('zipstream-local-1.2.1')));
        $this->assertSame(0755, fileperms($this->bin('zipstream-local-1.2.1')) & 0777);
        $this->assertSame('zipstream-local-1.2.1', readlink($this->bin('current')));
        $this->assertSame('1.2.1', $this->server->installedVersion());
        $this->assertFileExists($this->tmp.'/zipstream/config.json');
        $this->assertSame(['current', 'zipstream-local-1.2.1'], $this->binFiles());
    }

    public function test_second_run_makes_no_requests()
    {
        $this->install('1.0.0');

        $this->artisan('zipstream:install')
            ->doesntExpectOutputToContain('Installed')
            ->assertExitCode(0);

        $this->assertCount(2, $this->history);
    }

    public function test_force_reinstalls()
    {
        $this->install('1.0.0', 'old');
        $this->release('new');

        $this->artisan('zipstream:install --force')->assertExitCode(0);

        $this->assertCount(4, $this->history);
        $this->assertSame('new', file_get_contents($this->bin('zipstream-local-1.0.0')));
    }

    public function test_installed_but_not_current_relinks_without_downloading()
    {
        $this->install('1.0.0');
        $this->install('1.1.0');
        config(['zipstream.handoff.local.version' => '1.0.0']);

        $this->artisan('zipstream:install')->assertExitCode(0);

        $this->assertCount(4, $this->history);
        $this->assertSame('zipstream-local-1.0.0', readlink($this->bin('current')));
    }

    public function test_checksum_mismatch_installs_nothing()
    {
        $this->release('the binary', str_repeat('a', 64)."  zipstream-local-linux-amd64.gz\n");

        $this->artisan('zipstream:install')
            ->expectsOutputToContain("doesn't match its checksum")
            ->assertExitCode(1);

        $this->assertSame([], $this->binFiles());
    }

    public function test_release_without_a_checksum_line_installs_nothing()
    {
        $this->release('the binary', str_repeat('a', 64)."  zipstream-local-darwin-arm64.gz\n");

        $this->artisan('zipstream:install')
            ->expectsOutputToContain('has no checksum for zipstream-local-linux-amd64.gz')
            ->assertExitCode(1);

        $this->assertSame([], $this->binFiles());
    }

    public function test_checksums_may_mark_binary_mode()
    {
        $gz = gzencode('the binary');
        $this->mock->append(
            new Response(200, [], hash('sha256', $gz)." *zipstream-local-linux-amd64.gz\r\n"),
            new Response(200, [], $gz),
        );

        $this->artisan('zipstream:install')->assertExitCode(0);

        $this->assertSame('the binary', file_get_contents($this->bin('zipstream-local-1.2.1')));
    }

    public function test_failed_download_keeps_the_old_version()
    {
        $this->install('1.0.0');
        config(['zipstream.handoff.local.version' => '1.1.0']);
        $this->mock->append(
            new Response(200, [], str_repeat('a', 64)."  zipstream-local-linux-amd64.gz\n"),
            new ConnectException('Connection reset', new Request('GET', 'x')),
        );

        $this->artisan('zipstream:install')
            ->expectsOutputToContain('Connection reset')
            ->assertExitCode(1);

        $this->assertSame('zipstream-local-1.0.0', readlink($this->bin('current')));
        $this->assertSame(['current', 'zipstream-local-1.0.0'], $this->binFiles());
    }

    public function test_missing_release()
    {
        config(['zipstream.handoff.local.version' => '9.9.9']);
        $this->mock->append(new Response(404, [], 'Not Found'));

        $this->artisan('zipstream:install')
            ->expectsOutputToContain('There is no zipstream-server release v9.9.9 for linux-amd64')
            ->assertExitCode(1);

        $this->assertSame([], $this->binFiles());
    }

    public function test_other_http_errors()
    {
        $this->mock->append(new Response(503));

        $this->artisan('zipstream:install')
            ->expectsOutputToContain('HTTP 503')
            ->assertExitCode(1);
    }

    public function test_release_built_by_the_workflow_installs()
    {
        // The same commands as .github/workflows/release.yml in zipstream-server.
        $dist = $this->tmp.'/dist';
        mkdir($dist);
        file_put_contents($dist.'/zipstream-local-linux-amd64', random_bytes(4096));
        $sha256sum = trim((string) shell_exec('command -v sha256sum')) ?: 'shasum -a 256';
        exec('cd '.escapeshellarg($dist).' && gzip -k9 zipstream-local-linux-amd64 && '.$sha256sum.' * > checksums.txt', $out, $code);
        $this->assertSame(0, $code);

        $this->mock->append(
            new Response(200, [], file_get_contents($dist.'/checksums.txt')),
            new Response(200, [], file_get_contents($dist.'/zipstream-local-linux-amd64.gz')),
        );

        $this->artisan('zipstream:install')->assertExitCode(0);

        $this->assertFileEquals($dist.'/zipstream-local-linux-amd64', $this->bin('zipstream-local-1.2.1'));
    }

    public function test_keeps_current_and_previous_versions()
    {
        $this->install('1.0.0');
        $this->install('1.1.0');
        $this->install('1.2.0');

        $this->assertSame(['current', 'zipstream-local-1.1.0', 'zipstream-local-1.2.0'], $this->binFiles());
    }

    public function test_installs_a_local_binary()
    {
        $file = $this->tmp.'/zipstream-local';
        file_put_contents($file, "#!/bin/sh\necho v2.0.0\n");
        chmod($file, 0755);

        $this->artisan('zipstream:install', ['--binary' => $file])
            ->expectsOutputToContain('Installed zipstream-server 2.0.0.')
            ->assertExitCode(0);

        $this->assertCount(0, $this->history);
        $this->assertFileEquals($file, $this->bin('zipstream-local-2.0.0'));
        $this->assertSame('zipstream-local-2.0.0', readlink($this->bin('current')));
    }

    public function test_local_binary_must_report_a_version()
    {
        $file = $this->tmp.'/not-it';
        file_put_contents($file, "#!/bin/sh\nexit 3\n");
        chmod($file, 0755);

        $this->artisan('zipstream:install', ['--binary' => $file])
            ->expectsOutputToContain("Couldn't read a version")
            ->assertExitCode(1);

        $this->assertSame([], $this->binFiles());
    }

    public function test_unsupported_platform()
    {
        $this->server->os = 'Windows';

        $this->artisan('zipstream:install')
            ->expectsOutputToContain('Linux and macOS')
            ->assertExitCode(1);

        $this->assertCount(0, $this->history);
    }

    public function test_running_server_that_matches_is_left_alone()
    {
        $this->install('1.0.0');
        $this->server->healthReplies = [$this->running('v1.0.0')];
        $this->server->reloadResult = true;

        $this->artisan('zipstream:install')
            ->expectsOutputToContain('zipstream-server 1.0.0 is installed and running.')
            ->assertExitCode(0);

        $this->assertSame(0, $this->server->reloads);
    }

    public function test_changed_config_reloads()
    {
        $this->install('1.0.0');
        $this->server->healthReplies = [$this->running('v1.0.0', 'stale')];
        $this->server->reloadResult = true;

        $this->artisan('zipstream:install')
            ->expectsOutputToContain('Reloaded zipstream-server to 1.0.0.')
            ->assertExitCode(0);

        $this->assertSame(1, $this->server->reloads);
    }

    public function test_new_version_reloads()
    {
        $this->install('1.0.0');
        $this->server->healthReplies = [fn () => $this->running('v1.0.0')];
        $this->server->reloadResult = true;
        config(['zipstream.handoff.local.version' => '1.1.0']);
        $this->release('new');

        $this->artisan('zipstream:install')->assertExitCode(0);

        $this->assertSame(1, $this->server->reloads);
    }

    public function test_failed_reload_warns_and_succeeds()
    {
        $this->install('1.0.0');
        $this->server->healthReplies = [$this->running('v0.9.0')];
        $this->server->reloadResult = false;

        $this->artisan('zipstream:install')
            ->expectsOutputToContain("zipstream-server didn't reload within 15 seconds; v0.9.0 is still serving. Check the daemon's log.")
            ->assertExitCode(0);
    }

    public function test_no_reload_option()
    {
        $this->install('1.0.0');
        $this->server->healthReplies = [$this->running('v0.9.0')];
        $this->server->reloadResult = true;

        $this->artisan('zipstream:install --no-reload')
            ->expectsOutputToContain('php artisan zipstream:reload')
            ->assertExitCode(0);

        $this->assertSame(0, $this->server->reloads);
    }

    public function test_first_install_prints_setup_steps()
    {
        $this->release('the binary');
        $socket = $this->tmp.'/zipstream/server.sock';

        $this->artisan('zipstream:install')
            ->expectsOutputToContain('php artisan zipstream:serve')
            ->expectsOutputToContain('location /_zipstream/ {')
            ->expectsOutputToContain("proxy_pass http://unix:{$socket}:/zips/;")
            ->expectsOutputToContain('php artisan zipstream:handoff-check')
            ->assertExitCode(0);
    }

    public function test_first_install_with_handoff_off_says_to_turn_it_on()
    {
        config(['zipstream.handoff.enabled' => false]);
        $this->release('the binary');

        $this->artisan('zipstream:install')
            ->expectsOutputToContain('Add ZIPSTREAM_HANDOFF_ENABLED=true to .env')
            ->expectsOutputToContain('php artisan zipstream:serve')
            ->assertExitCode(0);

        $this->assertSame('zipstream-local-1.2.1', readlink($this->bin('current')));
    }

    public function test_later_install_with_handoff_off_skips_the_health_check()
    {
        config(['zipstream.handoff.enabled' => false]);
        $this->install('1.0.0');
        $this->server->healthReplies = [$this->running('v0.9.0')];

        $this->artisan('zipstream:install')
            ->expectsOutputToContain('Add ZIPSTREAM_HANDOFF_ENABLED=true to .env')
            ->doesntExpectOutputToContain('location /_zipstream/')
            ->assertExitCode(0);

        $this->assertSame(0, $this->server->reloads);
    }

    public function test_later_installs_skip_setup_steps()
    {
        $this->install('1.0.0');

        $this->artisan('zipstream:install')
            ->doesntExpectOutputToContain('location /_zipstream/')
            ->expectsOutputToContain('zipstream-server 1.0.0 is installed, but not running.')
            ->assertExitCode(0);
    }

    public function test_setup_steps_keep_their_indentation()
    {
        $this->release('the binary');

        \Illuminate\Support\Facades\Artisan::call('zipstream:install');
        $output = \Illuminate\Support\Facades\Artisan::output();

        $this->assertStringContainsString("\n    php artisan zipstream:serve\n", $output);
        $this->assertStringContainsString("\n        internal;\n", $output);
    }
}
