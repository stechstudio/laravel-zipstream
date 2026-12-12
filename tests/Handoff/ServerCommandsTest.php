<?php

namespace STS\ZipStream\Tests\Handoff;

use Illuminate\Filesystem\Filesystem;
use Orchestra\Testbench\TestCase;
use STS\ZipStream\Handoff\Server;
use STS\ZipStream\ZipStreamServiceProvider;

class ServerCommandsTest extends TestCase
{
    protected string $tmp;

    protected FakeServer $server;

    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp = realpath(sys_get_temp_dir()).'/zs-cmd-'.bin2hex(random_bytes(4));
        mkdir($this->tmp);
        config([
            'zipstream.handoff.enabled' => true,
            'zipstream.handoff.local.path' => $this->tmp.'/zipstream',
            'zipstream.handoff.key' => 'app1',
            'zipstream.handoff.secret' => 'secret1',
        ]);

        $this->server = new FakeServer();
        $this->app->instance(Server::class, $this->server);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->tmp);

        parent::tearDown();
    }

    protected function installed(): void
    {
        $this->server->prepare();
        symlink('zipstream-local-1.0.0', $this->server->currentLink());
    }

    protected function running(): array
    {
        return [
            'versions' => [1],
            'build' => 'v1.0.0',
            'started_at' => gmdate('Y-m-d\TH:i:s', time() - 7230).'.123456789Z',
            'config_hash' => 'abc',
            'active' => 2,
            'pid' => 123,
        ];
    }

    public function test_local_commands_refuse_the_service_driver()
    {
        config(['zipstream.handoff.driver' => 'service', 'zipstream.handoff.service.url' => 'https://zips.test']);

        foreach (['zipstream:install', 'zipstream:serve', 'zipstream:reload', 'zipstream:status'] as $command) {
            $this->artisan($command)
                ->expectsOutputToContain('the service driver uses a server on another box')
                ->assertExitCode(1);
        }

        $this->assertDirectoryDoesNotExist($this->tmp.'/zipstream');
    }

    public function test_serve_replaces_php_with_the_current_link()
    {
        $this->installed();

        $this->artisan('zipstream:serve')->assertExitCode(0);

        $this->assertSame([
            $this->tmp.'/zipstream/bin/current',
            ['-config', $this->tmp.'/zipstream/config.json'],
        ], $this->server->execd);
        $this->assertFileExists($this->tmp.'/zipstream/config.json');
    }

    public function test_serve_needs_handoff_enabled()
    {
        $this->installed();
        config(['zipstream.handoff.enabled' => false]);

        $this->artisan('zipstream:serve')
            ->expectsOutputToContain('ZIPSTREAM_HANDOFF_ENABLED')
            ->assertExitCode(1);

        $this->assertNull($this->server->execd);
    }

    public function test_serve_needs_a_secret()
    {
        $this->installed();
        config(['zipstream.handoff.secret' => null, 'app.key' => null]);

        $this->artisan('zipstream:serve')
            ->expectsOutputToContain('APP_KEY')
            ->assertExitCode(1);

        $this->assertNull($this->server->execd);
    }

    public function test_serve_needs_an_install()
    {
        $this->artisan('zipstream:serve')
            ->expectsOutputToContain('Run php artisan zipstream:install first.')
            ->assertExitCode(1);

        $this->assertNull($this->server->execd);
    }

    public function test_serve_refuses_a_socket_path_too_long_for_the_os()
    {
        $this->installed();
        config(['zipstream.handoff.local.socket' => '/tmp/'.str_repeat('s', 103)]);

        $this->artisan('zipstream:serve')
            ->expectsOutputToContain('is too long for a Unix socket. Set ZIPSTREAM_HANDOFF_SOCKET to a shorter path.')
            ->assertExitCode(1);

        $this->assertNull($this->server->execd);
    }

    public function test_serve_accepts_the_longest_socket_path_the_os_allows()
    {
        $this->installed();
        $max = PHP_OS_FAMILY === 'Darwin' ? 103 : 107;
        config(['zipstream.handoff.local.socket' => '/tmp/'.str_repeat('s', $max - 5)]);

        $this->artisan('zipstream:serve')->assertExitCode(0);

        $this->assertNotNull($this->server->execd);
    }

    public function test_reload()
    {
        $this->installed();
        $this->server->healthReplies = [$this->running()];
        $this->server->reloadResult = true;

        $this->artisan('zipstream:reload')
            ->expectsOutputToContain('Reloaded zipstream-server to 1.0.0.')
            ->assertExitCode(0);

        $this->assertSame(1, $this->server->reloads);
    }

    public function test_reload_that_times_out_fails()
    {
        $this->installed();
        $this->server->healthReplies = [$this->running()];
        $this->server->reloadResult = false;

        $this->artisan('zipstream:reload')
            ->expectsOutputToContain("zipstream-server didn't reload within 15 seconds; v1.0.0 is still serving. Check the daemon's log.")
            ->assertExitCode(1);
    }

    public function test_reload_needs_a_running_server()
    {
        $this->installed();
        $this->server->reloadResult = true;

        $this->artisan('zipstream:reload')
            ->expectsOutputToContain("zipstream-server isn't running. Start it with php artisan zipstream:serve.")
            ->assertExitCode(1);

        $this->assertSame(0, $this->server->reloads);
    }

    public function test_status()
    {
        $this->installed();
        config(['zipstream.handoff.local.version' => '1.1.0']);
        $this->server->healthReplies = [['build' => 'v0.9.0'] + $this->running()];

        $this->artisan('zipstream:status')
            ->expectsOutputToContain('1.0.0')
            ->expectsOutputToContain('1.1.0')
            ->expectsOutputToContain('v0.9.0')
            ->expectsOutputToContain('2 hours ago')
            ->expectsOutputToContain('Downloads in progress')
            ->expectsOutputToContain('server.sock')
            ->assertExitCode(0);
    }

    public function test_status_counts_downloads_older_workers_are_finishing()
    {
        $this->installed();
        $this->server->healthReplies = [$this->running()];
        file_put_contents($this->server->socket().'.draining.77', "         3\n");
        $held = fopen($this->server->socket().'.draining.77', 'r');
        flock($held, LOCK_EX);

        $this->artisan('zipstream:status')
            ->expectsOutputToContain('5 (3 finishing on servers from before a reload or restart)')
            ->assertExitCode(0);

        fclose($held);
    }

    public function test_status_when_not_running()
    {
        $this->installed();

        $this->artisan('zipstream:status')
            ->expectsOutputToContain("zipstream-server isn't running. Start it with php artisan zipstream:serve.")
            ->assertExitCode(1);
    }
}
