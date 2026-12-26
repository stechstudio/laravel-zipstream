<?php

namespace STS\ZipStream\Handoff;

use STS\ZipStream\Builder;
use STS\ZipStream\Contracts\FileContract;
use STS\ZipStream\Contracts\HandoffSource;
use STS\ZipStream\Contracts\HandoffTarget;
use STS\ZipStream\Models\File;
use STS\ZipStream\Models\S3File;
use STS\ZipStream\Models\TempFile;
use ZipStream\CompressionMethod;

class ListBuilder
{
    public const VERSION = 1;

    /** The most raw data the server takes in one list. Sending it needs about 4 times as much PHP memory. */
    public const MAX_DATA = 8 * 1024 * 1024;

    /**
     * Methods that change how a file's bytes are read. The server reads the raw source,
     * so a subclass that overrides one of these, but not toHandoffSource(), would get wrong bytes.
     */
    public const READ_METHODS = ['getReadableStream', 'buildReadableStream', 'calculateFilesize'];

    /** The same for writing: a subclass overriding these, but not toHandoffTarget(), would get a different file. */
    public const WRITE_METHODS = ['getWritableStream', 'buildWritableStream'];

    /**
     * Every reason this zip can't be handed off, as readable sentences. $save is saveTo()'s output.
     */
    public static function problems(Builder $zip, ?array $files = null, mixed $save = null): array
    {
        $files ??= self::files($zip);
        $problems = [];

        if ($zip->hasCache() && $problem = self::targetProblem($zip->getCacheOutput(), 'cache()', self::service($zip))) {
            $problems[] = $problem;
        }

        if ($save !== null && $problem = self::targetProblem($save, 'saveTo()', self::service($zip))) {
            $problems[] = $problem;
        }

        if ($zip->hasAfterProcessing()) {
            $problems[] = 'then() callbacks cannot run on the hand-off server';
        }

        if (config('zipstream.compression_method') === 'deflate') {
            $problems[] = 'compression_method is set to deflate, and the hand-off server only stores';
        }

        foreach ($zip->getFiles() as $file) {
            if ($file instanceof File && $file->getOption('compressionMethod') === CompressionMethod::DEFLATE) {
                $problems[] = "{$file->getZipPath()} uses deflate compression, and the hand-off server only stores";
            }

            if (!$file instanceof HandoffSource) {
                $problems[] = "{$file->getZipPath()} (".get_class($file).') does not implement HandoffSource';
            } elseif ($method = self::overriddenMethod($file, 'toHandoffSource', self::READ_METHODS)) {
                $problems[] = "{$file->getZipPath()} (".get_class($file).") overrides {$method}() but not toHandoffSource(), so the hand-off server would send different bytes";
            }
        }

        if (self::service($zip)) {
            foreach ($files as $entry) {
                if (isset($entry['path'])) {
                    $problems[] = "{$entry['name']} is a local file, which the service driver can't read; store it on S3 or another URL source";
                }
            }
        }

        return $problems;
    }

    /**
     * Why this zip has too much addRaw() data to send, or null. PHP streams these. Call this
     * before files(), which copies the data.
     */
    public static function oversized(Builder $zip): ?string
    {
        $data = $zip->getFiles()->whereInstanceOf(TempFile::class)->sum(fn (TempFile $file) => strlen($file->getSource()));

        return $data > self::MAX_DATA
            ? "its raw data totals {$data} bytes, over the ".self::MAX_DATA.'-byte limit'
            : null;
    }

    /**
     * Why this list can't be sent even though the zip is supported, or null. PHP streams these.
     */
    public static function unsendable(array $list): ?string
    {
        $invalid = null;
        array_walk_recursive($list, function ($value) use (&$invalid) {
            if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                $invalid ??= mb_scrub($value, 'UTF-8');
            }
        });

        if ($invalid !== null) {
            return "a name, path, url or comment is not valid UTF-8: {$invalid}";
        }

        $names = [...array_column($list['files'], 'name'), ...$list['directories']];

        $counts = array_count_values($names);

        foreach ($counts as $name => $count) {
            if ($count > 1) {
                return "more than one entry is named {$name} once special characters are replaced";
            }
        }

        return null;
    }

    /**
     * Why the server can't write this cache() or saveTo() output, or null. $service is whether it
     * runs on another box; null goes by the configured driver.
     */
    public static function targetProblem(mixed $output, string $method, ?bool $service = null): ?string
    {
        $service ??= config('zipstream.handoff.driver') === 'service';

        if (!$output instanceof FileContract) {
            return "{$method} to a stream can't be handed off; pass a file path or disk";
        }

        $where = "{$method} to {$output->getSource()} (".get_class($output).')';

        if (!$output instanceof HandoffTarget) {
            return "{$where} does not implement HandoffTarget";
        }

        if ($overridden = self::overriddenMethod($output, 'toHandoffTarget', self::WRITE_METHODS)) {
            return "{$where} overrides {$overridden}() but not toHandoffTarget(), so the hand-off server would write a different file";
        }

        if ($output instanceof S3File && $output->isAnonymous()) {
            return "{$method} to {$output->getSource()} needs S3 credentials to presign the upload";
        }

        if ($service && isset($output->toHandoffTarget()['path'])) {
            return "{$method} to {$output->getSource()} is a local file, which the service driver can't write; use an S3 disk";
        }

        return null;
    }

    /**
     * Whether the server runs on another box, so it can't reach this one's files. A named server always does.
     */
    protected static function service(Builder $zip): bool
    {
        return $zip->getHandoffServer() !== null || config('zipstream.handoff.driver') === 'service';
    }

    /**
     * The first of $methods a subclass overrides below the class that declares $handoffMethod.
     */
    protected static function overriddenMethod(object $file, string $handoffMethod, array $methods): ?string
    {
        $handoffClass = (new \ReflectionMethod($file, $handoffMethod))->getDeclaringClass()->getName();

        foreach ($methods as $method) {
            if (method_exists($file, $method)
                && is_subclass_of((new \ReflectionMethod($file, $method))->getDeclaringClass()->getName(), $handoffClass)) {
                return $method;
            }
        }

        return null;
    }

    /**
     * The version 1 list the hand-off server reads. Call problems() first: an output
     * that isn't a HandoffTarget is left out here.
     */
    public static function build(Builder $zip, string $key, string $callbackUrl, ?array $files = null, ?HandoffTarget $save = null): array
    {
        $list = [
            'v' => self::VERSION,
            'key' => $key,
            'name' => $zip->getOutputName(),
            'comment' => $zip->getComment(),
            'files' => $files ?? self::files($zip),
            'directories' => array_values(array_unique(array_map(
                fn (string $dir) => self::filterName(str_ends_with($dir, '/') ? $dir : $dir.'/'),
                $zip->getDirectories()
            ))),
            'callback' => $callbackUrl,
        ];

        if (($cache = $zip->getCacheOutput()) instanceof HandoffTarget) {
            $list['cache'] = $cache->toHandoffTarget();
        }

        if ($save) {
            $list['save'] = $save->toHandoffTarget();
        }

        return $list;
    }

    /**
     * The list's file entries, resolving each source once: presigning S3 URLs is the slow part.
     * Files that aren't a HandoffSource are left out; problems() reports them.
     */
    public static function files(Builder $zip): array
    {
        $files = $zip->getFiles()->filter(fn ($file) => $file instanceof HandoffSource);

        // Sizes in the list spare a service, such as a Cloudflare Worker, a lookup per file.
        // A local server looks sizes up cheaply, so it doesn't need them.
        if (self::service($zip)) {
            (new S3Sizes())->fill($files);
        }

        return $files
            ->map(fn (HandoffSource $file) => self::file($file))
            ->values()
            ->all();
    }

    protected static function file(HandoffSource $file): array
    {
        $entry = ['name' => self::filterName($file->getZipPath())];

        if ($file instanceof File && $file->hasKnownFilesize()) {
            $entry['size'] = $file->getFilesize();
        }

        $source = $file->toHandoffSource();

        if (array_key_exists('data', $source)) {
            $source['data'] = base64_encode($source['data']);
        }

        $entry += $source;

        if ($file instanceof File && $file->getComment() !== '') {
            $entry['comment'] = $file->getComment();
        }

        return $entry;
    }

    /**
     * zipstream-php's own filter (File::filterFilename), so names match a PHP-built zip.
     */
    public static function filterName(string $name): string
    {
        return str_replace(['\\', ':', '*', '?', '"', '<', '>', '|'], '_', ltrim($name, '/'));
    }
}
