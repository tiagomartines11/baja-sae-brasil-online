<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Api\Resultados\Query;
use Baja\Configuracao\AwardUses;
use Baja\Configuracao\Backups;
use Baja\Configuracao\ConfigHistory;
use Baja\Configuracao\ConfigKind;
use Baja\Configuracao\ConfigSaver;
use Baja\Configuracao\ConfigStore;
use Baja\Configuracao\ConfigValidator;
use Baja\Configuracao\Draft;
use Baja\Configuracao\Mark;
use Baja\Configuracao\Problem;
use Baja\Configuracao\ProvaPreview;
use Baja\Configuracao\ResultadoPreview;
use Baja\Configuracao\SaveResult;
use Baja\Configuracao\StoredConfig;
use Baja\Configuracao\WhatChanges;
use Baja\Contagem\Service\LockBusy;
use Baja\Evento\EventLock;
use Baja\Model\EventoQuery;
use Baja\Model\ProvaQuery;
use Baja\Model\ResultadoQuery;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;

/**
 * /api/app/configs and /api/app/config/...: the configs of an event's
 * provas, resultados and menu (docs/configuracao.md).
 *
 *   GET  configs                    the list of what the person may configure
 *   GET  config/{kind}              one config, ready to edit
 *   POST config/{kind}              check, save, and the named backups
 *   GET  config/{kind}/history      one line of its history, before and after
 *   POST config/{kind}/new          check and create a prova or a resultado
 *
 * The rules are in Baja\Configuracao; here is only the translation from JSON
 * and back. A save that is refused is a normal answer (200, "result"), as in
 * SaveScoreEndpoint. After the event ends everything can be read and checked,
 * and nothing changed (409 event_finished). The permissions are those of the
 * old pages.
 */
final class ConfigEndpoints
{
    /** A config bigger than this is a mistake: the longest today has 20 KB. */
    private const MOST_BYTES = 300_000;

    /** What a person may call a new one. Old ones may have other names. */
    private const NEW_ID = '/^[0-9A-Z]{1,3}$/D';

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoints = [new Endpoint('GET', '/api/app/configs', Access::forumAccount(), self::list(...), Place::evento())];
        foreach (ConfigKind::cases() as $kind) {
            $path = '/api/app/config/' . $kind->value;
            $access = Access::permission(self::permission($kind));
            $place = $kind === ConfigKind::Prova ? Place::prova() : Place::evento();
            $query = $kind === ConfigKind::Resultado ? ['r' => [Query::RESULTADO, true]] : [];
            $endpoints[] = new Endpoint('GET', $path, $access, static fn(Request $request): array => self::open($kind, $request), $place, $query);
            $endpoints[] = new Endpoint('POST', $path, $access, static fn(Request $request): array => self::act($kind, $request), $place, $query);
            $endpoints[] = new Endpoint('GET', $path . '/history', $access, static fn(Request $request): array => self::line($kind, $request), $place, $query + ['line' => ['/^\d{1,9}$/', true]]);
            if ($kind !== ConfigKind::Menu) {
                $endpoints[] = new Endpoint('POST', $path . '/new', $access, static fn(Request $request): array => self::create($kind, $request), Place::evento());
            }
        }
        return $endpoints;
    }

    private static function permission(ConfigKind $kind): Permission
    {
        return match ($kind) {
            ConfigKind::Prova => Permission::PROVA_CONFIGURE,
            ConfigKind::Resultado => Permission::RESULTADO_EDIT,
            ConfigKind::Menu => Permission::EVENTO_MANAGE,
        };
    }

    /** Whether the person may open anything at all in the list. For Início. */
    public static function mayConfigure(?\Baja\Model\User $user, string $eventId): bool
    {
        if ($user === null) {
            return false;
        }
        $event = ScopeNode::evento($eventId);
        foreach (ConfigKind::cases() as $kind) {
            if (Authorization::can($user, self::permission($kind), $event)) {
                return true;
            }
        }
        foreach (ProvaQuery::create()->filterByEventoId($eventId)->select('ProvaId')->find() as $provaId) {
            if (Authorization::can($user, Permission::PROVA_CONFIGURE, ScopeNode::prova($eventId, (string) $provaId))) {
                return true;
            }
        }
        return false;
    }

    // --- Reading ------------------------------------------------------------------

    /** @return array<string, mixed> schema ConfigList */
    private static function list(Request $request): array
    {
        $eventId = $request->query['evt'];
        $user = $request->caller()->user;
        $event = ScopeNode::evento($eventId);
        $may = static fn(Permission $permission, ScopeNode $where): bool => $user !== null && Authorization::can($user, $permission, $where);
        $provas = [];
        foreach (ProvaQuery::create()->filterByEventoId($eventId)->orderByNome()->find() as $prova) {
            if ($may(Permission::PROVA_CONFIGURE, ScopeNode::prova($eventId, (string) $prova->getProvaId()))) {
                $provas[] = ['id' => (string) $prova->getProvaId(), 'name' => (string) $prova->getNome()];
            }
        }
        $editsResultados = $may(Permission::RESULTADO_EDIT, $event);
        $editsMenu = $may(Permission::EVENTO_MANAGE, $event);
        $createsProvas = $may(Permission::PROVA_CONFIGURE, $event);
        if ($provas === [] && !$editsResultados && !$editsMenu && !$createsProvas) {
            throw ApiError::forbidden();
        }
        return [
            'event' => self::event($eventId),
            'events' => HomeEndpoint::events($user),
            'provas' => $provas,
            'resultados' => $editsResultados ? self::resultados($eventId) : [],
            'event_provas' => $editsResultados ? self::provas($eventId) : [],
            'may' => ['create_prova' => $createsProvas, 'edit_resultados' => $editsResultados, 'edit_menu' => $editsMenu],
        ];
    }

    /** @return array<string, mixed> schema ConfigPage */
    private static function open(ConfigKind $kind, Request $request): array
    {
        return self::page(self::stored($kind, $request), $request);
    }

    private static function stored(ConfigKind $kind, Request $request): StoredConfig
    {
        // A prova and an event exist: the permission was checked on them.
        return ConfigStore::read($kind, $request->query['evt'], self::id($kind, $request)) ?? throw ApiError::notFound('Este resultado não existe neste evento.');
    }

    private static function id(ConfigKind $kind, Request $request): string
    {
        return match ($kind) {
            ConfigKind::Prova => $request->query['p'],
            ConfigKind::Resultado => $request->query['r'],
            ConfigKind::Menu => '',
        };
    }

    /** @return array<string, mixed> schema ConfigPage */
    private static function page(StoredConfig $stored, Request $request): array
    {
        $config = $stored->config;
        // The database keeps the text in one line. The problems are of the text as it is shown.
        $shown = new Draft($config->kind, $config->eventId, $config->id, $config->name, $config->provas, $config->json->pretty());
        return self::content($stored) + [
            'kind' => $config->kind->value,
            'id' => $config->id,
            'event' => self::event($config->eventId),
            'event_provas' => $config->kind === ConfigKind::Resultado ? self::provas($config->eventId) : [],
            'problems' => self::problems(ConfigValidator::problems($shown, $config)),
            'preview' => self::preview($shown, [], $request),
            'backups' => Backups::read($stored->backups)->all(),
            'history' => ConfigHistory::lines($config->kind, $config->eventId, $config->id),
            'changed_elsewhere' => ConfigHistory::changedElsewhere($stored),
        ];
    }

    /** @return array<string, mixed> schema ConfigContent, with the version */
    private static function content(StoredConfig $stored): array
    {
        return self::draft($stored->config) + ['version' => $stored->version];
    }

    /** @return array<string, mixed> schema ConfigContent */
    private static function draft(Draft $config): array
    {
        return ['name' => $config->name, 'provas' => $config->provas, 'text' => $config->json->pretty()];
    }

    /** @return array<string, mixed> schema ConfigLine */
    private static function line(ConfigKind $kind, Request $request): array
    {
        $versions = ConfigHistory::versions($kind, $request->query['evt'], self::id($kind, $request), (int) $request->query['line'])
            ?? throw ApiError::notFound('Esta linha do histórico não existe.');
        return ['before' => $versions['before'] === null ? null : self::draft($versions['before']), 'after' => self::draft($versions['after'])];
    }

    // --- Changing -----------------------------------------------------------------

    /** @return array<string, mixed> schema ConfigAnswer */
    private static function act(ConfigKind $kind, Request $request): array
    {
        $stored = self::stored($kind, $request);
        $body = self::checked($request->body, ['check', 'save', ...($kind === ConfigKind::Menu ? [] : ['keep_backup', 'remove_backup'])]);
        self::refuseIfEnded($request, $body);
        $draft = self::typed($kind, $request->query['evt'], $stored->config->id, $body, $stored->config->name);
        if ($body['action'] === 'check') {
            // Said now rather than after the admin has read what would change.
            return $body['version'] !== null && $body['version'] !== $stored->version
                ? self::answer(SaveResult::CONFLICT, [], $request, $stored)
                : self::check($draft, $stored->config, $body, $request);
        }
        if ($body['action'] !== 'save') {
            return self::backup($stored, $draft, $body, $request);
        }
        if ($body['version'] === null) {
            throw ApiError::invalidFields(['version' => 'Valor inválido.']);
        }
        $result = self::unlessBusy(fn(): SaveResult => self::saver($request)->save($draft, $body['version'], $body['restored']));
        return self::result($result, $request);
    }

    /** @return array<string, mixed> schema ConfigAnswer */
    private static function create(ConfigKind $kind, Request $request): array
    {
        $body = self::checked($request->body, ['check', 'create']);
        self::refuseIfEnded($request, $body);
        $eventId = $request->query['evt'];
        // The editor checks while somebody types, also before the code was chosen.
        $isUnnamed = $body['action'] === 'check' && $body['id'] === null;
        if (!$isUnnamed && (!is_string($body['id']) || preg_match(self::NEW_ID, $body['id']) !== 1)) {
            throw ApiError::invalidFields(['id' => 'Use de 1 a 3 letras maiúsculas ou números, sem acento.']);
        }
        $source = $body['copied_from'] === null ? null : self::source($kind, $body['copied_from'], $request);
        $draft = self::typed($kind, $eventId, match (true) {
            $isUnnamed => '',
            $kind === ConfigKind::Resultado => $eventId . '_' . $body['id'],
            default => $body['id'],
        }, $body);
        if ($body['action'] === 'check') {
            return self::check($draft, $source?->config, $body, $request);
        }
        return self::result(self::saver($request)->create($draft, $source), $request);
    }

    /** What is being copied, from this event or another where the person may configure it. */
    private static function source(ConfigKind $kind, mixed $from, Request $request): StoredConfig
    {
        $eventId = is_array($from) ? ($from['event'] ?? null) : null;
        $id = is_array($from) ? ($from['id'] ?? null) : null;
        if (!is_string($eventId) || preg_match(Query::EVENTO, $eventId) !== 1
            || !is_string($id) || preg_match($kind === ConfigKind::Prova ? Query::PROVA : Query::RESULTADO, $id) !== 1) {
            throw ApiError::invalidFields(['copied_from' => 'Valor inválido.']);
        }
        $where = $kind === ConfigKind::Prova ? ScopeNode::prova($eventId, $id) : ScopeNode::evento($eventId);
        if (!Authorization::can($request->caller()->user, self::permission($kind), $where)) {
            throw ApiError::forbidden();
        }
        return ConfigStore::read($kind, $eventId, $id) ?? throw ApiError::forbidden();
    }

    /**
     * @param array<string, mixed> $body checked()
     * @return array<string, mixed> schema ConfigAnswer
     */
    private static function check(Draft $draft, ?Draft $baseline, array $body, Request $request): array
    {
        $problems = ConfigValidator::problems($draft, $baseline);
        $changes = null;
        if ($body['changes'] && $draft->kind !== ConfigKind::Menu && self::canBeWorkedOut($problems)) {
            $user = $request->caller()->user;
            $changes = WhatChanges::of($draft, (string) $user->getUsername(), static fn(string $provaId): bool => $provaId === $draft->id
                || Authorization::can($user, Permission::PROVA_CONFIGURE, ScopeNode::prova($draft->eventId, $provaId)));
        }
        if ($changes !== null) {
            $changes['awards'] = $draft->kind !== ConfigKind::Resultado || $baseline?->id !== $draft->id ? []
                : AwardUses::changedBy($draft, $baseline, self::awards($draft, $request));
        }
        $preview = $body['preview'] === null ? null : self::preview($draft, $body['preview'], $request);
        return self::answer('checked', $problems, $request, changes: $changes, preview: $preview);
    }

    /**
     * What the editor shows next to the text; null for the menu.
     *
     * @param array{car?: ?int, values?: ?array<string, mixed>} $asked for a prova
     * @return ?array<string, mixed> schema ConfigPreview, or ConfigResultadoPreview
     */
    private static function preview(Draft $draft, array $asked, Request $request): ?array
    {
        return match ($draft->kind) {
            ConfigKind::Prova => ProvaPreview::of($draft, $asked['car'] ?? null, $asked['values'] ?? null),
            ConfigKind::Resultado => ResultadoPreview::of($draft, (string) $request->caller()->user->getUsername(), self::awards($draft, $request)),
            ConfigKind::Menu => null,
        };
    }

    /** Those that read a resultado. As juiz/premiacoes.php: a draft is for whoever manages the awards. @return list<array<string, mixed>> */
    private static function awards(Draft $draft, Request $request): array
    {
        $may = static fn(Permission $permission): bool => Authorization::can($request->caller()->user, $permission, ScopeNode::evento($draft->eventId));
        return AwardUses::of($draft->eventId, $draft->id, static fn(bool $isPublished): bool => $may(Permission::PREMIACAO_VIEW)
            && ($isPublished || $may(Permission::PREMIACAO_MANAGE)));
    }

    /**
     * Not with a new error, nor with an old one that the calculation cannot
     * work with.
     *
     * @param list<Problem> $problems
     */
    private static function canBeWorkedOut(array $problems): bool
    {
        foreach ($problems as $problem) {
            if ($problem->blocks() || ($problem->severity === Problem::ERROR && in_array($problem->code, ['json', 'shape', 'name', 'formula', 'circle', 'running'], true))) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, mixed> $body */
    private static function backup(StoredConfig $stored, Draft $draft, array $body, Request $request): array
    {
        $name = trim((string) $body['backup']);
        if (!Backups::isName($name)) {
            throw ApiError::invalidFields(['backup' => 'Dê um nome ao backup, com até ' . Backups::LONGEST_NAME . ' letras.']);
        }
        $config = $stored->config;
        if ($body['action'] === 'keep_backup' && ($draft->json->error !== null || $draft->json->isBlank())) {
            return self::answer(SaveResult::REFUSED, ConfigValidator::problems($draft, null), $request);
        }
        ConfigSaver::changeBackups($config->kind, $config->eventId, $config->id, static fn(Backups $backups): Backups => $body['action'] === 'keep_backup'
            ? $backups->with($name, $draft->json->text)
            : $backups->without($name));
        return self::answer(SaveResult::SAVED, [], $request, ConfigStore::read($config->kind, $config->eventId, $config->id));
    }

    private static function saver(Request $request): ConfigSaver
    {
        return new ConfigSaver((string) $request->caller()->user->getUsername());
    }

    /**
     * Before anything else is looked at: what is wrong with the text doesn't
     * matter any more. ConfigSaver asks again when it stores.
     */
    private static function refuseIfEnded(Request $request, array $body): void
    {
        if ($body['action'] !== 'check' && EventLock::isLocked($request->query['evt'])) {
            throw ApiError::eventFinished();
        }
    }

    private static function unlessBusy(callable $save): SaveResult
    {
        try {
            return $save();
        } catch (LockBusy) {
            throw new ApiError(503, ApiError::UNAVAILABLE, 'Nada foi salvo: a contagem de voltas desta prova está ocupada. Tente de novo em alguns segundos.');
        }
    }

    /** @return array<string, mixed> schema ConfigAnswer */
    private static function result(SaveResult $result, Request $request): array
    {
        return self::answer($result->status, $result->problems, $request, $result->stored, recalculated: $result->recalculated);
    }

    /**
     * @param list<Problem> $problems
     * @param ?StoredConfig $stored what is stored now, when the app has to show it
     * @return array<string, mixed> schema ConfigAnswer
     */
    private static function answer(string $result, array $problems, Request $request, ?StoredConfig $stored = null, ?array $changes = null, bool $recalculated = true, ?array $preview = null): array
    {
        $conflict = null;
        if ($result === SaveResult::CONFLICT) {
            $who = $stored === null ? null : ConfigHistory::whoLeft($stored);
            $conflict = ['by' => $who['by'] ?? null, 'at' => $who['at'] ?? null, 'deleted' => $stored === null, 'stored' => $stored === null ? null : self::content($stored)];
        }
        return [
            'result' => $result,
            'problems' => self::problems($problems),
            'changes' => $changes,
            'preview' => $preview,
            'conflict' => $conflict,
            'page' => in_array($result, [SaveResult::SAVED, SaveResult::UNCHANGED], true) ? self::page($stored, $request) : null,
            'recalculated' => $recalculated,
        ];
    }

    // --- Pieces ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $body
     * @param ?string $storedName the name it has now, which is never refused
     */
    private static function typed(ConfigKind $kind, string $eventId, string $id, array $body, ?string $storedName = null): Draft
    {
        $name = trim((string) $body['name']);
        $wrong = [];
        if ($id !== '' && $kind !== ConfigKind::Menu && in_array($body['action'], ['check', 'save', 'create'], true) && $name !== $storedName) {
            if ($name === '' || mb_strlen($name) > 45) {
                $wrong['name'] = 'Dê um nome com até 45 letras.';
            } elseif (mb_convert_encoding((string) mb_convert_encoding($name, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252') !== $name) {
                $wrong['name'] = 'O nome tem um símbolo que não pode ser guardado, como um emoji.';
            }
        }
        if ($wrong !== []) {
            throw ApiError::invalidFields($wrong);
        }
        return new Draft($kind, $eventId, $id, $kind === ConfigKind::Menu ? '' : $name, $kind === ConfigKind::Resultado ? $body['provas'] : [], $body['text']);
    }

    /**
     * Only the shape. A wrong one is a mistake of the app, never of the person.
     *
     * @param list<string> $actions
     * @return array<string, mixed>
     */
    private static function checked(array $body, array $actions): array
    {
        // Older apps send why they change a finished event. It is not asked any more.
        unset($body['reason']);
        $body += ['id' => null, 'name' => '', 'provas' => [], 'text' => '', 'version' => null, 'changes' => false, 'restored' => null, 'backup' => null, 'copied_from' => null, 'preview' => null];
        $isText = static fn(mixed $value, int $most): bool => is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= $most;
        $right = [
            'action' => in_array($body['action'] ?? null, $actions, true),
            'id' => $body['id'] === null || $isText($body['id'], 10),
            'name' => $isText($body['name'], 200),
            'provas' => is_array($body['provas']) && array_is_list($body['provas'])
                && array_filter($body['provas'], static fn(mixed $id): bool => !is_string($id) || preg_match(Query::PROVA, $id) !== 1) === [],
            'text' => is_string($body['text']) && strlen($body['text']) <= self::MOST_BYTES,
            'version' => $body['version'] === null || (is_string($body['version']) && preg_match('/^[0-9a-f]{16}$/D', $body['version']) === 1),
            'changes' => is_bool($body['changes']),
            'restored' => $body['restored'] === null || $isText($body['restored'], Backups::LONGEST_NAME),
            'backup' => $body['backup'] === null || $isText($body['backup'], 200),
            'copied_from' => $body['copied_from'] === null || is_array($body['copied_from']),
            'preview' => $body['preview'] === null || self::isPreview($body['preview']),
        ];
        $wrong = array_diff_key($body, $right) + array_filter($right, static fn(bool $isRight): bool => !$isRight);
        if ($wrong !== []) {
            throw ApiError::invalidFields(array_map(static fn(): string => 'Valor inválido.', $wrong));
        }
        return $body;
    }

    /** The car to work out, and the numbers to try, as the judge's form would send them. */
    private static function isPreview(mixed $sent): bool
    {
        if (!is_array($sent) || array_diff_key($sent, ['car' => 0, 'values' => 0]) !== []) {
            return false;
        }
        ['car' => $car, 'values' => $values] = $sent + ['car' => null, 'values' => null];
        return ($car === null || (is_int($car) && $car >= 0 && $car <= 999999))
            && ($values === null || (is_array($values) && array_filter($values, static fn(mixed $value): bool => !is_string($value)
                && !(is_array($value) && array_is_list($value) && array_filter($value, static fn(mixed $item): bool => !is_string($item)) === [])) === []));
    }

    /**
     * @param list<Problem> $problems
     * @return list<array<string, mixed>> schema ConfigProblem
     */
    private static function problems(array $problems): array
    {
        return array_map(static fn(Problem $problem): array => [
            'severity' => $problem->severity,
            'code' => $problem->code,
            'where' => $problem->where,
            'message' => $problem->message,
            'line' => $problem->line,
            'paths' => $problem->paths,
            'marks' => array_map(static fn(Mark $mark): array => ['start' => $mark->start, 'length' => $mark->length], $problem->marks),
            'suggestion' => $problem->suggestion,
            'blocks' => $problem->blocks(),
            'is_new' => $problem->isNew,
        ], $problems);
    }

    /** @return array<string, mixed> */
    private static function event(string $eventId): array
    {
        $event = EventoQuery::create()->findPk($eventId);
        return ['id' => $eventId, 'title' => (string) $event->getTitulo(), 'finished' => EventLock::isLocked($eventId), 'test' => $event->isTeste()];
    }

    /** @return list<array{id: string, name: string}> */
    private static function provas(string $eventId): array
    {
        $provas = [];
        foreach (ProvaQuery::create()->filterByEventoId($eventId)->orderByNome()->find() as $prova) {
            $provas[] = ['id' => (string) $prova->getProvaId(), 'name' => (string) $prova->getNome()];
        }
        return $provas;
    }

    /** @return list<array{id: string, name: string}> */
    private static function resultados(string $eventId): array
    {
        $resultados = [];
        foreach (ResultadoQuery::create()->filterByEventoId($eventId)->orderByNome()->find() as $resultado) {
            $resultados[] = ['id' => (string) $resultado->getResultadoId(), 'name' => (string) $resultado->getNome()];
        }
        return $resultados;
    }
}
