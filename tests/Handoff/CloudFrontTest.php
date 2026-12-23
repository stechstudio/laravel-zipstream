<?php

namespace STS\ZipStream\Tests\Handoff;

use Aws\CloudFront\UrlSigner;
use Aws\S3\S3Client;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use STS\ZipStream\Builder;
use STS\ZipStream\Exceptions\HandoffNotConfiguredException;
use STS\ZipStream\Handoff\ListBuilder;
use STS\ZipStream\Models\S3File;
use STS\ZipStream\ZipStreamServiceProvider;

class CloudFrontTest extends TestCase
{
    protected static string $privateKey = '';

    protected static string $publicKey = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, self::$privateKey);
        self::$publicKey = openssl_pkey_get_details($key)['key'];
    }

    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['zipstream.cloudfront' => [
            'key_pair_id' => 'KEXAMPLE',
            'private_key' => self::$privateKey,
            'buckets' => ['my-bucket' => 'https://d123.cloudfront.net', 'photos.example.com' => 'https://d456.cloudfront.net/'],
        ]]);
    }

    protected function file(string $path): S3File
    {
        return (new S3File("s3://{$path}"))->setS3Client(new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'AKIAEXAMPLE', 'secret' => 'secret'],
        ]));
    }

    /**
     * Checks the signature as CloudFront does, and returns the URL it covers.
     */
    protected function verifiedUrl(string $signed): string
    {
        [$url, $query] = explode('?', $signed, 2);
        parse_str($query, $params);
        $this->assertSame(['Expires', 'Key-Pair-Id', 'Signature'], collect($params)->keys()->sort()->values()->all());
        $this->assertSame('KEXAMPLE', $params['Key-Pair-Id']);
        $this->assertEqualsWithDelta(time() + 21600, (int) $params['Expires'], 5);

        $policy = '{"Statement":[{"Resource":"'.$url.'","Condition":{"DateLessThan":{"AWS:EpochTime":'.$params['Expires'].'}}}]}';
        $signature = base64_decode(strtr($params['Signature'], '-_~', '+=/'));
        $this->assertSame(1, openssl_verify($policy, $signature, self::$publicKey, OPENSSL_ALGO_SHA1));

        return $url;
    }

    public function test_signs_a_cloudfront_url_for_a_listed_bucket()
    {
        $source = $this->file('my-bucket/some/key.pdf')->toHandoffSource();

        $this->assertSame(['url'], array_keys($source));
        $this->assertSame('https://d123.cloudfront.net/some/key.pdf', $this->verifiedUrl($source['url']));
    }

    public function test_finds_a_bucket_with_dots_in_its_name()
    {
        $source = $this->file('photos.example.com/a.jpg')->toHandoffSource();

        $this->assertSame('https://d456.cloudfront.net/a.jpg', $this->verifiedUrl($source['url']));
    }

    public function test_encodes_the_key()
    {
        $source = $this->file('my-bucket/2026 trip/100% me+you?*#é.jpg')->toHandoffSource();

        $this->assertSame(
            'https://d123.cloudfront.net/2026%20trip/100%25%20me%2Byou%3F%2A%23%C3%A9.jpg',
            $this->verifiedUrl($source['url'])
        );
    }

    public function test_other_buckets_still_presign_s3()
    {
        $source = $this->file('other-bucket/some/key.pdf')->toHandoffSource();

        $this->assertStringContainsString('other-bucket', $source['url']);
        $this->assertStringContainsString('X-Amz-Signature=', $source['url']);
    }

    public function test_uploads_still_go_straight_to_s3()
    {
        $target = $this->file('my-bucket/zips/out.zip')->toHandoffTarget();

        $this->assertStringContainsString('X-Amz-Signature=', $target['url']);
        $this->assertStringNotContainsString('cloudfront', $target['url']);
    }

    public function test_reaches_the_file_list_with_its_size()
    {
        $zip = (new Builder())->add($this->file('my-bucket/a.jpg'), size: 123);

        [$entry] = ListBuilder::files($zip);

        $this->assertSame(123, $entry['size']);
        $this->assertSame('https://d123.cloudfront.net/a.jpg', $this->verifiedUrl($entry['url']));
    }

    public function test_reads_the_private_key_from_a_file()
    {
        $path = tempnam(sys_get_temp_dir(), 'cf');
        file_put_contents($path, self::$privateKey);
        config(['zipstream.cloudfront.private_key' => $path]);

        try {
            $source = $this->file('my-bucket/a.jpg')->toHandoffSource();
        } finally {
            unlink($path);
        }

        $this->verifiedUrl($source['url']);
    }

    public function test_an_app_can_bind_its_own_signer()
    {
        config(['zipstream.cloudfront.key_pair_id' => null, 'zipstream.cloudfront.private_key' => null]);
        $this->app->singleton('zipstream.cloudfront', fn () => new UrlSigner('KEXAMPLE', self::$privateKey));

        $this->verifiedUrl($this->file('my-bucket/a.jpg')->toHandoffSource()['url']);
    }

    public function test_missing_keys_throw()
    {
        config(['zipstream.cloudfront.key_pair_id' => null]);

        $this->expectException(HandoffNotConfiguredException::class);
        $this->expectExceptionMessage('CLOUDFRONT_KEY_PAIR_ID');

        $this->file('my-bucket/a.jpg')->toHandoffSource();
    }

    public function test_a_bad_private_key_throws_without_showing_it()
    {
        config(['zipstream.cloudfront.private_key' => '-----BEGIN PRIVATE KEY-----\nsensitive']);

        try {
            $this->file('my-bucket/a.jpg')->toHandoffSource();
            $this->fail('Expected an exception');
        } catch (HandoffNotConfiguredException $e) {
            $this->assertStringContainsString('CLOUDFRONT_PRIVATE_KEY', $e->getMessage());
            $this->assertStringNotContainsString('sensitive', (string) $e);
        }
    }

    /**
     * Under open_basedir, PHP warns about a path it can't open and quotes it in full,
     * and Laravel throws warnings as exceptions. The key must never be treated as a path.
     */
    #[RunInSeparateProcess]
    public function test_the_private_key_stays_out_of_open_basedir_warnings()
    {
        ini_set('open_basedir', implode(PATH_SEPARATOR, [dirname(__DIR__, 2), sys_get_temp_dir(), realpath(sys_get_temp_dir())]));

        $this->verifiedUrl($this->file('my-bucket/a.jpg')->toHandoffSource()['url']);

        // A key that lost its BEGIN line looks like a path.
        $this->app->forgetInstance('zipstream.cloudfront');
        config(['zipstream.cloudfront.private_key' => 'sensitive']);

        try {
            $this->file('my-bucket/a.jpg')->toHandoffSource();
            $this->fail('Expected an exception');
        } catch (HandoffNotConfiguredException $e) {
            $this->assertStringNotContainsString('sensitive', (string) $e);
        }
    }

    public function test_the_next_queued_job_signs_with_its_own_key()
    {
        $this->file('my-bucket/a.jpg')->toHandoffSource();

        // As a queue worker does between jobs, and Octane between requests.
        $this->app->forgetScopedInstances();
        config(['zipstream.cloudfront.key_pair_id' => 'KOTHER']);

        $this->assertStringContainsString('Key-Pair-Id=KOTHER', $this->file('my-bucket/a.jpg')->toHandoffSource()['url']);
    }

    public function test_no_buckets_by_default()
    {
        $defaults = require __DIR__.'/../../config/zipstream.php';

        $this->assertSame([], $defaults['cloudfront']['buckets']);
    }
}
