<?php

namespace STS\ZipStream\Tests\Handoff;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Orchestra\Testbench\TestCase;
use STS\ZipStream\ZipStreamServiceProvider;

class HandoffCheckTest extends TestCase
{
    protected array $history = [];

    protected MockHandler $mock;

    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.url', 'https://app.test');
        $app['config']->set('zipstream.handoff.secret', 'test-secret');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock = new MockHandler();
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $this->app->instance('zipstream.handoff.http', new Client(['handler' => $stack]));
    }

    protected function healthy(): Response
    {
        return new Response(200, [], json_encode(['versions' => [1], 'build' => 'v0.1.0']));
    }

    public function test_check_route_requires_signature()
    {
        $this->get('/_zipstream-check')->assertForbidden();
    }

    public function test_command_passes()
    {
        $this->mock->append($this->healthy(), new Response(200, ['X-Zipstream-Server' => 'v0.1.0'], 'PK'));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('v0.1.0')
            ->assertExitCode(0);

        $health = $this->history[0];
        $this->assertSame('/health', $health['request']->getUri()->getPath());
        $this->assertSame(storage_path('zipstream/server.sock'), $health['options']['curl'][CURLOPT_UNIX_SOCKET_PATH]);

        $check = $this->history[1]['request']->getUri();
        // Real artisan takes the host from APP_URL; testbench's fake request says localhost.
        $this->assertSame('/_zipstream-check', $check->getPath());
        $this->assertStringContainsString('signature=', $check->getQuery());
    }

    public function test_command_reports_missing_nginx_block()
    {
        $this->mock->append($this->healthy(), new Response(200, [], 'PK'));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('nginx')
            ->assertExitCode(1);
    }

    public function test_command_reports_socket_down()
    {
        config(['zipstream.handoff.local.socket' => '/run/zs/zipstream.sock']); // short, so the error box doesn't wrap it
        $this->mock->append(new ConnectException('No such file', new Request('GET', '/health')));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('/run/zs/zipstream.sock')
            ->assertExitCode(1);

        $this->assertCount(1, $this->history);
    }

    public function test_command_reports_wrong_version()
    {
        $this->mock->append(new Response(200, [], json_encode(['versions' => [2], 'build' => 'v9'])));

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('version 1')
            ->assertExitCode(1);
    }

    public function test_command_reports_missing_secret()
    {
        config(['zipstream.handoff.secret' => null]);

        $this->artisan('zipstream:handoff-check')
            ->expectsOutputToContain('ZIPSTREAM_HANDOFF_SECRET')
            ->assertExitCode(1);

        $this->assertCount(0, $this->history);
    }
}
