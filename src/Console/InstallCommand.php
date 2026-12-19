<?php

namespace STS\ZipStream\Console;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Console\Command;
use RuntimeException;
use STS\ZipStream\Handoff\Server;

class InstallCommand extends Command
{
    use RunsLocalServer;

    protected $signature = 'zipstream:install
        {--force : Reinstall even if this version is already installed}
        {--binary= : Install this zipstream-local file instead of downloading one}
        {--no-reload : Don\'t reload a running server}';

    protected $description = 'Install or upgrade the hand-off server, and reload it if it is running';

    public const RELEASES = 'https://github.com/stechstudio/zipstream-server/releases/download';

    public function handle(Server $server): int
    {
        if ($this->usesService()) {
            return self::FAILURE;
        }

        try {
            [$os, $arch] = $server->platform();
            $server->prepare();
            $firstInstall = $server->installedVersion() === null;
            $version = $this->withLock($server, fn () => $this->install($server, $os, $arch));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (!config('zipstream.handoff.enabled')) {
            $this->warn('Hand-off is off, so every zip still streams through PHP. Add ZIPSTREAM_HANDOFF_ENABLED=true to .env, then run php artisan optimize to rebuild the config and route caches.');

            if ($firstInstall) {
                $this->setupSteps($server);
            }

            return self::SUCCESS;
        }

        $health = $server->health();

        if ($health === null) {
            $firstInstall
                ? $this->setupSteps($server)
                : $this->warn("zipstream-server {$version} is installed, but not running. Check the daemon that runs php artisan zipstream:serve.");

            return self::SUCCESS;
        }

        $build = (string) ($health['build'] ?? 'unknown');

        if (ltrim($build, 'v') === $version && ($health['config_hash'] ?? null) === $server->configHash()) {
            $this->info("zipstream-server {$version} is installed and running.");
        } elseif ($this->option('no-reload')) {
            $this->warn("zipstream-server {$build} is running. Run php artisan zipstream:reload to switch to {$version} and the current config.");
        } elseif ($server->reload()) {
            $this->info("Reloaded zipstream-server to {$version}.");
        } else {
            // The old worker keeps serving, so a deploy shouldn't fail over this; the next install retries.
            $this->warn("zipstream-server didn't reload within 15 seconds; {$build} is still serving. Check the daemon's log.");
        }

        return self::SUCCESS;
    }

    /** Put the wanted version in bin/ and point current at it. Returns the version. */
    protected function install(Server $server, string $os, string $arch): string
    {
        $binary = $this->option('binary');
        $version = $binary ? $this->versionOf($binary) : $server->version();
        $target = $server->path("bin/zipstream-local-{$version}");
        $previous = $server->installedVersion();

        if ($this->option('force') || !is_file($target)) {
            $binary
                ? $this->copy($binary, $target)
                : $this->download($server, $version, "zipstream-local-{$os}-{$arch}", $target);
            $installed = true;
        }

        if (isset($installed) || $previous !== $version) {
            $this->link($server, basename($target));
            $this->prune($server, [$version, $previous]);
            $this->info("Installed zipstream-server {$version}.");
        }

        $server->writeConfig();

        return $version;
    }

    /** Two deploys at once shouldn't interleave their downloads and links. */
    protected function withLock(Server $server, callable $callback): mixed
    {
        $lock = fopen($server->path('bin/.lock'), 'c');
        flock($lock, LOCK_EX);

        try {
            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    protected function download(Server $server, string $version, string $name, string $target): void
    {
        $base = self::RELEASES."/v{$version}";
        $gz = $this->tempPath($server);
        $tmp = $this->tempPath($server);

        try {
            $checksums = $this->get("{$base}/checksums.txt", $version, $name);
            $this->get("{$base}/{$name}.gz", $version, $name, $gz);

            $expected = $this->checksumFor($checksums, "{$name}.gz")
                ?? throw new RuntimeException("The v{$version} release has no checksum for {$name}.gz. Nothing was installed.");

            if (!hash_equals($expected, hash_file('sha256', $gz))) {
                throw new RuntimeException("The download of {$name}.gz doesn't match its checksum. Nothing was installed.");
            }

            $this->gunzip($gz, $tmp);
            $this->move($tmp, $target);
        } finally {
            $this->remove($gz, $tmp);
        }
    }

    /** GET a release file: into $sink if given, otherwise returned. */
    protected function get(string $url, string $version, string $name, ?string $sink = null): string
    {
        try {
            $response = app('zipstream.handoff.http')->request('GET', $url, [
                'connect_timeout' => 10,
                'timeout' => 300,
                'http_errors' => false,
            ] + ($sink ? ['sink' => $sink] : []));
        } catch (GuzzleException $e) {
            throw new RuntimeException("Couldn't download {$url}: {$e->getMessage()}");
        }

        return match ($status = $response->getStatusCode()) {
            200 => $sink ? '' : (string) $response->getBody(),
            404 => throw new RuntimeException('There is no zipstream-server release v'.$version.' for '.substr($name, strlen('zipstream-local-')).'.'),
            default => throw new RuntimeException("Couldn't download {$url}: HTTP {$status}."),
        };
    }

    /** The SHA-256 for $file from `sha256sum` output, which may mark binary mode with `*`. */
    protected function checksumFor(string $checksums, string $file): ?string
    {
        foreach (preg_split('/\R/', $checksums) as $line) {
            if (preg_match('/^([0-9a-f]{64}) [ *](.+)$/i', trim($line), $m) && $m[2] === $file) {
                return strtolower($m[1]);
            }
        }

        return null;
    }

    protected function gunzip(string $gz, string $out): void
    {
        $in = gzopen($gz, 'rb');
        $to = fopen($out, 'wb');

        try {
            while (!gzeof($in)) {
                $chunk = gzread($in, 1 << 20);
                if ($chunk === false || fwrite($to, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException("Couldn't unzip the download into {$out}.");
                }
            }
        } finally {
            gzclose($in);
            fclose($to);
        }
    }

    protected function versionOf(string $binary): string
    {
        if (!is_file($binary)) {
            throw new RuntimeException("There's no file at {$binary}.");
        }

        exec(escapeshellarg($binary).' -version 2>/dev/null', $output, $code);
        $version = ltrim(trim($output[0] ?? ''), 'v');

        if ($code !== 0 || !preg_match('/^\d+\.\d+\.\d+[0-9A-Za-z.+-]*$/', $version)) {
            throw new RuntimeException("Couldn't read a version from {$binary} -version. Is it a zipstream-local binary for this machine?");
        }

        return $version;
    }

    protected function copy(string $binary, string $target): void
    {
        $tmp = $target.'.'.bin2hex(random_bytes(6));

        try {
            if (!copy($binary, $tmp)) {
                throw new RuntimeException("Couldn't copy {$binary} into ".dirname($target).'.');
            }
            $this->move($tmp, $target);
        } finally {
            $this->remove($tmp);
        }
    }

    protected function move(string $tmp, string $target): void
    {
        if (!chmod($tmp, 0755) || !rename($tmp, $target)) {
            throw new RuntimeException("Couldn't install {$target}.");
        }
    }

    /** Point bin/current at $file in one step, by renaming a new link over it. */
    protected function link(Server $server, string $file): void
    {
        $tmp = $this->tempPath($server);

        if (!symlink($file, $tmp) || !rename($tmp, $server->currentLink())) {
            $this->remove($tmp);

            throw new RuntimeException("Couldn't point {$server->currentLink()} at {$file}.");
        }
    }

    /** Delete every version but these, so a rollback still has the previous one. */
    protected function prune(Server $server, array $keep): void
    {
        foreach (glob($server->path('bin/zipstream-local-*')) as $file) {
            if (!in_array(substr(basename($file), strlen('zipstream-local-')), $keep, true)) {
                $this->remove($file);
            }
        }
    }

    protected function tempPath(Server $server): string
    {
        return $server->path('bin/.tmp-'.bin2hex(random_bytes(6)));
    }

    protected function remove(string ...$paths): void
    {
        foreach ($paths as $path) {
            if (is_link($path) || file_exists($path)) {
                unlink($path);
            }
        }
    }

    protected function setupSteps(Server $server): void
    {
        $location = rtrim((string) config('zipstream.handoff.local.internal_path'), '/').'/';

        $this->line('');
        $this->line('Next, run the server as a daemon (a Ploi daemon, a supervisor program or a systemd unit) as the site user:');
        $this->line('');
        $this->line('    php artisan zipstream:serve');
        $this->line('');
        $this->line("Then add this to the site's nginx config, inside the server block, and reload nginx:");
        $this->line('');
        $this->line("    location {$location} {");
        $this->line('        internal;');
        $this->line("        proxy_pass http://unix:{$server->socket()}:/zips/;");
        $this->line('        proxy_buffering off;');
        $this->line('        proxy_read_timeout 1h;');
        $this->line('    }');
        $this->line('');
        $this->line('Then check the whole path with php artisan zipstream:handoff-check.');
    }
}
