<?php

namespace STS\ZipStream\Handoff;

use STS\ZipStream\Builder;
use STS\ZipStream\Contracts\HandoffSource;
use STS\ZipStream\Models\File;
use ZipStream\CompressionMethod;

class ListBuilder
{
    public const VERSION = 1;

    public const MAX_DATA = 1048576;

    /**
     * Every reason this zip can't be handed off, as readable sentences.
     */
    public static function problems(Builder $zip): array
    {
        $problems = [];

        if ($zip->hasCache()) {
            $problems[] = 'cache() and cacheToDisk() are not supported with handoff() yet';
        }

        if ($zip->hasAfterProcessing()) {
            $problems[] = 'then() callbacks cannot run on the hand-off server';
        }

        if (config('zipstream.compression_method') === 'deflate') {
            $problems[] = 'compression_method is set to deflate, and the hand-off server only stores';
        }

        $data = 0;

        foreach ($zip->getFiles() as $file) {
            if ($file instanceof File && $file->getOption('compressionMethod') === CompressionMethod::DEFLATE) {
                $problems[] = "{$file->getZipPath()} uses deflate compression, and the hand-off server only stores";
            }

            if (!$file instanceof HandoffSource) {
                $problems[] = "{$file->getZipPath()} (".get_class($file).') does not implement HandoffSource';
                continue;
            }

            $data += strlen($file->toHandoffSource()['data'] ?? '');
        }

        if ($data > self::MAX_DATA) {
            $problems[] = "inline data totals {$data} bytes, over the ".self::MAX_DATA.'-byte limit';
        }

        return $problems;
    }

    /**
     * The version 1 list the hand-off server reads.
     */
    public static function build(Builder $zip, string $key, string $callbackUrl): array
    {
        return [
            'v' => self::VERSION,
            'key' => $key,
            'name' => $zip->getOutputName(),
            'comment' => $zip->getComment(),
            'files' => $zip->getFiles()->map(fn ($file) => self::file($file))->values()->all(),
            'directories' => array_map(
                fn (string $dir) => self::filterName(str_ends_with($dir, '/') ? $dir : $dir.'/'),
                $zip->getDirectories()
            ),
            'callback' => $callbackUrl,
        ];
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
