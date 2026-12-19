<?php

namespace STS\ZipStream\Tests\Handoff;

use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use STS\ZipStream\ZipStreamServiceProvider;

// CallbackTest and HandoffCheckTest cover the routes with handoff on.
class RoutesTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    public function test_handoff_is_off_by_default()
    {
        $this->assertFalse(config('zipstream.handoff.enabled'));
    }

    public function test_no_routes_when_handoff_is_off()
    {
        $this->assertFalse(Route::has('zipstream.handoff.callback'));
        $this->assertFalse(Route::has('zipstream.handoff.check'));

        $this->post('/_zipstream-callback')->assertNotFound();
        $this->get('/_zipstream-check')->assertNotFound();
    }
}
