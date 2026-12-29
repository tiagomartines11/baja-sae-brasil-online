<?php
declare(strict_types=1);

namespace Baja\Api\Resultados;

use Baja\Equipes\PublicTeams;
use Baja\Programa\SitePrograma;

/**
 * GET resultados/equipespermanentes.php
 *
 * The teams that come back year after year, of the site's program: all of
 * them in one answer, which the app searches and filters by itself. So there
 * is one address to keep at Cloudflare. PublicTeams has the rules.
 */
final class EquipesPermanentesEndpoint
{
    public const PARAMS = [];

    /** @param array<string, string> $params */
    public static function handle(array $params): Response
    {
        return new Response(['teams' => (new PublicTeams(SitePrograma::doPedido()))->all()], CachePolicy::TEAMS_SECONDS);
    }
}
