<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

/** One version of an event's official result: a row of resultado_oficial with its items. */
final class Version
{
    /**
     * @param list<string> $warnings what the person was told and accepted
     * @param array<string, Item> $items by Item::key()
     */
    public function __construct(
        public readonly string $eventId,
        public readonly int $number,
        public readonly VersionKind $kind,
        public readonly string $user,
        public readonly ?string $reason,
        public readonly string $origin,
        public readonly int $savedAtMs,
        public readonly ?string $codeVersion,
        public readonly ?string $formulaEngine,
        public readonly array $warnings,
        public readonly array $items,
        /** As saved. signatureAfter() says what it should be. */
        public readonly string $signature = '',
    ) {
    }

    /**
     * A fingerprint of all of this and of the version before, so that neither
     * can be changed, nor an old one taken away, without it showing. (Whoever
     * may write to the database could work all of them out again: the archives
     * outside the server are for that.)
     *
     * @param ?string $before the signature of the version before; null for the first one
     */
    public function signatureAfter(?string $before): string
    {
        $items = [];
        foreach ($this->items as $item) {
            $items[$item->key()] = [$item->kind->value, $item->id, $item->name, $item->format, $item->sha256()];
        }
        ksort($items, SORT_STRING);
        return hash('sha256', json_encode([
            $before, $this->eventId, $this->number, $this->kind->value, $this->user, $this->reason, $this->origin, $this->savedAtMs,
            $this->codeVersion, $this->formulaEngine, $this->warnings, array_values($items),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
