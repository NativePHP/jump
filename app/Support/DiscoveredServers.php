<?php

namespace App\Support;

/** LAN servers discovered during this Jump session, shared across native events. */
class DiscoveredServers
{
    /** @var array<string, array{host: string, port: string, name: string}> */
    private array $servers = [];

    public function put(string $host, string $port, string $name): void
    {
        $this->servers[$host.':'.$port] = compact('host', 'port', 'name');
    }

    public function forget(string $host, string $port): void
    {
        unset($this->servers[$host.':'.$port]);
    }

    /**
     * Drop everything. Used when returning from a remote Jump session: any
     * ServerLost fired while the session was live was forked to the (dead)
     * remote app instead of this store, so entries here may be phantoms.
     */
    public function flush(): void
    {
        $this->servers = [];
    }

    /** @return list<array{host: string, port: string, name: string}> */
    public function all(): array
    {
        return array_values($this->servers);
    }

    public function count(): int
    {
        return count($this->servers);
    }

    public function isEmpty(): bool
    {
        return $this->servers === [];
    }
}
