<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Auth\AccountRefused;
use Baja\Fila\Actor;
use Baja\Fila\Fila;
use Baja\Fila\QueueService;
use Baja\Fila\QueueSettings;
use Baja\Fila\QueueView;
use Baja\Fila\Refused;
use Baja\Fila\Status;
use Baja\Model\EquipeQuery;
use Baja\Model\EventoQuery;
use Baja\Model\UsernameTaken;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;

/**
 * The queues, for who manages them (fila.manage on the queue), and the list
 * of the queues somebody may use. The rules are in Baja\Fila\QueueService.
 */
final class QueueEndpoints
{
    /**
     * What one manager may do in ten minutes: a change every two seconds, and
     * a number given every five. The busiest queue of 26BR gave 351 numbers in
     * the whole event; given, called and attended in one single hour, they fit
     * twice. The managers of a venue share its address.
     */
    public const CHANGES = 300;
    public const NUMBERS = 120;
    public const PER_ADDRESS = 3000;
    public const SECONDS = 600;

    /** @return Endpoint[] */
    public static function all(): array
    {
        $manage = Access::permission(Permission::FILA_MANAGE);
        $changes = new StricterLimit('queue-changes', self::CHANGES, self::PER_ADDRESS, self::SECONDS);
        $act = static fn(string $path, \Closure $handler, ?StricterLimit $limit = null): Endpoint
            => new Endpoint('POST', "/api/app/queue/$path", $manage, $handler, Place::fila(), limit: $limit ?? $changes);
        return [
            new Endpoint('GET', '/api/app/queues', Access::forumAccount(), self::mine(...)),
            new Endpoint('GET', '/api/app/queue', $manage, self::manager(...), Place::fila(), ['state' => ['/^[0-9a-f-]{1,80}$/', false]]),
            $act('status', self::status(...)),
            $act('undo', self::undo(...)),
            $act('take', self::take(...), new StricterLimit('queue-numbers', self::NUMBERS, self::PER_ADDRESS, self::SECONDS)),
            $act('notify', self::notify(...)),
            $act('access', self::access(...)),
        ];
    }

    /** @return array<string, mixed> */
    public static function mine(Request $request): array
    {
        $user = $request->caller()->user;
        $view = QueueView::forRequest();
        $managed = [];
        $teams = [];
        $lists = [];
        foreach ($user === null ? [] : (Fila::getFilasUsuario((string) $user->getUsername()) ?: []) as $mine) {
            $lists[$mine['evento_id']] ??= array_column($view->list([], $mine['evento_id']), null, 'id');
            // A code may name a queue that is gone.
            $queue = $lists[$mine['evento_id']][(int) $mine['fila_id']] ?? null;
            if ($queue === null) {
                continue;
            }
            if ($mine['permissao'] === 'ADMIN') {
                $managed[] = $queue;
            } elseif (ctype_digit($mine['permissao'])) {
                $team = EquipeQuery::create()->findPk([$mine['evento_id'], (int) $mine['permissao']]);
                if ($team !== null) {
                    $teams[] = ['queue' => $queue, 'car' => (int) $mine['permissao'], 'team' => (string) $team->getEquipe()];
                }
            }
        }
        $configurable = [];
        foreach ($user === null ? [] : EventoQuery::create()->filterByFinalizado(false)->orderByAno('desc')->orderByTitulo()->find() as $evento) {
            if (Authorization::can($user, Permission::FILA_MANAGE, ScopeNode::evento((string) $evento->getEventoId()))) {
                $configurable[] = ['id' => (string) $evento->getEventoId(), 'title' => (string) $evento->getTitulo(), 'test' => $evento->isTeste()];
            }
        }
        return ['managed' => $managed, 'teams' => $teams, 'configurable_events' => $configurable];
    }

    /** @return array<string, mixed> */
    public static function manager(Request $request): array
    {
        return self::view($request, $request->query['state'] ?? null);
    }

    /** @return array<string, mixed> */
    public static function status(Request $request): array
    {
        $to = Status::fromWord(is_string($request->body['to'] ?? null) ? $request->body['to'] : '')
            ?? throw ApiError::invalidFields(['to' => 'Valor inválido.']);
        $asNext = $request->body['as_next'] ?? null;
        if (!is_bool($asNext)) {
            throw ApiError::invalidFields(['as_next' => 'Valor inválido.']);
        }
        [$number, $seen] = [QueueBody::integer($request, 'number'), QueueBody::integer($request, 'seen')];
        return self::act($request, static fn(QueueService $queues, string $evt, int $id, Actor $actor)
            => $queues->setStatus($evt, $id, $number, $to, $seen, $asNext, $actor));
    }

    /** @return array<string, mixed> */
    public static function undo(Request $request): array
    {
        $line = QueueBody::integer($request, 'history_id');
        return self::act($request, static fn(QueueService $queues, string $evt, int $id, Actor $actor)
            => $queues->undo($evt, $id, $line, $actor));
    }

    /** @return array<string, mixed> */
    public static function take(Request $request): array
    {
        $car = QueueBody::integer($request, 'car');
        $open = QueueBody::open($request);
        return self::act($request, static fn(QueueService $queues, string $evt, int $id, Actor $actor)
            => $queues->take($evt, $id, $car, $open, $actor));
    }

    /** One number, or the next ones when "number" is null. @return array<string, mixed> */
    public static function notify(Request $request): array
    {
        if (($request->body['number'] ?? null) === null) {
            return self::act($request, static fn(QueueService $queues, string $evt, int $id) => $queues->notifyNext($evt, $id));
        }
        [$number, $seen] = [QueueBody::integer($request, 'number'), QueueBody::integer($request, 'seen')];
        return self::act($request, static fn(QueueService $queues, string $evt, int $id) => $queues->notify($evt, $id, $number, $seen));
    }

    /**
     * Lets a person take numbers for a car. The name comes in the body, never
     * in the address, which ends up in logs.
     *
     * @return array<string, mixed>
     */
    public static function access(Request $request): array
    {
        [$evt, $id] = self::place($request);
        $car = QueueBody::integer($request, 'car');
        $username = $request->body['username'] ?? null;
        $username = is_string($username) ? trim($username) : '';
        $wrong = [];
        if (EquipeQuery::create()->findPk([$evt, $car]) === null) {
            $wrong['car'] = 'Este carro não é deste evento.';
        }
        // user.username
        if ($username === '' || mb_strlen($username) > 45 || !QueueSettings::fitsColumn($username)) {
            $wrong['username'] = 'Informe o nome de usuário do fórum.';
        }
        if ($wrong !== []) {
            throw ApiError::invalidFields($wrong);
        }
        try {
            Fila::addPermissaoFila($evt, $id, $car, $username);
        } catch (AccountRefused|UsernameTaken $refused) {
            throw ApiError::invalidFields(['username' => $refused->getMessage()]);
        }
        return ['username' => $username, 'car' => $car];
    }

    /**
     * @param callable(QueueService, string, int, Actor): mixed $action
     * @return array<string, mixed>
     */
    private static function act(Request $request, callable $action): array
    {
        [$evt, $id] = self::place($request);
        return QueueBody::outcome(
            $request,
            static fn() => $action(QueueService::forRequest(), $evt, $id, Actor::of($request->caller()->user)),
            static fn(?Refused $refused): array => [
                'last_change' => $refused === null ? null : QueueView::forRequest()->lastChange($evt, $id, $refused->number),
                'view' => self::view($request, null),
            ]
        );
    }

    /** @return array<string, mixed> */
    private static function view(Request $request, ?string $state): array
    {
        [$evt, $id] = self::place($request);
        return QueueView::forRequest()->forManager($evt, $id, $state) ?? throw ApiError::notFound('Esta fila não existe.');
    }

    /** @return array{0: string, 1: int} */
    private static function place(Request $request): array
    {
        return [$request->query['evt'], (int) $request->query['id']];
    }
}
