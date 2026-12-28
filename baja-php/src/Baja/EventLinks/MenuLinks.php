<?php
declare(strict_types=1);

namespace Baja\EventLinks;

/**
 * The links somebody wrote in an event's menu (evento.menu), for
 * scripts/importar-links-dos-menus.php. No database.
 *
 * A link is there as {"Almanaque": "https://..."}, or inside a group. The
 * links to our own pages (the queues, the clock) stay out: the event page has
 * those by itself.
 */
final class MenuLinks
{
    /** @return array{links: list<Link>, skipped: list<array{name: string, address: string, why: string}>} */
    public static function in(mixed $menu): array
    {
        $links = $skipped = [];
        foreach (self::pairs($menu) as [$name, $address]) {
            // Names in the menu are HTML: "Regras &amp; prazos".
            $name = trim(html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $address = trim($address);
            $isOurs = str_ends_with(strtolower((string) (parse_url($address, PHP_URL_PATH) ?: '')), '.php');
            $why = $isOurs ? 'página do próprio site' : Link::problemOfName($name) ?? Link::problemOfAddress($address);
            if ($why === null) {
                $links[] = new Link(mb_strtolower($name) === 'almanaque' ? Section::Almanac : Section::Other, $name, $address);
            } else {
                $skipped[] = ['name' => $name, 'address' => $address, 'why' => $why];
            }
        }
        return ['links' => $links, 'skipped' => $skipped];
    }

    /** @return list<array{0: string, 1: string}> every name and address in the menu */
    private static function pairs(mixed $menu): array
    {
        $pairs = [];
        foreach (is_array($menu) || is_object($menu) ? $menu : [] as $name => $value) {
            if (is_string($value) && preg_match('~^\s*(?:[a-z][a-z0-9+.-]*:|//)|\.php~i', $value) === 1) {
                $pairs[] = [is_string($name) ? $name : '', $value];
            } elseif (is_array($value) || is_object($value)) {
                array_push($pairs, ...self::pairs($value));
            }
        }
        return $pairs;
    }
}
