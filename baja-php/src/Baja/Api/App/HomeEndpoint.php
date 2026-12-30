<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Api\Resultados\Query;
use Baja\Juiz\Inicio;
use Baja\Model\Evento;
use Baja\Model\User;
use Baja\Programa\ProgramaResolver;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Url;

/**
 * GET /api/app/home?evt=26BR: the app's Início, for whoever is logged in.
 *
 * The same links juiz/index.php shows (Baja\Juiz\Inicio), as full addresses
 * of the judge area, plus the events to choose from. Without ?evt=, the
 * event under way or the newest one. Somebody with no roles, as most
 * volunteers, gets empty lists: that is not an error.
 */
final class HomeEndpoint
{
    private const SECTIONS = [Inicio::TRABALHO => 'work', Inicio::GESTAO => 'manage'];

    public static function endpoint(): Endpoint
    {
        return new Endpoint(
            method: 'GET',
            path: '/api/app/home',
            access: Access::forumAccount(),
            handler: self::answer(...),
            query: ['evt' => [Query::EVENTO, false]],
        );
    }

    /** @return array<string, mixed> */
    public static function answer(Request $request): array
    {
        $user = $request->caller()->user;
        $asked = $request->query['evt'] ?? null;

        $eventos = $user === null ? [] : Inicio::eventos($user);
        if ($asked === null) {
            $evento = Inicio::eventoPadrao($eventos);
        } else {
            // One that does not exist is not in the list either: same answer.
            $evento = array_values(array_filter($eventos, static fn(Evento $e): bool => $e->getEventoId() === $asked))[0]
                ?? throw ApiError::forbidden();
        }

        $items = [];
        if ($user !== null && $evento !== null) {
            $eventoId = (string) $evento->getEventoId();
            foreach (Inicio::itens($user, $eventoId) as $item) {
                $items[] = [
                    'section' => self::SECTIONS[$item['grupo']],
                    'label' => $item['nome'],
                    'url' => Url::subdomain('juiz', "/$eventoId/{$item['pagina']}"),
                    // The app's own screen for the same work, when it has one.
                    'scores_prova' => $item['notas'] ?? null,
                    'counts_laps' => str_starts_with($item['pagina'], 'contagem.php'),
                ];
            }
        }

        return [
            'event' => $evento === null ? null : self::event($evento),
            'events' => array_map(self::event(...), $eventos),
            'items' => $items,
            // Whether /configurar has something for this person in this event.
            'can_configure' => $evento !== null && ConfigEndpoints::mayConfigure($user, (string) $evento->getEventoId()),
            // The same for /notificacoes/enviar and /notificacoes/enviadas.
            'can_notify' => $evento !== null && Authorization::can($user, Permission::NOTIFICACAO_SEND, ScopeNode::evento((string) $evento->getEventoId())),
            // The same for /gestao/carros.
            'can_manage_cars' => $evento !== null && EventCarEndpoints::mayManage($user, (string) $evento->getEventoId()),
            'teams_program' => $evento === null ? null : self::teamsProgram($user, (string) $evento->getProgramaId()),
        ];
    }

    /** @return ?string the program whose permanent teams this person manages (/gestao/equipes), when the event is of it */
    private static function teamsProgram(?User $user, string $eventProgram): ?string
    {
        $top = ProgramaResolver::forApp()->tree()->topOf($eventProgram);
        return Authorization::can($user, Permission::EQUIPE_PERMANENTE_MANAGE, ScopeNode::programa($top)) ? $top : null;
    }

    /** @return list<array<string, mixed>> the events this person has a role in, newest first */
    public static function events(User $user): array
    {
        return array_map(self::event(...), Inicio::eventos($user));
    }

    /** @return array<string, mixed> named as in the results API */
    private static function event(Evento $evento): array
    {
        return [
            'id' => (string) $evento->getEventoId(),
            'title' => (string) $evento->getTitulo(),
            'year' => (int) $evento->getAno(),
            'test' => $evento->isTeste(),
        ];
    }
}
