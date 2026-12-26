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

        if (!self::valid($server)) {
            throw new HandoffNotConfiguredException("The [{$name}] hand-off server in zipstream.handoff.servers must be an array whose url, key and secret are strings.");
        }

        $setting = fn (string $key) => (string) (filled($server[$key] ?? null) ? $server[$key] : config("zipstream.handoff.{$key}"));

        return new self(
            $name,
            rtrim((string) ($server['url'] ?? ''), '/'),
            $setting('key'),
            // Never the one derived from APP_KEY: a service on another box can't know it.
            $setting('secret'),
        );
    }

    /** Whether a server's settings are an array, and each one is text or left out. */
    public static function valid(mixed $server): bool
    {
        return is_array($server) && array_filter(
            [$server['url'] ?? null, $server['key'] ?? null, $server['secret'] ?? null],
            fn ($value) => $value !== null && !is_scalar($value)
        ) === [];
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
