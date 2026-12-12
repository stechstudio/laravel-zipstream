<?php

namespace STS\ZipStream\Tests\Handoff;

use STS\ZipStream\Handoff\Server;

/** A Server with a fixed platform, scripted health replies and no real waiting. */
class FakeServer extends Server
{
    public string $os = 'Linux';

    public string $machine = 'x86_64';

    /** @var array<int, array|null|callable> Replies health() returns in turn; the last one repeats. */
    public array $healthReplies = [null];

    public ?bool $reloadResult = null;

    public int $reloads = 0;

    public int $slept = 0;

    /** Seconds on the fake clock; sleep() moves it on. */
    public float $clock = 0;

    protected function os(): string
    {
        return $this->os;
    }

    protected function machine(): string
    {
        return $this->machine;
    }

    public function health(): ?array
    {
        $reply = count($this->healthReplies) > 1 ? array_shift($this->healthReplies) : $this->healthReplies[0];

        return is_callable($reply) ? $reply() : $reply;
    }

    public function reload(int $timeout = 15): bool
    {
        if ($this->reloadResult === null) {
            return parent::reload($timeout);
        }
        $this->reloads++;

        return $this->reloadResult;
    }

    public ?array $execd = null;

    public function exec(string $binary, array $args): void
    {
        $this->execd = [$binary, $args];
    }

    protected function sleep(int $ms): void
    {
        $this->slept += $ms;
        $this->clock += $ms / 1000;
    }

    protected function now(): float
    {
        return $this->clock;
    }
}
