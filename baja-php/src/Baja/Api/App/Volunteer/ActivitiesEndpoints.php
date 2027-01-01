<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;

/**
 * "Minhas atividades": what somebody with a place does at the event, on which
 * days and at what time (BAJAAPP-152). ?event= and ?part= are the codes HR
 * gave them.
 *
 *     GET  signup/activities           what HR last sent, and what changed
 *     POST signup/activities/confirm   "Confirmar": they will be there. It also confirms their place
 *     POST signup/activities/cannot    "Não posso em algum dia": they keep their place, and HR decides
 *
 * Leaving the event is not here: it is SignupEndpoints' signup/withdraw.
 *
 * THEY SEE WHAT HR SENT, AND NOTHING ELSE. While nothing was sent, without a
 * place, and for what does not exist, the answer is the same 404: trying it
 * tells nobody what HR is still preparing, nor the result.
 *
 * WHAT NEVER COMES HERE: why HR changed something, who did it, and what HR
 * noted when an answer came by telephone. "message" is what HR wrote to them.
 *
 * WHOEVER HAS THE LINK OF A WHATSAPP GROUP CAN ENTER IT. It is only in the
 * answer of these three, which browsers do not keep (the Dispatcher says
 * no-store): never in an address, an error or a log.
 */
final class ActivitiesEndpoints
{
    private const PATH = '/api/app/volunteer/signup/activities';
    private const CODE = ['/^[A-Za-z0-9][A-Za-z0-9_-]{0,39}$/', true];

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $do): Endpoint
            => new Endpoint($method, self::PATH . $path, Access::forumAccount(), VolunteerArea::handler($do), query: ['event' => self::CODE, 'part' => self::CODE]);
        return [
            $endpoint('GET', '', self::read(...)),
            $endpoint('POST', '/confirm', self::confirm(...)),
            $endpoint('POST', '/cannot', self::cannot(...)),
        ];
    }

    /**
     * For the pages that list their sign-ups: is there something to read, or to answer?
     *
     * @param list<array<string, mixed>> $items of this part, see Itens::da()
     * @return array<string, mixed>|null null while nothing was sent
     */
    public static function inShort(VolunteerArea $area, int $candidacyId, int $personId, array $items): ?array
    {
        $short = $area->services->minhaAlocacao->resumo($candidacyId, $personId);
        return $short === null ? null : [
            'sent_at' => VolunteerArea::moment($short['enviada_em']), 'answer' => self::ANSWER[$short['resposta'] ?? ''] ?? null, 'may_answer' => $short['pode_responder'], 'has_changed' => $short['mudou'],
        ] + self::deadline($items);
    }

    private const ANSWER = ['confirmada' => 'confirmed', 'nao_posso' => 'cannot'];

    private static function read(VolunteerArea $area, Request $request): array
    {
        [$campaign, $personId, $part] = self::theirs($area, $request);
        $sent = $area->services->minhaAlocacao->ler($part['candidatura_id'], $personId) ?? throw self::nothing();
        return [
            'event' => ['code' => $campaign['codigo'], 'name' => $campaign['nome']],
            'part' => ['code' => $part['codigo'], 'name' => $part['nome'], 'state' => $part['estado']],
            // Which version is on the screen. An answer sends it back: they answer what they read.
            'number' => $sent['numero'],
            'sent_at' => VolunteerArea::moment($sent['enviada_em']),
            'message' => $sent['mensagem'],
            'earlier_messages' => array_map(static fn(array $m): array => ['sent_at' => VolunteerArea::moment($m['enviada_em']), 'message' => $m['mensagem']], $sent['mensagens_anteriores']),
            'days' => array_map(static fn(array $d): array => self::day($d) + [
                'guidance' => array_map(static fn(array $o): array => ['activity' => $o['atividade'], 'whatsapp' => $o['whatsapp'], 'note' => $o['nota']], $d['orientacoes']),
            ], $sent['dias']),
            'changes' => array_map(static fn(array $c): array => [
                'day' => $c['dia'], 'before' => $c['antes'] === null ? null : self::day($c['antes']), 'now' => $c['agora'] === null ? null : self::day($c['agora']),
            ], $sent['mudancas']),
            'answer' => $sent['resposta'] === null ? null : [
                'kind' => self::ANSWER[$sent['resposta']], 'days' => $sent['dias_que_nao_pode'], 'comment' => $sent['comentario'], 'at' => VolunteerArea::moment($sent['respondida_em']),
            ],
            'may_answer' => $sent['pode_responder'],
        ] + self::deadline($area->services->itens->da($part['candidatura_id']));
    }

    /** {"number": 2, "comment": null} */
    private static function confirm(VolunteerArea $area, Request $request): array
    {
        [, $personId, $part] = self::theirs($area, $request);
        $area->services->minhaAlocacao->confirmar($part['candidatura_id'], $personId, self::number($request), self::comment($request));
        return self::read($area, $request);
    }

    /** {"number": 2, "days": ["2027-03-19"], "comment": "Tenho prova."}. Where there are no days (reports), an empty list. */
    private static function cannot(VolunteerArea $area, Request $request): array
    {
        [, $personId, $part] = self::theirs($area, $request);
        $days = $request->body['days'] ?? null;
        if (!is_array($days) || !array_is_list($days) || array_filter($days, static fn(mixed $day): bool => !is_string($day)) !== []) {
            throw ApiError::invalidFields(['days' => 'Marque em quais dos dias não dá para ir.']);
        }
        $area->services->minhaAlocacao->naoPosso($part['candidatura_id'], $personId, self::number($request), $days, self::comment($request));
        return self::read($area, $request);
    }

    // ---- Shared ------------------------------------------------------------

    /** @return array{0: array<string, mixed>, 1: int, 2: array<string, mixed>} the event, the person and their part of it */
    private static function theirs(VolunteerArea $area, Request $request): array
    {
        $campaign = $area->campaign($request->query['event']);
        $personId = $area->person($request);
        // Looked up among the person's own, so nobody can name another's.
        $part = array_column($area->services->inscricoes->ler((int) $campaign['campanha_id'], $personId)['candidaturas'] ?? [], null, 'codigo')[$request->query['part']] ?? null;
        // Asked first also when they answer: "nothing to answer" would tell that there is a place.
        return $part === null || $area->services->minhaAlocacao->resumo($part['candidatura_id'], $personId) === null ? throw self::nothing() : [$campaign, $personId, $part];
    }

    private static function nothing(): ApiError
    {
        return ApiError::notFound('Ainda não há atividades para mostrar aqui. Quando houver, avisamos por e-mail.');
    }

    /** One day in the words they read. Where they already worked that day, before HR moved them, is in "done". */
    private static function day(array $d): array
    {
        return [
            'day' => $d['dia'], 'from' => self::hour($d['inicio']), 'to' => self::hour($d['fim']), 'activities' => $d['atividades'], 'tops' => $d['topos'],
            'done' => array_map(static fn(array $f): array => ['from' => self::hour($f['inicio']), 'to' => self::hour($f['fim']), 'activities' => $f['atividades'], 'tops' => $f['topos']], $d['feito']),
        ];
    }

    private static function hour(?string $moment): ?string
    {
        return $moment === null ? null : substr($moment, 11, 5);
    }

    /** Until when to answer, where HR asks for that. Late, they still can. */
    private static function deadline(array $items): array
    {
        $item = array_values(array_filter($items, static fn(array $i): bool => $i['tipo'] === 'alocacao'))[0] ?? null;
        return ['deadline' => VolunteerArea::moment($item['prazo'] ?? null), 'is_late' => $item['atrasado'] ?? false];
    }

    private static function number(Request $request): int
    {
        $number = $request->body['number'] ?? null;
        return is_int($number) ? $number : throw ApiError::invalidFields(['number' => 'Falta dizer o que estava na tela.']);
    }

    private static function comment(Request $request): ?string
    {
        $comment = $request->body['comment'] ?? null;
        return $comment === null || is_string($comment) ? $comment : throw ApiError::invalidFields(['comment' => 'Escreva um texto.']);
    }
}
