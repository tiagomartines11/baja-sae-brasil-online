<?php
declare(strict_types=1);

namespace Baja\Site;

/**
 * The links of an event's menu (evento.menu): {"Almanaque": "https://..."},
 * or one inside a submenu.
 *
 * A link opens a web page: it starts with http:// or https://, or it is an
 * address of the site itself (mapa.php, /26BR/fila.php). Somebody who saves a
 * menu with anything else is told so, and the site shows no such link.
 */
final class MenuLink
{
    public static function isAllowed(string $address): bool
    {
        // What the browser reads: a menu may hold "&amp;" for "&" (Html::e).
        $address = html_entity_decode($address, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('~^ |[\x00-\x1f\x7f\\\\]~', $address) === 1) {
            return false;
        }
        return preg_match('~^https?://[^/?#]~i', $address) === 1
            // One of ours: names no other site ("//") and no protocol ("mailto:").
            || preg_match('~^(?!//)[^:/?#]*(?:[/?#]|$)~D', $address) === 1;
    }

    /** What goes in the href: the address, or "#", which leads nowhere. */
    public static function href(string $address): string
    {
        return self::isAllowed($address) ? $address : '#';
    }

    /**
     * The names of the menu's links that are not allowed.
     *
     * @param mixed $menu as Evento::getMenu() returns it
     * @return list<string>
     */
    public static function notAllowedIn(mixed $menu): array
    {
        $names = [];
        foreach (is_array($menu) ? $menu : [] as $item) {
            foreach (is_object($item) ? (array) $item : [] as $name => $target) {
                // Inside a submenu a link is what has "php" in it; the rest are resultados.
                $links = is_string($target)
                    ? [$name => $target]
                    : array_filter((array) $target, static fn(mixed $value): bool => is_string($value) && str_contains($value, 'php'));
                foreach ($links as $label => $address) {
                    if (!self::isAllowed($address)) {
                        $names[] = (string) $label;
                    }
                }
            }
        }
        return $names;
    }
}
