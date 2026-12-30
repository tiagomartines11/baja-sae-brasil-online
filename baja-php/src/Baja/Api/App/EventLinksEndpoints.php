<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\EventLinks\Link;
use Baja\EventLinks\LinkList;
use Baja\EventLinks\LinkStore;
use Baja\EventLinks\Section;
use Baja\Model\EventoQuery;
use Baja\Rbac\Permission\Permission;

/**
 * /api/app/event/links: the links of an event's page (docs/evento.md).
 *
 *   GET  event/links           all of them, the hidden ones too
 *   POST event/links           stores the whole list
 *   GET  event/links/history   one line of the history, before and after
 *
 * A save that is refused is a normal answer (200, "result"), as in
 * ConfigEndpoints. The rules are in Baja\EventLinks.
 */
final class EventLinksEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $access = Access::permission(Permission::EVENTO_MANAGE);
        return [
            new Endpoint('GET', '/api/app/event/links', $access, static fn(Request $request): array => self::page($request->query['evt']), Place::evento()),
            new Endpoint('POST', '/api/app/event/links', $access, self::save(...), Place::evento()),
            new Endpoint('GET', '/api/app/event/links/history', $access, self::line(...), Place::evento(), ['line' => ['/^\d{1,9}$/', true]]),
        ];
    }

    /** @return array<string, mixed> schema EventLinksPage */
    private static function page(string $eventId): array
    {
        $stored = LinkStore::read($eventId);
        $event = EventoQuery::create()->findPk($eventId);
        return $stored->toArray() + [
            'version' => $stored->version,
            'event' => ['id' => $eventId, 'title' => (string) $event->getTitulo(), 'test' => $event->isTeste()],
            'history' => array_map(
                static fn(array $line): array => array_intersect_key($line, ['id' => 0, 'action' => 0, 'username' => 0, 'at' => 0, 'origin' => 0]),
                LinkStore::history($eventId)
            ),
        ];
    }

    /** @return array<string, mixed> schema EventLinksAnswer */
    private static function save(Request $request): array
    {
        $eventId = $request->query['evt'];
        [$links, $problems] = self::typed($request->body);
        if ($problems !== []) {
            return self::answer('refused', $problems);
        }
        [$result, $stored] = LinkStore::save($eventId, new LinkList($links), $request->body['version'], (string) $request->caller()->user->getUsername());
        if ($result === LinkStore::CONFLICT) {
            $who = LinkStore::whoSavedLast($eventId);
            return self::answer($result, conflict: ['by' => $who['by'] ?? null, 'at' => $who['at'] ?? null, 'stored' => $stored->toArray() + ['version' => $stored->version]]);
        }
        return self::answer($result, page: self::page($eventId));
    }

    /** @return array<string, mixed> schema EventLinksAnswer */
    private static function answer(string $result, array $problems = [], ?array $conflict = null, ?array $page = null): array
    {
        return ['result' => $result, 'problems' => $problems, 'conflict' => $conflict, 'page' => $page];
    }

    /** @return array<string, mixed> schema EventLinksLine */
    private static function line(Request $request): array
    {
        return LinkStore::change($request->query['evt'], (int) $request->query['line']) ?? throw ApiError::notFound('Esta linha do histórico não existe.');
    }

    /**
     * A wrong shape is a mistake of the app and an error (422). A wrong name or
     * address is the person's, and said beside the link it is in.
     *
     * @param array<string, mixed> $body
     * @return array{0: list<Link>, 1: list<array{link: int, field: string, message: string}>}
     */
    private static function typed(array $body): array
    {
        $wrong = array_diff_key($body, ['links' => 0, 'version' => 0]);
        $sent = $body['links'] ?? null;
        if (!is_string($body['version'] ?? null) || preg_match('/^[0-9a-f]{16}$/D', $body['version']) !== 1) {
            $wrong['version'] = 0;
        }
        $links = $problems = [];
        if (!is_array($sent) || !array_is_list($sent)) {
            $wrong['links'] = 0;
            $sent = [];
        }
        if (count($sent) > LinkList::MOST_LINKS) {
            throw ApiError::invalidFields(['links' => 'Um evento pode ter até ' . LinkList::MOST_LINKS . ' links.']);
        }
        foreach ($sent as $place => $link) {
            $section = is_array($link) ? Section::fromWord($link['section'] ?? null) : null;
            if ($section === null || count($link) !== 4 || !is_bool($link['visible'] ?? null)
                || !self::isText($link['name'] ?? null) || !self::isText($link['address'] ?? null)) {
                $wrong['links'] = 0;
                continue;
            }
            $typed = new Link($section, trim($link['name']), trim($link['address']), $link['visible']);
            $links[] = $typed;
            foreach (['name' => Link::problemOfName($typed->name), 'address' => Link::problemOfAddress($typed->address)] as $field => $message) {
                if ($message !== null) {
                    $problems[] = ['link' => $place, 'field' => $field, 'message' => $message];
                }
            }
        }
        if ($wrong !== []) {
            throw ApiError::invalidFields(array_map(static fn(): string => 'Valor inválido.', $wrong));
        }
        return [$links, $problems];
    }

    private static function isText(mixed $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8');
    }
}
