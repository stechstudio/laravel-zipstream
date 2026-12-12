<?php

namespace STS\ZipStream\Tests\Handoff;

use STS\ZipStream\OutputStream;
use ZipArchive;

/**
 * Checks a zip the real server built against the one PHP builds from the same Builder.
 */
trait ComparesZips
{
    /** The server's log, shown when a wait times out. */
    abstract protected function serverLog(): string;

    protected function waitFor(\Closure $done, string $what): void
    {
        for ($i = 0; $i < 200 && !$done(); $i++) {
            usleep(50_000);
        }

        $this->assertTrue($done(), "timed out waiting for {$what}; server log ends:\n".substr(file_get_contents($this->serverLog()), -2000));
    }

    /**
     * Build the zip with PHP and check the server's zip at $serverPath holds the same entries.
     */
    protected function assertMatchesPhpZip(\Closure $make, string $serverPath): void
    {
        $phpPath = dirname($serverPath).'/php.zip';
        $make()->saveTo(new OutputStream(fopen($phpPath, 'w')));

        foreach (['php' => $phpPath, 'server' => $serverPath] as $label => $path) {
            $this->assertZipToolsAccept($label, $path);
        }

        // Some libzip versions reject zipstream-php's own Zip64 zips under CHECKCONS, but the server's must pass.
        $server = new ZipArchive();
        $this->assertTrue($server->open($serverPath, ZipArchive::CHECKCONS), 'libzip '.ZipArchive::LIBZIP_VERSION.' rejects the server zip under CHECKCONS');
        $php = new ZipArchive();
        if ($php->open($phpPath, ZipArchive::CHECKCONS) !== true) {
            $this->assertTrue($php->open($phpPath));
        }

        $this->assertSame($php->numFiles, $server->numFiles);
        $this->assertSame($php->getArchiveComment(), $server->getArchiveComment());

        for ($i = 0; $i < $php->numFiles; $i++) {
            $p = $php->statIndex($i);
            $s = $server->statIndex($i);
            $this->assertSame($p['name'], $s['name']);
            $this->assertSame($p['crc'], $s['crc'], $p['name']);
            $this->assertSame($p['size'], $s['size'], $p['name']);
            $this->assertSame($php->getCommentIndex($i), $server->getCommentIndex($i), $p['name']);
            if ($p['size'] < 64 * 1024 ** 2) {
                $this->assertSame($php->getFromIndex($i), $server->getFromIndex($i), $p['name']);
            }
        }

        $server->close();
        $php->close();
    }

    /**
     * Info-ZIP's unzip and Python's zipfile each check the zip their own way, when they're installed.
     */
    protected function assertZipToolsAccept(string $label, string $path): void
    {
        $checks = [
            'unzip' => ['unzip', '-tqq', $path],
            'python3' => ['python3', '-m', 'zipfile', '-t', $path],
        ];

        foreach ($checks as $tool => $command) {
            if (trim((string) shell_exec('command -v '.$tool)) === '') {
                continue;
            }

            $output = [];
            exec(implode(' ', array_map('escapeshellarg', $command)).' 2>&1', $output, $status);

            // unzip warns (exit 1) on any zip with no entries.
            if ($tool === 'unzip' && $status === 1 && str_contains(implode("\n", $output), 'zipfile is empty')) {
                continue;
            }

            $this->assertSame(0, $status, "{$tool} rejects the {$label} zip: ".implode("\n", $output));
        }
    }
}
