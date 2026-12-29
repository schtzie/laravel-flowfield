<?php

namespace Schtzie\FlowField\Benchmarks\Support;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\TaggableStore;
use Illuminate\Cache\TaggedCache;
use Illuminate\Contracts\Cache\Store;
use RuntimeException;

class CacheStats
{
    public int $get = 0;

    public int $hit = 0;

    public int $miss = 0;

    public int $put = 0;

    public int $forever = 0;

    public int $forget = 0;

    public int $flush = 0;

    public int $tagFlush = 0;

    public int $manyCalls = 0;

    public int $manyKeys = 0;

    public int $manyHits = 0;

    public int $manyMisses = 0;

    public function reset(): void
    {
        $this->get = 0;
        $this->hit = 0;
        $this->miss = 0;
        $this->put = 0;
        $this->forever = 0;
        $this->forget = 0;
        $this->flush = 0;
        $this->tagFlush = 0;
        $this->manyCalls = 0;
        $this->manyKeys = 0;
        $this->manyHits = 0;
        $this->manyMisses = 0;
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return [
            'get' => $this->get,
            'hit' => $this->hit,
            'miss' => $this->miss,
            'put' => $this->put,
            'forever' => $this->forever,
            'forget' => $this->forget,
            'flush' => $this->flush,
            'tag_flush' => $this->tagFlush,
            'many_calls' => $this->manyCalls,
            'many_keys' => $this->manyKeys,
            'many_hits' => $this->manyHits,
            'many_misses' => $this->manyMisses,
        ];
    }
}

class InstrumentedTaggedStore extends TaggableStore
{
    public function __construct(
        protected TaggableStore $inner,
        public CacheStats $stats,
    ) {}

    public function get($key): mixed
    {
        $this->stats->get++;
        $value = $this->inner->get($key);

        if ($value === null) {
            $this->stats->miss++;
        } else {
            $this->stats->hit++;
        }

        return $value;
    }

    public function many(array $keys): array
    {
        $this->stats->manyCalls++;
        $this->stats->manyKeys += count($keys);
        $values = $this->inner->many($keys);

        foreach ($keys as $key) {
            if (array_key_exists($key, $values) && $values[$key] !== null) {
                $this->stats->manyHits++;
            } else {
                $this->stats->manyMisses++;
            }
        }

        return $values;
    }

    public function put($key, $value, $seconds): bool
    {
        $this->stats->put++;

        return $this->inner->put($key, $value, $seconds);
    }

    public function putMany(array $values, $seconds): bool
    {
        return $this->inner->putMany($values, $seconds);
    }

    public function increment($key, $value = 1): int|bool
    {
        return $this->inner->increment($key, $value);
    }

    public function decrement($key, $value = 1): int|bool
    {
        return $this->inner->decrement($key, $value);
    }

    public function forever($key, $value): bool
    {
        $this->stats->forever++;

        return $this->inner->forever($key, $value);
    }

    public function forget($key): bool
    {
        $this->stats->forget++;

        return $this->inner->forget($key);
    }

    public function flush(): bool
    {
        $this->stats->flush++;

        return $this->inner->flush();
    }

    public function touch($key, $seconds): bool
    {
        return $this->inner->touch($key, $seconds);
    }

    public function getPrefix(): string
    {
        return $this->inner->getPrefix();
    }

    public function tags($names): TaggedCache
    {
        $stats = $this->stats;
        $innerTagged = $this->inner->tags($names);

        return new class($innerTagged, $stats) extends TaggedCache
        {
            public function __construct(
                protected TaggedCache $wrapped,
                protected CacheStats $stats,
            ) {
                parent::__construct($wrapped->getStore(), $wrapped->getTags());
            }

            public function get($key, $default = null): mixed
            {
                $this->stats->get++;
                $sentinel = '__bench_miss__';
                $value = $this->wrapped->get($key, $sentinel);

                if ($value === $sentinel) {
                    $this->stats->miss++;

                    return value($default);
                }

                $this->stats->hit++;

                return $value;
            }

            public function put($key, $value, $ttl = null): bool
            {
                $this->stats->put++;

                return $this->wrapped->put($key, $value, $ttl);
            }

            public function forever($key, $value): bool
            {
                $this->stats->forever++;

                return $this->wrapped->forever($key, $value);
            }

            public function forget($key): bool
            {
                $this->stats->forget++;

                return $this->wrapped->forget($key);
            }

            public function flush(): bool
            {
                $this->stats->tagFlush++;

                return $this->wrapped->flush();
            }
        };
    }
}

class InstrumentedStore implements Store
{
    public function __construct(
        protected Store $inner,
        public CacheStats $stats,
    ) {}

    public function get($key): mixed
    {
        $this->stats->get++;
        $value = $this->inner->get($key);

        if ($value === null) {
            $this->stats->miss++;
        } else {
            $this->stats->hit++;
        }

        return $value;
    }

    public function many(array $keys): array
    {
        $this->stats->manyCalls++;
        $this->stats->manyKeys += count($keys);
        $values = $this->inner->many($keys);

        foreach ($keys as $key) {
            if (array_key_exists($key, $values) && $values[$key] !== null) {
                $this->stats->manyHits++;
            } else {
                $this->stats->manyMisses++;
            }
        }

        return $values;
    }

    public function put($key, $value, $seconds): bool
    {
        $this->stats->put++;

        return $this->inner->put($key, $value, $seconds);
    }

    public function putMany(array $values, $seconds): bool
    {
        return $this->inner->putMany($values, $seconds);
    }

    public function increment($key, $value = 1): int|bool
    {
        return $this->inner->increment($key, $value);
    }

    public function decrement($key, $value = 1): int|bool
    {
        return $this->inner->decrement($key, $value);
    }

    public function forever($key, $value): bool
    {
        $this->stats->forever++;

        return $this->inner->forever($key, $value);
    }

    public function forget($key): bool
    {
        $this->stats->forget++;

        return $this->inner->forget($key);
    }

    public function flush(): bool
    {
        $this->stats->flush++;

        return $this->inner->flush();
    }

    public function touch($key, $seconds): bool
    {
        return $this->inner->touch($key, $seconds);
    }

    public function getPrefix(): string
    {
        return $this->inner->getPrefix();
    }
}

class FailingStore extends ArrayStore
{
    public function get($key): mixed
    {
        throw new RuntimeException('Simulated cache read outage');
    }

    public function put($key, $value, $seconds): bool
    {
        throw new RuntimeException('Simulated cache write outage');
    }

    public function forever($key, $value): bool
    {
        throw new RuntimeException('Simulated cache forever outage');
    }

    public function forget($key): bool
    {
        throw new RuntimeException('Simulated cache forget outage');
    }
}
