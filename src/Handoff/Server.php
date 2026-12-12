<?php

namespace STS\ZipStream\Handoff;

use DateTimeImmutable;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;
use STS\ZipStream\Contracts\HandoffDriver;

/**
 * The app's own zipstream-server: where it lives on disk, its config, and
 * whether it's running. Everything sits in one folder, by default
 * storage/zipstream:
 *
 *   bin/zipstream-local-<version>   one file per installed version
 *   bin/current                     link to the version in use
 *   config.json                     written from Laravel config, mode 0600
 *   server.sock                     the socket nginx and PHP talk to
 *   pending/                        download lists waiting for their GET
 */
class Server
{
    /** The zipstream-server release this package release was tested against. */
    public const VERSION = '1.0.2';

    public function version(): string
    {
        return ltrim((string) (config('zipstream.handoff.local.version') ?: self::VERSION), 'v');
    }

    /**
     * A path inside the folder. The folder is resolved through symlinks:
     * storage_path() points into a release folder that a zero-downtime deploy
     * deletes later, while the shared folder it links to stays.
     */
    public function path(string $relative = ''): string
    {
        $base = (string) config('zipstream.handoff.local.path');
        $base = realpath($base) ?: rtrim($base, '/');

        return $relative === '' ? $base : $base.'/'.$relative;
    }

    /** Create the folder and its bin and pending folders. */
    public function prepare(): void
    {
        foreach (['' => 0755, 'bin' => 0755, 'pending' => 0700] as $dir => $mode) {
            $path = $this->path($dir);
            if (!is_dir($path) && !@mkdir($path, $mode, true) && !is_dir($path)) {
                throw new RuntimeException("Couldn't create {$path}. Check that the app can write there.");
            }
        }
        // Laravel's .gitignore doesn't cover this folder, and config.json holds secrets.
        if (!file_exists($ignore = $this->path('.gitignore'))) {
            file_put_contents($ignore, "*\n");
        }
    }

    public function socket(): string
    {
        return config('zipstream.handoff.local.socket') ?: $this->path('server.sock');
    }

    public function currentLink(): string
    {
        return $this->path('bin/current');
    }

    public function configPath(): string
    {
        return $this->path('config.json');
    }

    public function pendingDir(): string
    {
        return $this->path('pending');
    }

    /** The version bin/current points at, or null if none is installed. */
    public function installedVersion(): ?string
    {
        $target = @readlink($this->currentLink());

        return $target !== false && preg_match('/^zipstream-local-(.+)$/', basename($target), $m) ? $m[1] : null;
    }

    /** @return array{0: string, 1: string} The release's os and arch names. */
    public function platform(): array
    {
        $os = match ($this->os()) {
            'Linux' => 'linux',
            'Darwin' => 'darwin',
            default => null,
        };
        $arch = match (strtolower($this->machine())) {
            'x86_64', 'amd64' => 'amd64',
            'aarch64', 'arm64' => 'arm64',
            default => null,
        };

        if ($os === null || $arch === null) {
            throw new RuntimeException(sprintf(
                'zipstream-server has no build for %s on %s. It runs on Linux and macOS, on x86-64 or ARM64.',
                $this->os(),
                $this->machine()
            ));
        }

        return [$os, $arch];
    }

    protected function os(): string
    {
        return PHP_OS_FAMILY;
    }

    protected function machine(): string
    {
        return php_uname('m');
    }

    /** The server's config, built from Laravel config. */
    public function configContents(): string
    {
        $mode = config('zipstream.handoff.local.socket_mode') ?: '0660';

        return json_encode([
            'socket' => $this->socket(),
            'socket_mode' => is_int($mode) ? sprintf('%04o', $mode) : (string) $mode,
            'pending_dir' => $this->pendingDir(),
            'apps' => [[
                'key' => (string) config('zipstream.handoff.key'),
                'secret' => Handoff::secret(),
                // The server compares resolved paths, and release paths are symlinks.
                'allowed_roots' => array_values(array_filter(array_map(
                    fn ($root) => realpath($root),
                    (array) config('zipstream.handoff.local.allowed_roots', [])
                ))),
            ]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }

    /**
     * Write config.json if its contents would change, or always with $force.
     * The running server reloads when the file changes.
     */
    public function writeConfig(bool $force = false): bool
    {
        $this->prepare();
        $path = $this->configPath();
        $contents = $this->configContents();

        if (!$force && is_file($path) && file_get_contents($path) === $contents) {
            return false;
        }

        $this->atomicWrite($path, $contents, 0600);

        return true;
    }

    public function configHash(): ?string
    {
        return is_file($this->configPath()) ? hash_file('sha256', $this->configPath()) : null;
    }

    /** The running server's /health reply, or null if nothing answers. */
    /**
     * Downloads that workers from before a reload or restart are still finishing.
     * Each one writes its count to <socket>.draining.<pid> and locks that file
     * until it exits, so a file nobody locks is left over from a killed worker.
     */
    public function drainingDownloads(): int
    {
        $prefix = basename($this->socket()).'.draining.';
        $dir = dirname($this->socket());
        $total = 0;

        foreach (@scandir($dir) ?: [] as $name) {
            if (!str_starts_with($name, $prefix) || !ctype_digit(substr($name, strlen($prefix)))) {
                continue;
            }
            $handle = @fopen("{$dir}/{$name}", 'r');
            if ($handle === false) {
                continue;
            }
            if (flock($handle, LOCK_SH | LOCK_NB)) {
                flock($handle, LOCK_UN);
            } else {
                $total += (int) trim((string) fread($handle, 64));
            }
            fclose($handle);
        }

        return $total;
    }

    public function health(): ?array
    {
        try {
            $health = app(HandoffDriver::class)->health();
        } catch (GuzzleException) {
            return null;
        }

        return isset($health['versions']) ? $health : null;
    }

    /**
     * Rewrite config.json so the server swaps in a new worker, then wait for
     * that worker: started after the write, running bin/current's version
     * with this config. False if it doesn't show up within $timeout seconds.
     */
    public function reload(int $timeout = 15): bool
    {
        // Before writing: the new worker can start the moment the file changes.
        $since = microtime(true);
        $this->writeConfig(true);
        $version = $this->installedVersion();
        $hash = $this->configHash();

        $deadline = $this->now() + $timeout;

        while (true) {
            $health = $this->health();
            $started = $this->parseTime($health['started_at'] ?? '');

            if ($started !== null && $started > $since
                && ltrim((string) $health['build'], 'v') === $version
                && ($health['config_hash'] ?? null) === $hash) {
                return true;
            }
            if ($this->now() >= $deadline) {
                return false;
            }
            $this->sleep(250);
        }
    }

    protected function now(): float
    {
        return microtime(true);
    }

    protected function sleep(int $ms): void
    {
        usleep($ms * 1000);
    }

    /** Seconds since the epoch from Go's RFC3339Nano format, which PHP can't parse past microseconds. */
    public function parseTime(string $value): ?float
    {
        if (!preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(?:\.(\d+))?(Z|[+-]\d\d:\d\d)$/', $value, $m)) {
            return null;
        }
        $time = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', $m[1].($m[3] === 'Z' ? '+00:00' : $m[3]));

        return $time ? $time->getTimestamp() + (float) ('0.'.($m[2] ?: '0')) : null;
    }

    /** Replace this process with $binary. Only returns by throwing. */
    public function exec(string $binary, array $args): void
    {
        if (!function_exists('pcntl_exec')) {
            throw new RuntimeException("zipstream:serve needs PHP's pcntl extension, which the CLI here doesn't have.");
        }

        pcntl_exec($binary, $args);

        throw new RuntimeException("Couldn't start {$binary}: ".pcntl_strerror(pcntl_get_last_error()));
    }

    protected function atomicWrite(string $path, string $contents, int $mode): void
    {
        $tmp = dirname($path).'/.'.basename($path).'.'.bin2hex(random_bytes(6));

        try {
            // Set the mode before the contents go in: config.json holds secrets.
            if (!touch($tmp) || !chmod($tmp, $mode) || !$this->fill($tmp, $contents) || !rename($tmp, $path)) {
                throw new RuntimeException("Couldn't write {$path}.");
            }
        } finally {
            if (file_exists($tmp)) {
                unlink($tmp);
            }
        }
    }

    protected function fill(string $file, string $contents): bool
    {
        return file_put_contents($file, $contents) === strlen($contents);
    }
}
