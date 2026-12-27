<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use LiveHand\Seo\Background\IndexNow;

/** One page of one site compared with its stored row, and what that means for the database, caches and search engines. */
final readonly class PageWrite
{
    private function __construct(
        public int $elementId,
        public int $siteId,
        public ?object $old,
        private ?Rendered $page,
        private ?array $row,
        public array $findings,
        public array $dependencies,
    ) {}

    public static function of(Rendered $page, ?object $old, string $policy): self
    {
        $entry = $page->page->entry;
        [$row, $findings, $dependencies] = $page->rows($policy);
        return new self((int)$entry->id, (int)$entry->siteId, $old, $page, $row, $findings, $dependencies);
    }

    /** The entry isn't live on this site any more. */
    public static function removal(object $old): self
    {
        return new self((int)$old->elementId, (int)$old->siteId, $old, null, null, [], []);
    }

    public function isRemoval(): bool
    {
        return $this->row === null;
    }

    /** Whether visitors get something else than before. */
    public function changesServed(): bool
    {
        return $this->row === null || $this->old?->served !== $this->row['served'];
    }

    public function changesRest(): bool
    {
        return $this->row === null || $this->old?->rest !== $this->row['rest'];
    }

    public function isUnchanged(): bool
    {
        return !$this->changesServed() && !$this->changesRest() && $this->old->source === $this->row['source'];
    }

    /** Only the columns which differ. The new token tells slower processes that their page is out of date. */
    public function columns(): array
    {
        $columns = ['source' => $this->row['source'], 'token' => random_int(1, PHP_INT_MAX)];
        if ($this->changesServed()) {
            $columns += ['served' => $this->row['served']] + $this->page->packedTags();
        }
        if ($this->changesRest()) {
            $columns += $this->row + $this->page->packedText();
        }
        return $columns;
    }

    /** An address search engines should forget. */
    public function removedUrl(): ?string
    {
        return $this->old?->listed && (!$this->row || !$this->row['listed'] || $this->row['url'] !== $this->old->url) ? $this->old->url : null;
    }

    /**
     * An address search engines should read again: a page which is new, moved or
     * has other content. Not an old one which was only stored or listed again.
     */
    public function changedUrl(): ?string
    {
        if (!$this->row || !$this->row['listed']) {
            return null;
        }
        $isKnown = $this->old?->listed && $this->old->url === $this->row['url'];
        if ($isKnown && $this->old->contentHash === $this->row['contentHash']) {
            return null;
        }
        $changed = (int)$this->page->page->lastModified()?->getTimestamp();
        $posted = $isKnown ? 0 : (int)$this->page->page->entry->postDate?->getTimestamp();
        return $changed >= time() - IndexNow::RECENT_SECONDS || $posted >= time() - IndexNow::PING_WINDOW_SECONDS
            ? $this->row['url'] : null;
    }
}
