<?php
declare(strict_types=1);

namespace Baja\Push;

use Baja\Url;

/** What a notification opens when it is tapped: always a page of ours. */
final class Link
{
    /**
     * @param string $link a path of the app ("/resultados?evt=26BR") or a full address of one of our sites
     * @return ?string the full address, or null when it is not ours
     */
    public static function ours(string $link): ?string
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $link) === 1 || strlen($link) > 500) {
            return null;  // browsers read "\" as "/"
        }
        if (str_starts_with($link, '/') && !str_starts_with($link, '//')) {
            $link = Url::subdomain('app', $link);
        }
        $ours = '~^' . Url::scheme() . '://(?:[a-z0-9-]+\.)*' . preg_quote(Url::domain(), '~') . '(?:[/?#]|$)~D';
        return strlen($link) <= 500 && preg_match($ours, $link) === 1 ? $link : null;
    }
}
