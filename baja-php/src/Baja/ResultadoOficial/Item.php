<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Api\Resultados\Endpoint;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * One thing of an event's official result: a table, a bracket, an awards list
 * or a race. Its text is the official result, and is never rewritten.
 */
final class Item
{
    /**
     * The format new texts are written in. Saved texts keep theirs, and Reader
     * reads every one there ever was: to change what a text says, add a format
     * here and a way to read it there. Never change or remove an old one.
     */
    public const FORMAT = 1;

    private const LONGEST_NAME = 120;

    public readonly string $name;

    public function __construct(
        public readonly ItemKind $kind,
        public readonly string $id,
        string $name,
        public readonly int $format,
        /** JSON, exactly as saved. */
        public readonly string $text,
    ) {
        if ($id === '' || strlen($id) > 8) {
            throw new InvalidArgumentException('Not an id: ' . $id);
        }
        $this->name = mb_substr($name, 0, self::LONGEST_NAME);
    }

    /** @param array<string, mixed> $body */
    public static function of(ItemKind $kind, string $id, string $name, array $body): self
    {
        return new self($kind, $id, $name, self::FORMAT, Endpoint::encode($body));
    }

    public function key(): string
    {
        return $this->kind->value . '/' . $this->id;
    }

    public function sha256(): string
    {
        return hash('sha256', $this->text);
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        try {
            return json_decode($this->text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('The saved text of ' . $this->key() . ' (' . $this->name . ') does not open: ' . $error->getMessage(), 0, $error);
        }
    }
}
