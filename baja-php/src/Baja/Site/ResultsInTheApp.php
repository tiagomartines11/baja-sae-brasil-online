<?php
declare(strict_types=1);

namespace Baja\Site;

use Baja\Results\EventStatus;
use Baja\Results\ResultsConfig;
use Baja\Results\ViewerContext;
use Baja\Url;

/**
 * The results pages are in the app: app.<domain>/resultados. This builds
 * their addresses, and says who still gets an old page instead
 * (docs/results-address.md).
 *
 * nginx sends the public there by itself, with the same rule as address()
 * (baja-infra/nginx/templates/baja-app-resultados.conf.template). Only a
 * browser with the judges' staff cookie gets as far as PHP.
 */
final class ResultsInTheApp
{
    /**
     * The app's address for an event, or for one of its resultados.
     *
     * Both may come from the visitor, so what does not have the shape of a
     * code is dropped. A resultado's code starts with its event's, which wins
     * over $eventoId. With neither, it is the results' front page.
     */
    public static function address(?string $eventoId, ?string $resultadoId = null): string
    {
        $query = [];
        if (preg_match('/^([0-9]{2}[A-Z0-9]{2})_[A-Z0-9]{1,3}$/D', (string) $resultadoId, $code) === 1) {
            $query = ['evt' => $code[1], 'r' => $resultadoId];
        } elseif (preg_match('/^[0-9]{2}[A-Z0-9]{2}$/D', (string) $eventoId) === 1) {
            $query = ['evt' => $eventoId];
        }
        return Url::subdomain('app', '/resultados' . ($query === [] ? '' : '?' . http_build_query($query)));
    }

    /** The page with every result of one team. */
    public static function teamAddress(string $eventoId, int $carNumber): string
    {
        return Url::subdomain('app', '/resultados?' . http_build_query(['evt' => $eventoId, 'equipe' => $carNumber]));
    }

    /**
     * Whether this person sees more on the old page than in the app: the
     * event is hiding something in this resultado, and not from them. The
     * app shows everybody the public's view.
     *
     * @param ?string $username the name of their `user` row (ViewerContext::authorized)
     * @param bool $developer bootstrap.php's $_DEV_MODE
     */
    public static function oldPageShowsMore(EventStatus $event, ResultsConfig $config, ?string $username, bool $developer): bool
    {
        return $config->hasSpoilerColumns()
            && ViewerContext::publicView($event)->hidesSpoilers([])
            && !ViewerContext::authorized($event, $username, $developer)->hidesSpoilers($config->authorizedUsers);
    }

    /**
     * Sends the browser to an address and ends the request. For the session
     * path only: the answer depends on who asks, so nobody may keep it.
     */
    public static function redirect(string $address): never
    {
        CachePolicy::sendPrivate();
        header('Location: ' . $address, true, 302);
        exit;
    }
}
