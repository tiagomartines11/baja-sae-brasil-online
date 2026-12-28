<?php
declare(strict_types=1);

namespace Baja\EventLinks;

/** Where a link is on the event page. The order here is the page's. */
enum Section: string
{
    case Regulation = 'regulamento';
    case Bulletins = 'informativos';
    case Almanac = 'almanaque';
    case Maps = 'mapas';
    case Other = 'outros';

    /** As the APIs write it. */
    public function word(): string
    {
        return strtolower($this->name);
    }

    public static function fromWord(mixed $word): ?self
    {
        foreach (self::cases() as $section) {
            if ($section->word() === $word) {
                return $section;
            }
        }
        return null;
    }

    public function place(): int
    {
        return (int) array_search($this, self::cases(), true);
    }
}
