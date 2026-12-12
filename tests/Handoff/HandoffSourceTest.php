<?php

namespace STS\ZipStream\Tests\Handoff;

use Aws\S3\S3Client;
use Orchestra\Testbench\TestCase;
use STS\ZipStream\Contracts\HandoffSource;
use STS\ZipStream\Contracts\HandoffTarget;
use STS\ZipStream\Models\HttpFile;
use STS\ZipStream\Models\LocalFile;
use STS\ZipStream\Models\S3File;
use STS\ZipStream\Models\TempFile;
use STS\ZipStream\ZipStreamServiceProvider;

class HandoffSourceTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    public function test_s3_file_presigns_get()
    {
        $client = new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'AKIAEXAMPLE', 'secret' => 'secret'],
        ]);

        $file = (new S3File('s3://my-bucket/some/key.pdf'))->setS3Client($client);
        $source = $file->toHandoffSource();

        $this->assertInstanceOf(HandoffSource::class, $file);
        $this->assertSame(['url'], array_keys($source));
        $this->assertStringContainsString('my-bucket', $source['url']);
        $this->assertStringContainsString('some/key.pdf', $source['url']);
        $this->assertStringContainsString('X-Amz-Expires=21600', $source['url']);
        $this->assertStringContainsString('X-Amz-Signature=', $source['url']);
    }

    public function test_s3_file_presigns_put()
    {
        $client = new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'AKIAEXAMPLE', 'secret' => 'secret'],
        ]);

        $file = (new S3File('s3://my-bucket/zips/out.zip'))->setS3Client($client);
        $target = $file->toHandoffTarget();

        $this->assertInstanceOf(HandoffTarget::class, $file);
        $this->assertSame(['url', 'headers', 'max_size'], array_keys($target));
        $this->assertStringContainsString('my-bucket', $target['url']);
        $this->assertStringContainsString('zips/out.zip', $target['url']);
        $this->assertStringContainsString('X-Amz-Signature=', $target['url']);
        $this->assertStringContainsString('X-Amz-Expires=21600', $target['url']);
        $this->assertSame('application/zip', $target['headers']['Content-Type']);
        $this->assertSame([], array_filter(array_keys($target['headers']), fn ($k) => strtolower($k) === 'host'));
        $this->assertSame(5368709120, $target['max_size']);
        $this->assertFalse($file->isAnonymous());
    }

    public function test_local_file_target_is_path()
    {
        $this->assertSame(['path' => '/tmp/out.zip'], (new LocalFile('/tmp/out.zip'))->toHandoffTarget());
    }

    public function test_s3_anonymous_gives_plain_url()
    {
        config(['zipstream.aws_anonymous_client' => true]);

        $source = (new S3File('s3://my-bucket/some/key.pdf'))->toHandoffSource();

        $this->assertStringContainsString('my-bucket', $source['url']);
        $this->assertStringContainsString('some/key.pdf', $source['url']);
        $this->assertStringNotContainsString('X-Amz-Signature', $source['url']);
    }

    public function test_local_http_temp_sources()
    {
        $this->assertSame(['path' => '/tmp/a.txt'], (new LocalFile('/tmp/a.txt'))->toHandoffSource());
        $this->assertSame(['url' => 'https://example.com/a.txt'], (new HttpFile('https://example.com/a.txt'))->toHandoffSource());
        $this->assertSame(['data' => "raw\x00bytes"], (new TempFile("raw\x00bytes", 'a.bin'))->toHandoffSource());
    }

    public function test_has_known_filesize()
    {
        $file = new LocalFile('/tmp/does-not-matter.txt');

        $this->assertFalse($file->hasKnownFilesize());
        $file->setFilesize(12);
        $this->assertTrue($file->hasKnownFilesize());
    }

    public function test_config_has_handoff_defaults()
    {
        $this->assertSame(21600, config('zipstream.handoff.url_lifetime'));
        $this->assertSame(30, config('zipstream.handoff.reply_timeout'));
        $this->assertSame('/_zipstream', config('zipstream.handoff.local.internal_path'));
    }
}
