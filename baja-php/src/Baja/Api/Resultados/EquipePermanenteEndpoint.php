<?php
declare(strict_types=1);

namespace Baja\Api\Resultados;

use Baja\Equipes\PublicTeams;
use Baja\Programa\SitePrograma;

/**
 * GET resultados/equipepermanente.php?id=12
 *
 * One permanent team, with every public event it was in, the latest first,
 * and the cars it brought to each. PublicTeams has the rules.
 *
 * Another program's team is a 404, also at Baja's address: a team is only on
 * its own program's site.
 */
final class EquipePermanenteEndpoint
{
    public const PARAMS = [
        'id' => [Query::EQUIPE_PERMANENTE, true],
    ];

    /** @param array<string, string> $params */
    public static function handle(array $params): Response
    {
        $answer = (new PublicTeams(SitePrograma::doPedido()))->one((int) $params['id']);
        return new Response($answer ?? throw ApiError::notFound('Equipe não encontrada.'), CachePolicy::TEAMS_SECONDS);
    }
}
