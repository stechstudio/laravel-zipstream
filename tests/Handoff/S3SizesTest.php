<?php

namespace STS\ZipStream\Tests\Handoff;

use Aws\S3\S3Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use Orchestra\Testbench\TestCase;
use Psr\Http\Message\RequestInterface;
use STS\ZipStream\Builder;
use STS\ZipStream\Handoff\ListBuilder;
use STS\ZipStream\Handoff\S3Sizes;
use STS\ZipStream\Models\S3File;
use STS\ZipStream\ZipStreamServiceProvider;

class S3SizesTest extends TestCase
{
    /** @var array<int, array{0: RequestInterface, 1: array<string, string>}> */
    protected array $requests = [];

    /** @var array<int, Response> */
    protected array $replies = [];

    protected S3Client $client;

    protected function getPackageProviders($app)
    {
        return [ZipStreamServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();

        $this->client = new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'AKIAEXAMPLE', 'secret' => 'secret'],
            'http_handler' => function (RequestInterface $request, array $options = []) {
                parse_str($request->getUri()->getQuery(), $query);
                $this->requests[] = [$request, $query, $options];

                $reply = array_shift($this->replies) ?? $this->listing([]);

                // As the SDK's own Guzzle handler does: an error status rejects.
                return $reply->getStatusCode() < 400 ? Create::promiseFor($reply) : Create::rejectionFor([
                    'exception' => new \RuntimeException('HTTP '.$reply->getStatusCode()),
                    'connection_error' => false,
                    'response' => $reply,
                ]);
            },
        ]);
    }

    /**
     * A ListObjectsV2 reply, with keys URL-encoded as S3 sends them for EncodingType=url.
     * $objects maps keys to sizes; $next continues the listing, and '' is truncated with no token.
     */
    protected function listing(array $objects, ?string $next = null): Response
    {
        $contents = '';
        foreach ($objects as $key => $size) {
            $contents .= '<Contents><Key>'.urlencode((string) $key).'</Key><Size>'.$size.'</Size></Contents>';
        }
        $truncated = $next === null ? 'false' : 'true';
        $token = $next ? "<NextContinuationToken>{$next}</NextContinuationToken>" : '';

        return new Response(200, [], '<?xml version="1.0" encoding="UTF-8"?>'
            .'<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            ."<EncodingType>url</EncodingType><IsTruncated>{$truncated}</IsTruncated>{$token}{$contents}</ListBucketResult>");
    }

    protected function file(string $key, ?S3Client $client = null): S3File
    {
        return (new S3File("s3://bucket/{$key}"))->setS3Client($client ?? $this->client);
    }

    protected function sizes(array $files): array
    {
        return array_map(fn (S3File $f) => $f->hasKnownFilesize() ? $f->getFilesize() : null, $files);
    }

    public function test_sizes_files_in_one_folder_with_one_listing()
    {
        $this->replies[] = $this->listing(['photos/2024/a.jpg' => 10, 'photos/2024/b.jpg' => 20, 'photos/2024/c.jpg' => 30]);
        $files = [$this->file('photos/2024/a.jpg'), $this->file('photos/2024/c.jpg')];

        (new S3Sizes())->fill($files);

        $this->assertSame([10, 30], $this->sizes($files));
        $this->assertCount(1, $this->requests);
        [$request, $query] = $this->requests[0];
        $this->assertStringContainsString('bucket', (string) $request->getUri());
        $this->assertSame('2', $query['list-type']);
        $this->assertSame('photos/2024/', $query['prefix']);
        $this->assertSame('photos/2024/a.jp', $query['start-after']);
        $this->assertSame('url', $query['encoding-type']);
        $this->assertSame('100', $query['max-keys']);
        $this->assertSame(S3Sizes::TIMEOUT, $this->requests[0][2]['timeout']);
    }

    public function test_asks_for_pages_sized_to_the_files_it_needs()
    {
        $files = array_map(fn ($i) => $this->file("f/{$i}"), range(1, 300));

        (new S3Sizes())->fill($files);

        $this->assertSame('1000', $this->requests[0][1]['max-keys']);
    }

    public function test_decodes_keys_with_control_characters()
    {
        $this->replies[] = $this->listing(["f/a\rb" => 1, "f/a\nb" => 2]);
        $files = [$this->file("f/a\rb"), $this->file("f/a\nb")];

        (new S3Sizes())->fill($files);

        $this->assertSame([1, 2], $this->sizes($files));
    }

    public function test_stops_when_a_page_does_not_advance()
    {
        $keys = array_map(fn ($i) => sprintf('f/%03d', $i), range(0, 199));
        $this->replies[] = $this->listing(array_fill_keys(array_slice($keys, 0, 150), 1), '');
        $this->replies[] = $this->listing(array_fill_keys(array_slice($keys, 0, 150), 1), '');
        $files = array_map(fn ($key) => $this->file($key), $keys);

        (new S3Sizes())->fill($files);

        $this->assertCount(1, $this->requests);
    }

    public function test_stops_listing_at_its_deadline()
    {
        $files = [$this->file('f/a'), $this->file('f/b')];

        (new S3Sizes(0.0))->fill($files);

        $this->assertSame([null, null], $this->sizes($files));
        $this->assertCount(0, $this->requests);
    }

    public function test_skips_a_subclass_that_presigns_differently()
    {
        $files = array_map(fn ($key) => (new class("s3://bucket/{$key}") extends S3File {
            protected function presign(string $operation, array $args): \Psr\Http\Message\RequestInterface
            {
                return parent::presign($operation, $args + ['VersionId' => 'v1']);
            }
        })->setS3Client($this->client), ['f/a', 'f/b']);

        (new S3Sizes())->fill($files);

        $this->assertCount(0, $this->requests);
    }

    public function test_the_local_driver_does_not_list()
    {
        $zip = (new Builder())->add($this->file('f/a'), 'a')->add($this->file('f/b'), 'b');

        $entries = ListBuilder::files($zip);

        $this->assertSame([], array_column($entries, 'size'));
        $this->assertCount(0, $this->requests);
    }

    public function test_matches_keys_with_spaces_plus_signs_and_ampersands_exactly()
    {
        $this->replies[] = $this->listing(['docs/a b+c & d.pdf' => 7, 'docs/a b c & d.pdf' => 8, 'docs/z.pdf' => 9]);
        $files = [$this->file('docs/a b+c & d.pdf'), $this->file('docs/z.pdf')];

        (new S3Sizes())->fill($files);

        $this->assertSame([7, 9], $this->sizes($files));
    }

    public function test_pages_until_past_the_last_key_it_needs()
    {
        $page = [];
        for ($i = 0; $i < 1000; $i++) {
            $page[sprintf('f/%04d', $i)] = $i;
        }
        $this->replies[] = $this->listing($page, 'tok1');
        $this->replies[] = $this->listing(['f/1500' => 7], 'tok2');
        $files = array_map(fn ($key) => $this->file($key), [...array_keys($page), 'f/1500']);

        (new S3Sizes())->fill($files);

        $this->assertSame([...array_values($page), 7], $this->sizes($files));
        $this->assertCount(2, $this->requests);
        $this->assertSame('tok1', $this->requests[1][1]['continuation-token']);
    }

    public function test_stops_after_a_page_that_sizes_few_files()
    {
        for ($i = 0; $i < 5; $i++) {
            $this->replies[] = $this->listing([sprintf('f/%03d', $i * 100) => 1, sprintf('f/%03dx', $i * 100) => 1], "tok{$i}");
        }
        $files = array_map(fn ($i) => $this->file(sprintf('f/%03d', $i * 100)), range(0, 4));

        (new S3Sizes())->fill($files);

        $this->assertSame([1, null, null, null, null], $this->sizes($files));
        $this->assertCount(1, $this->requests);
    }

    public function test_lists_the_folder_and_starts_on_a_character_boundary()
    {
        $this->replies[] = $this->listing(['ü/è' => 2, 'ü/é' => 1]);
        $files = [$this->file('ü/é'), $this->file('ü/è')];

        (new S3Sizes())->fill($files);

        $this->assertSame([1, 2], $this->sizes($files));
        $query = $this->requests[0][1];
        $this->assertSame('ü/', $query['prefix']);
        $this->assertSame('ü/', $query['start-after']);
        $this->assertTrue(mb_check_encoding($query['start-after'], 'UTF-8'));
    }

    public function test_leaves_files_unsized_when_a_listing_fails_in_any_way()
    {
        $files = [$this->file('f/a'), $this->file('f/b')];
        $sizes = new class extends S3Sizes {
            protected function list(S3Client $client, string $bucket, string $folder, array $wanted): \Generator
            {
                yield \GuzzleHttp\Promise\Create::promiseFor(null);
                throw new \RuntimeException('boom');
            }
        };

        $sizes->fill($files);

        $this->assertSame([null, null], $this->sizes($files));
        Log::shouldHaveReceived('info')->once()->withArgs(fn ($message, $context) => $context['error'] === 'boom');
    }

    public function test_stops_paging_once_past_the_last_key_it_needs()
    {
        $this->replies[] = $this->listing(['f/a' => 1, 'f/b' => 2, 'f/c' => 3], 'more');
        $files = [$this->file('f/a'), $this->file('f/b')];

        (new S3Sizes())->fill($files);

        $this->assertSame([1, 2], $this->sizes($files));
        $this->assertCount(1, $this->requests);
    }

    public function test_leaves_a_file_the_listing_does_not_return_unsized()
    {
        $this->replies[] = $this->listing(['f/a' => 1, 'f/c' => 3]);
        $files = [$this->file('f/a'), $this->file('f/b'), $this->file('f/c')];

        (new S3Sizes())->fill($files);

        $this->assertSame([1, null, 3], $this->sizes($files));
    }

    public function test_sizes_the_same_object_added_twice()
    {
        $this->replies[] = $this->listing(['f/a' => 5, 'f/b' => 6]);
        $files = [$this->file('f/a'), $this->file('f/a'), $this->file('f/b')];

        (new S3Sizes())->fill($files);

        $this->assertSame([5, 5, 6], $this->sizes($files));
    }

    public function test_leaves_files_unsized_when_listing_is_denied()
    {
        $this->replies[] = new Response(403, [], '<?xml version="1.0" encoding="UTF-8"?><Error><Code>AccessDenied</Code><Message>Access Denied</Message></Error>');
        $files = [$this->file('f/a'), $this->file('f/b')];

        (new S3Sizes())->fill($files);

        $this->assertSame([null, null], $this->sizes($files));
        Log::shouldHaveReceived('info')->once()->withArgs(fn ($message, $context) => str_contains($context['error'], 'AccessDenied'));
    }

    public function test_does_not_list_for_a_file_alone_in_its_folder()
    {
        $files = [$this->file('one/a'), $this->file('two/b')];

        (new S3Sizes())->fill($files);

        $this->assertSame([null, null], $this->sizes($files));
        $this->assertCount(0, $this->requests);
    }

    public function test_lists_each_folder_bucket_and_client_apart()
    {
        $other = new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'AKIAEXAMPLE', 'secret' => 'secret'],
            'http_handler' => function (RequestInterface $request) {
                $this->requests[] = [$request, []];

                return Create::promiseFor($this->listing(['x/a' => 100, 'x/b' => 200]));
            },
        ]);
        $this->replies[] = $this->listing(['x/a' => 1, 'x/b' => 2]);
        $files = [$this->file('x/a'), $this->file('x/b'), $this->file('x/a', $other), $this->file('x/b', $other)];

        (new S3Sizes())->fill($files);

        $this->assertSame([1, 2, 100, 200], $this->sizes($files));
        $this->assertCount(2, $this->requests);
    }

    public function test_skips_files_with_known_sizes()
    {
        $files = [$this->file('f/a')->setFilesize(1), $this->file('f/b')->setFilesize(2)];

        (new S3Sizes())->fill($files);

        $this->assertCount(0, $this->requests);
    }

    public function test_skips_a_subclass_that_reads_different_bytes()
    {
        $files = array_map(fn ($key) => (new class("s3://bucket/{$key}") extends S3File {
            public function calculateFilesize(): int
            {
                return 1;
            }
        })->setS3Client($this->client), ['f/a', 'f/b']);

        (new S3Sizes())->fill($files);

        $this->assertCount(0, $this->requests);
    }

    public function test_the_list_carries_the_sizes_for_the_service_driver()
    {
        config(['zipstream.handoff.driver' => 'service']);
        $this->replies[] = $this->listing(['f/a' => 11, 'f/b' => 22]);
        $zip = (new Builder())->add($this->file('f/a'), 'a')->add($this->file('f/b'), 'b');

        $entries = ListBuilder::files($zip);

        $this->assertSame([11, 22], array_column($entries, 'size'));
    }
}
