<?php

namespace livehand\seo\subjects;

/**
 * Remembers lookups that many pages share while documents are resolved:
 * a default image (and its transform URL), the page at a parent address,
 * the entry a link leads to.
 * A rebuild resolves thousands of pages with the same few of these.
 *
 * Lives as long as the resolvers (see Documents::forgetResolvers(), which
 * every job calls first), so a long-running queue worker never serves
 * what it looked up for an earlier job.
 */
final class Lookups
{
    /** @var array<string, mixed> */
    private array $values = [];

    /**
     * The value stored under $key, else what $build returns (null included).
     *
     * @template T
     * @param callable(): T $build
     * @return T
     */
    public function remember(string $key, callable $build): mixed
    {
        if (!array_key_exists($key, $this->values)) {
            $this->values[$key] = $build();
        }

        return $this->values[$key];
    }

    public function forget(): void
    {
        $this->values = [];
    }
}
