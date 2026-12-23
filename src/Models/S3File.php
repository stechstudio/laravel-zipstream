<?php

namespace STS\ZipStream\Models;

use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use STS\ZipStream\Contracts\HandoffSource;
use STS\ZipStream\Contracts\HandoffTarget;
use STS\ZipStream\OutputStream;

class S3File extends File implements HandoffSource, HandoffTarget
{
    /** The most one PutObject takes, and so the biggest zip PHP or the hand-off can write to S3. */
    public const MAX_PUT_SIZE = 5368709120;

    protected string $region;

    protected S3Client $client;

    public static function supports(string $source): bool
    {
        return Str::startsWith($source, 's3://');
    }

    public static function supportsDisk(FilesystemAdapter $disk): bool
    {
        return $disk instanceof AwsS3V3Adapter;
    }

    public static function supportsWriting(): bool
    {
        return true;
    }

    public static function fromDisk(FilesystemAdapter $disk, string $source, ?string $zipPath = null): static
    {
        return (new static(
            "s3://" . Arr::get($disk->getConfig(), "bucket") . "/" . $disk->path($source),
            $zipPath
        ))->setS3Client($disk->getClient());
    }

    public function calculateFilesize(): int
    {
        // Use a separate, immediately discarded, stream to get the file size
        // to avoid the main stream from being opened prematurely then timing
        // out before the file contents can be streamed.
        $stream = $this->buildReadableStream();
        $size = $stream->getSize();
        $stream->close();

        return $size;
    }

    public function setS3Client(S3Client $client): self
    {
        $this->client = $client;

        return $this;
    }

    public function getS3Client(): S3Client
    {
        if (!isset($this->client)) {
            $this->client = app('zipstream.s3client');
        }

        return $this->client;
    }

    protected function buildReadableStream(): StreamInterface
    {
        $this->getS3Client()->registerStreamWrapper();

        return Utils::streamFor(fopen($this->getSource(), 'r'));
    }

    protected function buildWritableStream(): OutputStream
    {
        $this->getS3Client()->registerStreamWrapper();

        return new OutputStream(fopen($this->getSource(), 'w'));
    }

    public function canPredictZipDataSize(): bool
    {
        return true;
    }

    public function isAnonymous(): bool
    {
        return $this->getS3Client()->getCredentials()->wait()->getAccessKeyId() === '';
    }

    public function toHandoffSource(): array
    {
        [$bucket, $key] = $this->bucketAndKey();

        // Not config()'s dot syntax: a bucket name can have dots.
        if ($cloudFront = config('zipstream.cloudfront.buckets')[$bucket] ?? null) {
            return ['url' => $this->signForCloudFront($cloudFront, $key)];
        }

        if ($this->isAnonymous()) {
            return ['url' => $this->getS3Client()->getObjectUrl($bucket, $key)];
        }

        return ['url' => (string) $this->presign('GetObject', ['Bucket' => $bucket, 'Key' => $key])->getUri()];
    }

    /**
     * A presigned PutObject the hand-off server sends the zip to, so it never holds credentials.
     * The server sends exactly these headers. The SDK signs only Host, so Content-Type
     * is ours to add: S3 stores it with the object, as PHP's stream wrapper does.
     */
    public function toHandoffTarget(): array
    {
        [$bucket, $key] = $this->bucketAndKey();
        $request = $this->presign('PutObject', ['Bucket' => $bucket, 'Key' => $key]);

        $headers = ['Content-Type' => 'application/zip'];
        foreach ($request->getHeaders() as $name => $values) {
            if (strtolower($name) !== 'host') {
                $headers[$name] = implode(', ', $values);
            }
        }

        return ['url' => (string) $request->getUri(), 'headers' => $headers, 'max_size' => self::MAX_PUT_SIZE];
    }

    protected function bucketAndKey(): array
    {
        return explode('/', Str::after($this->getSource(), 's3://'), 2);
    }

    protected function signForCloudFront(string $baseUrl, string $key): string
    {
        $path = implode('/', array_map(rawurlencode(...), explode('/', $key)));

        return app('zipstream.cloudfront')->getSignedUrl(
            rtrim($baseUrl, '/').'/'.$path,
            time() + (int) config('zipstream.handoff.url_lifetime')
        );
    }

    protected function presign(string $operation, array $args): RequestInterface
    {
        $client = $this->getS3Client();
        $lifetime = (int) config('zipstream.handoff.url_lifetime');

        return $client->createPresignedRequest($client->getCommand($operation, $args), "+{$lifetime} seconds");
    }
}
