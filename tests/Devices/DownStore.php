<?php

namespace Tey\Concierge\Tests\Devices;

use Illuminate\Contracts\Cache\Store;
use RuntimeException;

/** A cache store that is down: every read and write throws, and is counted. */
final class DownStore implements Store
{
    public int $calls = 0;

    public function get($key): mixed
    {
        $this->refuse();
    }

    public function many(array $keys): array
    {
        $this->refuse();
    }

    public function put($key, $value, $seconds): bool
    {
        $this->refuse();
    }

    public function putMany(array $values, $seconds): bool
    {
        $this->refuse();
    }

    public function increment($key, $value = 1): int|bool
    {
        $this->refuse();
    }

    public function decrement($key, $value = 1): int|bool
    {
        $this->refuse();
    }

    public function forever($key, $value): bool
    {
        $this->refuse();
    }

    public function touch($key, $seconds): bool
    {
        $this->refuse();
    }

    public function forget($key): bool
    {
        $this->refuse();
    }

    public function flush(): bool
    {
        $this->refuse();
    }

    public function getPrefix(): string
    {
        return '';
    }

    private function refuse(): never
    {
        $this->calls++;

        throw new RuntimeException('connection refused');
    }
}
