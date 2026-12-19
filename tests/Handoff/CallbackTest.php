<?php

namespace STS\ZipStream\Tests\Handoff;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use STS\ZipStream\Builder;
use STS\ZipStream\Events\ZipHandoffComplete;
use STS\ZipStream\Handoff\Signature;
use STS\ZipStream\Handoff\Snapshot;
use STS\ZipStream\Http\VerifyHandoffSignature;
use STS\ZipStream\ZipStreamServiceProvider;

class CallbackTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('zipstream.handoff.enabled', true);
        $app['config']->set('zipstream.handoff.secret', 'test-secret');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([ZipHandoffComplete::class]);

        $zip = (new Builder())->setName('photos')->addRaw('hello', 'a.txt')->setMeta(['order' => 7]);
        Snapshot::store('abc', $zip, [5]);
    }

    protected function postCallback(array $payload, ?string $secret = 'test-secret', array $extra = [])
    {
        $body = json_encode($payload);
        $headers = $secret ? Signature::headers($secret, $body) : [];

        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers + $extra as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', '/_zipstream-callback', [], [], [], $server, $body);
    }

    protected function completed(): array
    {
        return ['id' => 'abc', 'status' => 'completed', 'bytes' => 123, 'error' => null];
    }

    public function test_callback_signed_with_the_derived_secret()
    {
        config(['zipstream.handoff.secret' => null]);

        $this->postCallback($this->completed(), hash_hmac('sha256', 'zipstream-handoff', config('app.key')))->assertNoContent();
    }

    public function test_callback_fires_event()
    {
        $this->postCallback($this->completed())->assertNoContent();

        Event::assertDispatched(ZipHandoffComplete::class, fn ($e) => $e->id === 'abc'
            && $e->status === 'completed'
            && $e->bytes === 123
            && $e->error === null
            && $e->builder->getOutputName() === 'photos.zip'
            && $e->builder->getMeta()->get('order') === 7);
    }

    public function test_failed_callback_carries_error()
    {
        $this->postCallback(['id' => 'abc', 'status' => 'failed', 'bytes' => 10, 'error' => 'source 403'])->assertNoContent();

        Event::assertDispatched(ZipHandoffComplete::class, fn ($e) => $e->status === 'failed' && $e->error === 'source 403');
    }

    public function test_callback_bad_signature_401()
    {
        $this->postCallback($this->completed(), 'wrong-secret')->assertStatus(401);
        $this->postCallback($this->completed(), null)->assertStatus(401);

        Event::assertNotDispatched(ZipHandoffComplete::class);
        $this->assertNotNull(Snapshot::pull('abc'), 'a refused callback leaves the snapshot');
    }

    public function test_repeat_callback_fires_once()
    {
        $this->postCallback($this->completed())->assertNoContent();
        $this->postCallback($this->completed())->assertNoContent();

        Event::assertDispatchedTimes(ZipHandoffComplete::class, 1);
    }

    public function test_cache_result_reaches_the_event()
    {
        $this->postCallback($this->completed() + ['cache' => ['status' => 'completed', 'error' => null]])->assertNoContent();

        Event::assertDispatched(ZipHandoffComplete::class, fn ($e) => $e->cacheStatus === 'completed' && $e->cacheError === null);
    }

    public function test_failed_cache_logs_a_warning()
    {
        \Illuminate\Support\Facades\Log::spy();

        $this->postCallback($this->completed() + ['cache' => ['status' => 'failed', 'error' => 'disk full']])->assertNoContent();

        Event::assertDispatched(ZipHandoffComplete::class, fn ($e) => $e->cacheStatus === 'failed' && $e->cacheError === 'disk full');
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('zipstream: hand-off cache failed', ['id' => 'abc', 'error' => 'disk full']);
    }

    public function test_callback_without_cache_has_null_cache_fields()
    {
        $this->postCallback($this->completed())->assertNoContent();

        Event::assertDispatched(ZipHandoffComplete::class, fn ($e) => $e->cacheStatus === null && $e->cacheError === null);
    }

    public function test_bad_cache_status_is_refused()
    {
        $this->postCallback($this->completed() + ['cache' => ['status' => 'maybe']])->assertStatus(422);
    }

    public function test_callback_not_blocked_by_csrf()
    {
        $route = Route::getRoutes()->getByName('zipstream.handoff.callback');

        $this->assertSame('_zipstream-callback', $route->uri());
        $this->assertSame([VerifyHandoffSignature::class], $route->gatherMiddleware());

        // An app whose web group checks CSRF: a web route refuses a tokenless POST, the callback doesn't.
        Route::post('/web-control', fn () => 'ok')->middleware('web');
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->appendMiddlewareToGroup('web', StrictCsrf::class);

        $this->call('POST', '/web-control')->assertStatus(419);
        $this->postCallback($this->completed())->assertNoContent();
    }
}

class StrictCsrf extends ValidateCsrfToken
{
    protected function runningUnitTests()
    {
        return false;
    }
}
