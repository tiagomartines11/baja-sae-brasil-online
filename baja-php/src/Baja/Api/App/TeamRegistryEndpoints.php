<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Api\Resultados\Query;
use Baja\Equipes\CarLinks;
use Baja\Equipes\History;
use Baja\Equipes\Kind;
use Baja\Equipes\Lists;
use Baja\Equipes\Manager;
use Baja\Equipes\Records;
use Baja\Equipes\Refused;
use Baja\Equipes\Schools;
use Baja\Equipes\Teams;
use Baja\Equipes\TopProgram;
use Baja\Model\ProgramaQuery;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;

/**
 * The registry of schools and permanent teams (docs/equipes.md), for who
 * manages the teams of a program. Every address has ?prog=, a program at the
 * top: BAJA, never BAJA_SU.
 *
 *   GET    teams            the program's teams, and every school
 *   GET    teams/unlinked   the program's cars without a team
 *   GET    team             one team, its cars and its history
 *   POST, PUT, DELETE  team, school, campus
 *   POST   team/car         links a car, moves it or takes the link away
 *
 * The rules are in Baja\Equipes. A refusal or a conflict is a normal answer
 * (200, "outcome"); a wrong field is 422.
 */
final class TeamRegistryEndpoints
{
    private const ID = '/^[1-9][0-9]{0,8}$/';

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = []): Endpoint
            => new Endpoint($method, "/api/app/$path", Access::permission(Permission::EQUIPE_PERMANENTE_MANAGE), $handler, Place::programa(), $query);
        $one = ['id' => [self::ID, true]];
        return [
            $endpoint('GET', 'teams', self::list(...)),
            $endpoint('GET', 'teams/unlinked', static fn(Request $request): array => ['cars' => Lists::unlinkedCars(self::program($request))]),
            $endpoint('GET', 'team', self::team(...), $one),
            $endpoint('POST', 'team', self::createTeam(...)),
            $endpoint('PUT', 'team', self::saveTeam(...), $one),
            $endpoint('DELETE', 'team', self::deleteTeam(...), $one),
            $endpoint('POST', 'team/car', self::linkCar(...)),
            $endpoint('POST', 'school', self::createSchool(...)),
            $endpoint('PUT', 'school', self::saveSchool(...), $one),
            $endpoint('DELETE', 'school', self::deleteSchool(...), $one),
            $endpoint('POST', 'campus', self::createCampus(...), ['school' => [self::ID, true]]),
            $endpoint('PUT', 'campus', self::saveCampus(...), $one),
            $endpoint('DELETE', 'campus', self::deleteCampus(...), $one),
        ];
    }

    /** @return array<string, mixed> schema TeamRegistry */
    private static function list(Request $request): array
    {
        $program = self::program($request);
        return self::common($request, $program) + ['teams' => Lists::teams($program)];
    }

    /** @return array<string, mixed> schema TeamPage */
    private static function team(Request $request): array
    {
        $program = self::program($request);
        $id = (int) $request->query['id'];
        $team = Lists::team($program, $id) ?? throw ApiError::notFound('Esta equipe não existe neste programa.');
        return self::common($request, $program) + ['team' => $team, 'cars' => Lists::carsOf($id), 'history' => History::ofTeam($id)];
    }

    /** @return array<string, mixed> */
    private static function common(Request $request, string $program): array
    {
        return [
            'program' => ['id' => $program, 'name' => (string) ProgramaQuery::create()->findPk($program)->getNome()],
            'schools' => Lists::schools(self::manager($request)),
        ];
    }

    /** @return array<string, mixed> */
    private static function createTeam(Request $request): array
    {
        $program = self::program($request);
        return self::outcome(Kind::TEAM, $request, static fn(Manager $by): int => Teams::create($program, $request->body, $by));
    }

    /** @return array<string, mixed> */
    private static function saveTeam(Request $request): array
    {
        $program = self::program($request);
        [$typed, $opened] = self::opened($request);
        return self::outcome(Kind::TEAM, $request, static fn(Manager $by) => Teams::save($program, (int) $request->query['id'], $typed, $opened, $by));
    }

    /** @return array<string, mixed> */
    private static function deleteTeam(Request $request): array
    {
        $program = self::program($request);
        return self::outcome(Kind::TEAM, $request, static fn(Manager $by) => Teams::delete($program, (int) $request->query['id'], $by));
    }

    /** @return array<string, mixed> */
    private static function linkCar(Request $request): array
    {
        $program = self::program($request);
        $body = $request->body;
        $isTeam = static fn(string $name): bool => array_key_exists($name, $body) && ($body[$name] === null || (is_int($body[$name]) && $body[$name] > 0));
        $wrong = array_filter([
            'event' => !is_string($body['event'] ?? null) || preg_match(Query::EVENTO, $body['event']) !== 1,
            'car' => !is_int($body['car'] ?? null),
            'seen' => !$isTeam('seen'),
            'team' => !$isTeam('team'),
        ]);
        if ($wrong !== [] || count($body) !== 4) {
            throw ApiError::invalidFields(array_map(static fn(): string => 'Valor inválido.', $wrong) ?: ['body' => 'Valor inválido.']);
        }
        return self::outcome(Kind::CAR, $request, static fn(Manager $by) => CarLinks::change($program, $body['event'], $body['car'], $body['seen'], $body['team'], $by->username));
    }

    /** @return array<string, mixed> */
    private static function createSchool(Request $request): array
    {
        self::program($request);
        $campus = $request->body['campus'] ?? null;
        if (!is_array($campus)) {
            throw ApiError::invalidFields(['campus' => 'Valor inválido.']);
        }
        return self::outcome(Kind::SCHOOL, $request, static fn(Manager $by): int => Schools::create(array_diff_key($request->body, ['campus' => 0]), $campus, $by));
    }

    /** @return array<string, mixed> */
    private static function saveSchool(Request $request): array
    {
        self::program($request);
        [$typed, $opened] = self::opened($request);
        return self::outcome(Kind::SCHOOL, $request, static fn(Manager $by) => Schools::save((int) $request->query['id'], $typed, $opened, $by));
    }

    /** @return array<string, mixed> */
    private static function deleteSchool(Request $request): array
    {
        self::program($request);
        return self::outcome(Kind::SCHOOL, $request, static fn(Manager $by) => Schools::delete((int) $request->query['id'], $by));
    }

    /** @return array<string, mixed> */
    private static function createCampus(Request $request): array
    {
        self::program($request);
        return self::outcome(Kind::CAMPUS, $request, static fn(Manager $by): int => Schools::addCampus((int) $request->query['school'], $request->body, $by));
    }

    /** @return array<string, mixed> */
    private static function saveCampus(Request $request): array
    {
        self::program($request);
        [$typed, $opened] = self::opened($request);
        return self::outcome(Kind::CAMPUS, $request, static fn(Manager $by) => Schools::saveCampus((int) $request->query['id'], $typed, $opened, $by));
    }

    /** @return array<string, mixed> */
    private static function deleteCampus(Request $request): array
    {
        self::program($request);
        return self::outcome(Kind::CAMPUS, $request, static fn(Manager $by) => Schools::deleteCampus((int) $request->query['id'], $by));
    }

    /** The program of the address. The permission was checked on it already; a region has no teams of its own. */
    private static function program(Request $request): string
    {
        $program = $request->query['prog'];
        $top = TopProgram::tree()->topOf($program);
        return $top === $program ? $program : throw ApiError::notFound("As equipes permanentes ficam no programa $top.");
    }

    /** Whoever is asking, and whether they manage the teams of a program: not only of the one in the address. */
    private static function manager(Request $request): Manager
    {
        $user = $request->caller()->user;
        return new Manager(
            (string) $user->getUsername(),
            static fn(string $program): bool => Authorization::can($user, Permission::EQUIPE_PERMANENTE_MANAGE, ScopeNode::programa($program))
        );
    }

    /** @return array{0: array<string, mixed>, 1: string} the fields sent, and the version of the record on the person's screen */
    private static function opened(Request $request): array
    {
        $version = $request->body['version'] ?? null;
        if (!is_string($version) || preg_match('/^[0-9a-f]{16}$/D', $version) !== 1) {
            throw ApiError::invalidFields(['version' => 'Valor inválido.']);
        }
        return [array_diff_key($request->body, ['version' => 0]), $version];
    }

    /**
     * @param callable(Manager): (int|string|null) $change the id of what it created, or the new version of what it saved
     * @return array<string, mixed> schema TeamRegistryOutcome
     */
    private static function outcome(Kind $kind, Request $request, callable $change): array
    {
        try {
            $result = $change(self::manager($request));
            return self::answer('done', id: is_int($result) ? $result : null, version: is_string($result) ? $result : null);
        } catch (Refused $refused) {
            return match ($refused->reason) {
                Refused::INVALID => throw ApiError::invalidFields($refused->fields),
                Refused::NOT_FOUND => throw ApiError::notFound($refused->getMessage()),
                Refused::NOT_ALLOWED => throw new ApiError(403, ApiError::FORBIDDEN, $refused->getMessage()),
                Refused::RULE => self::answer('refused', message: $refused->getMessage()),
                Refused::CONFLICT => self::answer('conflict', message: $refused->getMessage(), conflict: $refused->stored === null ? null : [
                    // Sent back with the next save, which then goes over it on purpose.
                    'version' => Records::version($refused->stored),
                    'differences' => array_map(
                        static fn(array $change): array => ['field' => $change['field'], 'stored' => $change['before']],
                        History::changes($kind, $refused->stored, array_merge($refused->stored, array_intersect_key($request->body, $refused->stored)))
                    ),
                ]),
            };
        }
    }

    /** @return array<string, mixed> schema TeamRegistryOutcome */
    private static function answer(string $outcome, ?int $id = null, ?string $version = null, ?string $message = null, ?array $conflict = null): array
    {
        return ['outcome' => $outcome, 'id' => $id, 'version' => $version, 'message' => $message, 'conflict' => $conflict];
    }
}
