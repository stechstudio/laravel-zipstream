<?php

namespace STS\ZipStream;

use Closure;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use STS\ZipStream\Contracts\FileContract;
use STS\ZipStream\Events\ZipStreamed;
use STS\ZipStream\Events\ZipStreaming;
use STS\ZipStream\Handoff\Handoff;
use STS\ZipStream\Models\File;
use STS\ZipStream\Models\TempFile;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipStream\OperationMode;
use ZipStream\ZipStream;

class Builder implements Responsable
{
    protected string $outputName;

    protected string $comment = '';

    protected int $bytesSent = 0;

    protected bool $sendHeaders = true;

    protected Collection $meta;

    protected Queue $queue;

    protected OutputStream $outputStream;

    /** Where cache() sends a copy. A file isn't opened until PHP streams, so a handed-off zip leaves no empty file. */
    protected StreamInterface|FileContract $cacheOutput;

    protected StreamInterface $cacheOutputStream;

    protected Closure $afterProcessing;

    protected array $directories = [];

    protected bool $handoff = false;

    protected ?string $handoffServer = null;

    public function __construct(array $files = [])
    {
        $this->queue = new Queue();

        foreach ($files as $key => $value) {
            if (is_string($key)) {
                $this->add($key, $value);
            } else {
                $this->add($value);
            }
        }
    }

    public function create(?string $name = null, array $files = []): self
    {
        return (new self($files))->setName($name);
    }

    public function setName(?string $name): self
    {
        $this->outputName = Str::finish($name, ".zip");

        return $this;
    }

    public function has($zipPath): bool
    {
        return $this->queue->has(trim($zipPath, '/'));
    }

    /**
     * @param  int|null  $size  the file's size in bytes, if you know it, to save looking it up
     */
    public function add($source, ?string $zipPath = null, ?int $size = null): self
    {
        if (!$source instanceof FileContract) {
            $source = File::make($source, $zipPath);
        }

        if ($size !== null) {
            $source->setFilesize($size);
        }

        $this->queue->addItem($source);

        return $this;
    }

    /**
     * @param  int|null  $size  the file's size in bytes, if you know it, to save looking it up
     */
    public function addFromDisk($disk, $source, ?string $zipPath = null, ?int $size = null): self
    {
        return $this->add(File::makeFromDisk($disk, $source, $zipPath), size: $size);
    }

    public function addRaw($content, string $zipPath): self
    {
        return $this->add(new TempFile($content, $zipPath));
    }

    public function extend(string $fileClass): void
    {
        app(Factory::class)->extend($fileClass);
    }

    public function addDirectory(string $name): self
    {
        $this->directories[] = $name;

        return $this;
    }

    public function setMeta(array $meta): self
    {
        $this->meta = collect($meta);

        return $this;
    }

    public function getMeta(): Collection
    {
        return $this->meta ?? collect();
    }

    public function setComment(string $comment): self
    {
        $this->comment = $comment;

        return $this;
    }

    public function getComment(): string
    {
        return $this->comment;
    }

    public function cache($output): self
    {
        $this->cacheOutput = match (true) {
            $output instanceof StreamInterface => $output,
            $output instanceof FileContract    => $output,
            is_string($output)                 => File::makeWriteable($output),
            default                            => throw new InvalidArgumentException('Invalid cache output provided'),
        };

        return $this;
    }

    public function cacheToDisk($disk, $output): self
    {
        return $this->cache(File::makeWriteableFromDisk($disk, $output));
    }

    public function saveTo($output): int
    {
        $output = match (true) {
            $output instanceof StreamInterface => $output,
            $output instanceof FileContract    => $output,
            is_string($output)                 => File::makeWriteable(Str::finish($output, "/").$this->getOutputName()),
            default                            => throw new InvalidArgumentException('Invalid output provided'),
        };

        if ($this->handoff && ($size = Handoff::save($this, $output)) !== null) {
            return $this->bytesSent = $size;
        }

        $this->outputStream = match (true) {
            $output instanceof OutputStream    => $output,
            $output instanceof StreamInterface => new OutputStream($output),
            default                            => $output->getWritableStream(),
        };

        $this->sendHeaders = false;

        return $this->process();
    }

    public function saveToDisk($disk, $path): int
    {
        return $this->saveTo(File::makeWriteableFromDisk($disk, Str::finish($path, "/").$this->getOutputName()));
    }

    public function process(): int
    {
        $zip = $this->prepare();

        if ($this->canPredictZipSize()) {
            $size = $zip->finish();
            $this->header('Content-Length: '.$size);
            $this->header('X-Accel-Buffering: no');

            event(new ZipStreaming($this, $zip, $size));

            $zip->executeSimulation();
        } else {
            event(new ZipStreaming($this, $zip));

            $size = $zip->finish();
        }

        if (isset($this->cacheOutputStream)) {
            $this->cacheOutputStream->close();
        }

        $this->bytesSent = $size;

        event(new ZipStreamed($this, $zip, $size));

        if (isset($this->afterProcessing)) {
            ($this->afterProcessing)($this, $zip, $size);
        }

        return $size;
    }

    public function then(Closure $callback): self
    {
        $this->afterProcessing = $callback;

        return $this;
    }

    /**
     * Have the hand-off server build the zip. $server names one from zipstream.handoff.servers,
     * such as the one nearest the files; null means the main one.
     */
    public function handoff(?string $server = null): self
    {
        $this->handoff = true;
        $this->handoffServer = $server;

        return $this;
    }

    public function isHandedOff(): bool
    {
        return $this->handoff;
    }

    public function getHandoffServer(): ?string
    {
        return $this->handoffServer;
    }

    public function getFiles(): Collection
    {
        return $this->queue->values();
    }

    public function getDirectories(): array
    {
        return $this->directories;
    }

    public function hasCache(): bool
    {
        return isset($this->cacheOutput);
    }

    public function getCacheOutput(): StreamInterface|FileContract|null
    {
        return $this->cacheOutput ?? null;
    }

    public function hasAfterProcessing(): bool
    {
        return isset($this->afterProcessing);
    }

    public function canPredictZipSize(): bool
    {
        return config('zipstream.predict_size')
            && config('zipstream.compression_method') === 'store'
            && $this->queue->every->canPredictZipDataSize();
    }

    public function getFingerprint(): string
    {
        return md5(
            $this->queue->map->getFingerprint()->sort()->implode('')
            . $this->getOutputName()
            . $this->getComment()
            . serialize($this->getMeta()->sort()->toArray())
        );
    }

    public function getOutputName(): string
    {
        return $this->outputName ?? 'download.zip';
    }

    public function getFinalSize(): int
    {
        return $this->bytesSent;
    }

    public function response(): StreamedResponse
    {
        if ($this->isHandedOff() && $response = Handoff::respond($this)) {
            return $response;
        }

        $this->sendHeaders = true;

        return new StreamedResponse(function () {
            $this->process();
        }, 200);
    }

    public function toResponse($request): StreamedResponse
    {
        return $this->response();
    }

    protected function prepare(): ZipStream
    {
        $zip = new ZipStream(
            operationMode: $this->canPredictZipSize() ? OperationMode::SIMULATE_STRICT : OperationMode::NORMAL,
            comment: $this->getComment(),
            outputStream: $this->getOutputStream(),
            httpHeaderCallback: $this->header(...),
            outputName: $this->getOutputName(),
            // Flushing sends the web response's headers, so only when the zip is the response.
            flushOutput: $this->sendHeaders
        );

        $this->queue->each->prepare($zip);

        foreach($this->directories as $directory) {
            $zip->addDirectory($directory);
        }

        return $zip;
    }

    protected function getOutputStream(): StreamInterface
    {
        if (!isset($this->outputStream)) {
            $this->outputStream = new OutputStream(fopen('php://output', 'wb'));
        }

        if (isset($this->cacheOutput)) {
            $this->cacheOutputStream ??= $this->cacheOutput instanceof FileContract
                ? $this->cacheOutput->getWritableStream()
                : $this->cacheOutput;
            $this->outputStream->cacheTo($this->cacheOutputStream);
        }

        return $this->outputStream;
    }

    protected function header(string $header): static
    {
        if($this->sendHeaders) {
            header($header);
        }

        return $this;
    }
}