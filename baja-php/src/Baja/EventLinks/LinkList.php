<?php
declare(strict_types=1);

namespace Baja\EventLinks;

/** All the links of an event, in the page's order. */
final class LinkList
{
    /** Far more than an event has. Stops a mistake, not an organiser. */
    public const MOST_LINKS = 100;

    /** @var list<Link> */
    public readonly array $links;

    /**
     * A short mark of everything here. A save says which one it was opened
     * with, so nobody erases what somebody else has just saved.
     */
    public readonly string $version;

    /**
     * @param list<Link> $links those of a section in their order; the sections may be mixed
     * @param ?string $copiedFrom the event they were copied from, until somebody
     *        checks them. The public does not see them before that.
     */
    public function __construct(array $links, public readonly ?string $copiedFrom = null)
    {
        // Keeps the order inside each section.
        usort($links, static fn(Link $a, Link $b): int => $a->section->place() <=> $b->section->place());
        $this->links = $links;
        $this->version = substr(hash('sha256', $this->json()), 0, 16);
    }

    public function hasTheSameLinksAs(self $other): bool
    {
        return $this->links == $other->links;
    }

    /**
     * What the public sees: not the hidden ones, nor any that nobody has
     * checked yet. The only way out to the public.
     *
     * @return list<array{section: string, name: string, address: string}>
     */
    public function publicly(): array
    {
        if ($this->copiedFrom !== null) {
            return [];
        }
        $shown = [];
        foreach ($this->links as $link) {
            if ($link->visible) {
                $shown[] = ['section' => $link->section->word(), 'name' => $link->name, 'address' => $link->address];
            }
        }
        return $shown;
    }

    /** @return array{links: list<array<string, mixed>>, copied_from: ?string} */
    public function toArray(): array
    {
        return ['links' => array_map(static fn(Link $link): array => $link->toArray(), $this->links), 'copied_from' => $this->copiedFrom];
    }

    /** For the history. */
    public function json(): string
    {
        return json_encode($this->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
