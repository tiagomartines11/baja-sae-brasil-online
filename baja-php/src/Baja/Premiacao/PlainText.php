<?php
declare(strict_types=1);

namespace Baja\Premiacao;

/**
 * A cell of the awards that is text, not HTML: a team's name, school or state,
 * which come from outside the admin team. Renderer escapes it. The other cells
 * are what the resultado's formulas gave, which is meant to hold HTML.
 *
 * In JSON it is the text itself, as if it had never been wrapped.
 */
final class PlainText implements \JsonSerializable, \Stringable
{
    public function __construct(private readonly string $text)
    {
    }

    public function __toString(): string
    {
        return $this->text;
    }

    public function jsonSerialize(): string
    {
        return $this->text;
    }
}
