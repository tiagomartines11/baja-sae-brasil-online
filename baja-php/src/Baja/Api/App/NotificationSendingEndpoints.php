<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Model\EquipeQuery;
use Baja\Model\EventoQuery;
use Baja\Programa\SitePrograma;
use Baja\Push\Audience;
use Baja\Push\Devices;
use Baja\Push\Health;
use Baja\Push\History;
use Baja\Push\Kind;
use Baja\Push\Link;
use Baja\Push\Notifications;
use Baja\Push\Settings;
use Baja\Push\Worker;
use Baja\Rbac\Permission\Permission;
use Propel\Runtime\Propel;

/**
 * For who may send an event's notifications (notificacao.send on the event):
 * writing one, seeing whom it reaches before sending it, and the history of
 * all of them.
 */
final class NotificationSendingEndpoints
{
    /** What a phone shows without cutting it. */
    private const TITLE_LENGTH = 60;
    private const TEXT_LENGTH = 240;

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = []): Endpoint
            => new Endpoint($method, "/api/app/notifications/$path", Access::permission(Permission::NOTIFICACAO_SEND), $handler, Place::evento(), $query);
        return [
            $endpoint('GET', 'compose', self::compose(...)),
            $endpoint('POST', 'preview', self::preview(...)),
            $endpoint('POST', 'send', self::send(...)),
            $endpoint('GET', 'sent', self::sent(...), ['kind' => ['/^(queue|score|general)$/', false], 'before' => ['/^[1-9][0-9]{0,17}$/', false]]),
            $endpoint('POST', 'device/really', self::really(...)),
        ];
    }

    /** @return array<string, mixed> */
    public static function compose(Request $request): array
    {
        $teams = EquipeQuery::create()->filterByEventoId($request->query['evt'])->filterByEquipeId(['min' => 1])->orderByEquipeId()->find();
        return self::heading($request) + ['teams' => array_map(static fn($team): array => [
            'number' => (int) $team->getEquipeId(),
            'name' => (string) $team->getEquipe(),
            'school' => (string) $team->getEscola(),
        ], iterator_to_array($teams, false))];
    }

    /** What would be sent, and to how many devices. Nothing is stored. @return array<string, mixed> */
    public static function preview(Request $request): array
    {
        [$to, $title, $text, $link] = self::message($request);
        return self::heading($request) + [
            'title' => $title,
            'text' => $text,
            'link' => $link,
            'devices' => Notifications::forRequest()->count($to, Settings::fromEnv()),
        ];
    }

    /** @return array<string, mixed> */
    public static function send(Request $request): array
    {
        [$to, $title, $text, $link] = self::message($request);
        $id = $request->body['request'] ?? null;
        if (!is_string($id) || preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $id) !== 1) {
            throw ApiError::invalidFields(['request' => 'Valor inválido.']);
        }
        $request->afterAnswer(Notifications::tellWorker(...));
        return ['id' => Notifications::forRequest()->send(
            $to, $title, $text, $link, Kind::GENERAL,
            author: $request->caller()->username, request: $id,
        )];
    }

    /** @return array<string, mixed> */
    public static function sent(Request $request): array
    {
        $con = Propel::getWriteConnection('resultados');
        $history = new History($con);
        $kind = ['queue' => Kind::QUEUE, 'score' => Kind::SCORE, 'general' => Kind::GENERAL][$request->query['kind'] ?? ''] ?? null;
        $before = $request->query['before'] ?? null;
        $health = new Health($con, Notifications::nowMs());
        $messages = $history->of($request->query['evt'], $kind, $before === null ? null : (int) $before);
        return self::heading($request) + [
            'test_devices' => $history->testDevices(SitePrograma::doEvento($request->query['evt'])->id(), Settings::fromEnv()),
            'worker_alive' => $health->isAlive(Worker::QUEUES) && $health->isAlive(Worker::GENERAL),
            'messages' => $messages,
            'has_more' => count($messages) === History::PAGE,
        ];
    }

    /** "Receber de verdade neste aparelho", while nothing is sent for real. @return array<string, mixed> */
    public static function really(Request $request): array
    {
        $really = $request->body['really'] ?? null;
        if (!is_bool($really)) {
            throw ApiError::invalidFields(['really' => 'Valor inválido.']);
        }
        if (Settings::fromEnv()->isReal()) {
            throw ApiError::refused('Aqui as notificações já são enviadas de verdade.');
        }
        return NotificationEndpoints::answer(static function (Devices $devices) use ($request, $really): ?int {
            $id = $devices->find(NotificationEndpoints::address($request));
            if ($id !== null) {
                $devices->receiveForReal($id, $really);
            }
            return $id;
        });
    }

    /** @return array<string, mixed> */
    private static function heading(Request $request): array
    {
        $event = EventoQuery::create()->findPk($request->query['evt']) ?? throw ApiError::forbidden();
        return [
            'event' => ['id' => (string) $event->getEventoId(), 'title' => (string) $event->getTitulo(), 'test' => $event->isTeste()],
            'capture' => !Settings::fromEnv()->isReal(),
        ];
    }

    /** @return array{Audience, string, string, string} what was typed, once it is right */
    private static function message(Request $request): array
    {
        $event = $request->query['evt'];
        $wrong = [];
        $text = static function (string $field, int $longest) use ($request, &$wrong): string {
            $value = $request->body[$field] ?? null;
            $value = is_string($value) ? trim($value) : '';
            if ($value === '') {
                $wrong[$field] = 'Preencha este campo.';
            } elseif (mb_strlen($value) > $longest) {
                $wrong[$field] = "No máximo $longest letras.";
            }
            return $value;
        };
        $title = $text('title', self::TITLE_LENGTH);
        $message = $text('text', self::TEXT_LENGTH);

        $link = is_string($request->body['link'] ?? null) ? Link::ours(trim($request->body['link'])) : null;
        if ($link === null) {
            $wrong['link'] = 'Só uma página dos nossos sites, por exemplo /resultados?evt=' . $event . '.';
        }

        $teams = $request->body['teams'] ?? null;
        if ($teams !== null) {
            // Only this event's own teams. Anything else would reach people
            // who follow something else (BAJAAPP-115).
            $known = EquipeQuery::create()->filterByEventoId($event)->filterByEquipeId(['min' => 1])->find()->getColumnValues('EquipeId');
            if (!is_array($teams) || $teams === [] || array_filter($teams, static fn(mixed $team): bool => !is_int($team) || !in_array($team, $known, true)) !== []) {
                $wrong['teams'] = 'Escolha pelo menos uma equipe deste evento.';
            }
        }
        if ($wrong !== []) {
            throw ApiError::invalidFields($wrong);
        }
        return [$teams === null ? Audience::event($event) : Audience::teams($event, $teams), $title, $message, $link];
    }
}
