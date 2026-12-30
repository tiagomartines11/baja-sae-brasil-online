<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Model\Prova;
use Baja\Model\ProvaQuery;
use Baja\Notas\JudgePhones;
use Baja\Notas\ScoreSheet;
use Baja\Rbac\Permission\Permission;

/**
 * GET /api/app/scores?evt=26BR&p=AVF: everything the score screens need of
 * one prova (Baja\Notas\ScoreSheet).
 *
 * An open screen asks again every 10 seconds with the "state" it has. When
 * nothing changed the answer is a few bytes. The phone also says how many
 * saves it still holds, for the list of phones (Baja\Notas\JudgePhones). That
 * is only noted when the request has the session's token, as our page's have.
 */
final class ScoresEndpoint
{
    public const COUNT = '/^[0-9]{1,3}$/';

    public static function endpoint(): Endpoint
    {
        return new Endpoint(
            method: 'GET',
            path: '/api/app/scores',
            access: Access::permission(Permission::PROVA_ENTER_SCORES),
            place: Place::prova(),
            handler: self::answer(...),
            query: [
                'state' => ['/^[0-9a-f]{16}$/', false],
                'phone' => ['/^[0-9a-f]{16}$/', false],
                'waiting' => [self::COUNT, false],
                'attention' => [self::COUNT, false],
            ],
        );
    }

    /** @return array<string, mixed> */
    public static function answer(Request $request): array
    {
        $prova = self::prova($request);
        [$eventId, $provaId] = [(string) $prova->getEventoId(), (string) $prova->getProvaId()];
        $phone = $request->query['phone'] ?? null;
        if ($phone !== null && SessionToken::isCurrent($_SERVER)) {
            $username = (string) $request->caller()->user->getUsername();
            JudgePhones::called($eventId, $provaId, $phone, $username, (int) ($request->query['waiting'] ?? 0), (int) ($request->query['attention'] ?? 0));
        }

        $sheet = ScoreSheet::of($prova);
        return [
            'now' => date('Y-m-d H:i:s'),
            'state' => $sheet['state'],
            'sheet' => ($request->query['state'] ?? null) === $sheet['state'] ? null : array_diff_key($sheet, ['state' => true]),
            'phones' => JudgePhones::of($eventId, $provaId, $phone),
        ];
    }

    /** The prova of the address, when the app has a form for it. */
    public static function prova(Request $request): Prova
    {
        // It exists: the permission was checked on it.
        $prova = ProvaQuery::create()->filterByEventoId($request->query['evt'])->findOneByProvaId($request->query['p']);
        if (ScoreSheet::kind($prova) === null) {
            throw ApiError::notFound('Esta prova não é lançada por aqui. Use a página da área do juiz.');
        }
        return $prova;
    }
}
