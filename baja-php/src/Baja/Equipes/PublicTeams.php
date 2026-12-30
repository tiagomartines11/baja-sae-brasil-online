<?php
declare(strict_types=1);

namespace Baja\Equipes;

use Baja\Api\Resultados\EventosEndpoint;
use Baja\Model\Evento;
use Baja\Programa\SitePrograma;

/**
 * The permanent teams as the public sees them (docs/equipes.md, "The public
 * pages"). Only reads. See Kind for the words.
 *
 *   - Of one site: its own program's teams, by the address asked (SitePrograma).
 *   - Only what the public already knows: the events are those of the site's
 *     list (EventosEndpoint::listed()).
 *   - A car marked as absent was not there, so it isn't counted or shown.
 *   - A team has a page once it has a car in one of those events. So a team
 *     registered for an event that is still hidden doesn't give it away.
 *
 * No placings: they will come with the official results (BAJAAPP-160).
 */
final class PublicTeams
{
    /** @var array<string, Evento> by id, the latest first */
    private array $events = [];

    public function __construct(private readonly SitePrograma $site)
    {
        // In a year, the national event comes before the regional ones. Old events have no dates.
        $events = $site->eventos()->orderByAno('desc')->orderByDataInicio('desc')->orderByTipo('desc')->orderByEventoId('desc')->find()->getData();
        foreach (EventosEndpoint::listed($events) as $event) {
            $this->events[$event->getEventoId()] = $event;
        }
    }

    /** @return list<array<string, mixed>> every team with a page, by name */
    public function all(): array
    {
        $years = $this->yearsByTeam();
        $teams = [];
        foreach ($this->teams('t.programa_id = ?', [$this->site->id()]) as $row) {
            $itsYears = $years[(int) $row['equipe_permanente_id']] ?? [];
            if ($itsYears !== []) {
                $teams[] = self::summary($row) + ['events' => count($itsYears), 'last_year' => max($itsYears)];
            }
        }
        return $teams;
    }

    /** @return ?array{team: array<string, mixed>, events: list<array<string, mixed>>} null when it has no page here */
    public function one(int $id): ?array
    {
        $row = $this->teams('t.programa_id = ? AND t.equipe_permanente_id = ?', [$this->site->id(), $id])[0] ?? null;
        $cars = [];
        foreach ($row === null ? [] : $this->cars('c.equipe_permanente_id = ?', [$id]) as $car) {
            $cars[$car['evento_id']][] = ['number' => (int) $car['equipe_id'], 'name' => $car['equipe']];
        }
        if ($cars === []) {
            return null;
        }
        $events = [];
        foreach (array_intersect_key($this->events, $cars) as $eventId => $event) {
            $events[] = [
                'event' => [
                    'id' => $event->getEventoId(),
                    'title' => $event->getTitulo(),
                    'year' => $event->getAno(),
                    'type' => $event->getTipo(),
                    'location' => $event->getLocal(),
                    'dates' => $event->getData(),
                ],
                'cars' => $cars[$eventId],
            ];
        }
        $fields = Records::fromRow(Kind::TEAM, $row);
        $links = array_filter(['site' => $fields['site']] + $fields['social'], static fn(?string $address): bool => $address !== null);
        return [
            'team' => self::summary($row) + [
                'founded' => $fields['founded'],
                'text' => $fields['text'],
                'links' => array_map(static fn(string $kind, string $address): array => ['kind' => $kind, 'address' => $address], array_keys($links), $links),
            ],
            'events' => $events,
        ];
    }

    /** @return array<int, int> car number => its team, for the cars of an event whose team has a page here */
    public function linksOf(string $eventId): array
    {
        $rows = Records::rows(
            'SELECT c.equipe_id, c.equipe_permanente_id FROM equipe c JOIN equipe_permanente t ON t.equipe_permanente_id = c.equipe_permanente_id
             WHERE c.evento_id = ? AND t.programa_id = ?',
            [$eventId, $this->site->id()]
        );
        // Most events, until somebody links their cars, stop here.
        $withPage = $rows === [] ? [] : $this->yearsByTeam();
        $links = [];
        foreach ($rows as $row) {
            if (isset($withPage[(int) $row['equipe_permanente_id']])) {
                $links[(int) $row['equipe_id']] = (int) $row['equipe_permanente_id'];
            }
        }
        return $links;
    }

    /** @return array<int, array<string, int>> team => event => year */
    private function yearsByTeam(): array
    {
        $years = [];
        foreach ($this->cars('c.equipe_permanente_id IS NOT NULL', []) as $car) {
            $years[(int) $car['equipe_permanente_id']][$car['evento_id']] = (int) $this->events[$car['evento_id']]->getAno();
        }
        return $years;
    }

    /** @return list<array<string, mixed>> the cars that were in the public events, by number */
    private function cars(string $where, array $values): array
    {
        if ($this->events === []) {
            return [];
        }
        $places = implode(', ', array_fill(0, count($this->events), '?'));
        return Records::rows(
            "SELECT c.evento_id, c.equipe_id, c.equipe, c.equipe_permanente_id FROM equipe c
             WHERE $where AND c.presente = 1 AND c.evento_id IN ($places) ORDER BY c.equipe_id",
            [...$values, ...array_map(strval(...), array_keys($this->events))]
        );
    }

    /** @return list<array<string, mixed>> each with its campus and school */
    private function teams(string $where, array $values): array
    {
        return Records::rows(
            "SELECT t.*, c.nome AS campus, c.cidade, c.estado, c.pais, i.nome AS school, i.nome_curto AS school_short, i.sigla,
                    (SELECT COUNT(*) FROM campus other WHERE other.instituicao_id = i.instituicao_id) AS campuses
             FROM equipe_permanente t JOIN campus c ON c.campus_id = t.campus_id JOIN instituicao i ON i.instituicao_id = c.instituicao_id
             WHERE $where ORDER BY t.nome, t.equipe_permanente_id",
            $values
        );
    }

    /** @return array<string, mixed> what both answers say of a team */
    private static function summary(array $row): array
    {
        return [
            'id' => (int) $row['equipe_permanente_id'],
            'name' => $row['nome'],
            'short_name' => $row['nome_curto'],
            'active' => (bool) $row['ativo'],
            'school' => $row['school'],
            'school_short' => $row['school_short'],
            'school_initials' => $row['sigla'],
            // Said only when there is more than one to tell apart.
            'campus' => (int) $row['campuses'] > 1 ? $row['campus'] : null,
            'city' => $row['cidade'],
            'state' => $row['estado'],
            'country' => $row['pais'],
        ];
    }
}
