<?php

namespace STS\ZipStream\Handoff;

use STS\ZipStream\Exceptions\HandoffNotConfiguredException;

/**
 * One of the hand-off services listed under handoff.servers, picked with ->handoff('name').
 */
class NamedServer
{
    public function __construct(
        public readonly string $name,
        public readonly string $url,
        public readonly string $key,
        public readonly string $secret,
    ) {
    }

    /**
     * @throws HandoffNotConfiguredException when the config has no server with this name
     */
    public static function find(string $name): self
    {
        // Not config()'s dot syntax: a name can have dots.
        $server = self::all()[$name] ?? throw new HandoffNotConfiguredException(
            "There's no hand-off server named [{$name}]. Add it to zipstream.handoff.servers."
        );

        return new self(
            $name,
            rtrim((string) ($server['url'] ?? ''), '/'),
            (string) (($server['key'] ?? '') ?: config('zipstream.handoff.key')),
            // Never the one derived from APP_KEY: a service on another box can't know it.
            (string) (($server['secret'] ?? '') ?: config('zipstream.handoff.secret')),
        );
    }

    /** Every named server's settings, by name. A config file published before they existed has none. */
    public static function all(): array
    {
        return (array) config('zipstream.handoff.servers', []);
    }

    /**
     * What's wrong with this server's settings, or null.
     */
    public function problem(): ?string
    {
        if ($this->secret === '') {
            return "The [{$this->name}] hand-off server needs a secret. Set one in zipstream.handoff.servers, or set ZIPSTREAM_HANDOFF_SECRET.";
        }

        return Handoff::urlProblem($this->url, "The [{$this->name}] hand-off server's url");
    }

    public function driver(): ServiceDriver
    {
        return new ServiceDriver(app('zipstream.handoff.http'), $this->url, $this->name);
    }
}
