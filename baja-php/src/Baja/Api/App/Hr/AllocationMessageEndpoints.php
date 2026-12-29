<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Rbac\Permission\Permission;
use Baja\Validacao\Telefone;
use Baja\Voluntario\AcessoRodada;

/**
 * Telling people what they will do, and what they answered (BAJAAPP-131, part
 * 5). HR's page "Avisos". Under /api/app/manage/volunteers/:
 *
 *     GET  round/allocation/messages?round=12   everybody with a place: what they would read, what changed, what they answered
 *     POST round/allocation/tell                sends it to the ones HR chose. Only who decides
 *     POST round/allocation/answer              writes down an answer that came by phone. Only who decides
 *
 * Volunteers see nothing of the allocation until it is sent to them.
 *
 * WHAT WAS ON THE SCREEN. Each person goes with a "mark" of what HR saw that
 * they would read. If one of them is different by then, nobody is told.
 *
 * "message" IS READ BY EVERYBODY IT IS SENT TO, on their page and in the e-mail.
 */
final class AllocationMessageEndpoints
{
    private const PATH = RegistrationEndpoints::PATH . '/round/allocation';
    private const MOST_PEOPLE = 1000;
    /** From the service's words to the API's. The page puts them in Portuguese again, in full sentences. */
    private const SITUATION = [
        'sem_atividade' => 'nothing_to_do', 'nunca_enviada' => 'never_told', 'mudou' => 'changed', 'nao_pode' => 'cannot', 'sem_resposta' => 'no_answer', 'confirmada' => 'confirmed',
    ];

    /** The same for why an e-mail did not go. Whatever is not here is "other". */
    private const NOT_SENT = [
        'recusado' => 'refused', 'endereco_recusado' => 'bad_address', 'sem_endereco' => 'no_address', 'nao_permitido' => 'not_allowed', 'saiu_da_rodada' => 'left', 'resultado_mudou' => 'no_place',
    ];

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, Permission $permission, array $query = []): Endpoint => new Endpoint(
            $method, self::PATH . $path, Access::permission($permission), HrArea::handler($handler), Place::programa(), $query
        );
        return [
            $endpoint('GET', '/messages', self::messages(...), Permission::VOLUNTARIO_MANAGE, RoundArea::QUERY),
            $endpoint('POST', '/tell', self::tell(...), Permission::VOLUNTARIO_APPROVE),
            $endpoint('POST', '/answer', self::answer(...), Permission::VOLUNTARIO_APPROVE),
        ];
    }

    private static function messages(HrArea $area, Request $request): array
    {
        return self::page($area, $request, RoundArea::read($area, $request));
    }

    private static function tell(HrArea $area, Request $request): array
    {
        $people = $request->body['people'] ?? null;
        if (!is_array($people) || !array_is_list($people) || $people === [] || count($people) > self::MOST_PEOPLE) {
            throw ApiError::invalidFields(['people' => 'Escolha as pessoas.']);
        }
        $message = HrArea::text($request, 'message');
        return RoundArea::change($area, $request, static function (array $round) use ($area, $request, $people, $message): array {
            $marks = [];
            foreach ($people as $p) {
                $id = RoundArea::personOf($area, $round, $p['id'] ?? null)['id'];
                $marks[$id] = is_string($p['mark'] ?? null) ? $p['mark'] : throw ApiError::invalidFields(['people' => 'Falta dizer o que estava na tela.']);
            }
            $sent = $area->services->enviosAlocacao->enviar((int) $round['rodada_id'], $marks, HrArea::user($request), $message);
            return ['sent' => $sent] + self::page($area, $request, $round);
        }, Permission::VOLUNTARIO_APPROVE);
    }

    private static function answer(HrArea $area, Request $request): array
    {
        [$answer, $days] = [$request->body['answer'] ?? null, $request->body['days'] ?? []];
        if (!in_array($answer, ['confirmed', 'cannot'], true)) {
            throw ApiError::invalidFields(['answer' => 'Escolha o que a pessoa respondeu.']);
        }
        if (!is_array($days) || array_filter($days, static fn(mixed $day): bool => !is_string($day)) !== []) {
            throw ApiError::invalidFields(['days' => 'Marque os dias.']);
        }
        $said = HrArea::requiredText($request, 'comment', 500, 'Escreva o que a pessoa disse, e a quem.');
        return RoundArea::change($area, $request, static function (array $round) use ($area, $request, $answer, $days, $said): array {
            [$user, $id] = [HrArea::user($request), RoundArea::personOf($area, $round, $request->body['person'] ?? null)['id']];
            // The answer is about what they were told last. If a colleague told them something else meanwhile, it is about something else.
            RoundArea::sameAs($request, VolunteerArea::moment($area->services->enviosAlocacao->versoes($id, $user)[0]['enviada_em'] ?? null));
            $area->services->enviosAlocacao->registrar($id, $answer === 'confirmed' ? 'confirmada' : 'nao_posso', array_values($days), $said, $user);
            return self::page($area, $request, $round);
        }, Permission::VOLUNTARIO_APPROVE);
    }

    /** @param array{estado: string, erro: ?string, enviado_em: ?string}|null $email of Fila::ultimos() */
    private static function email(?array $email): ?array
    {
        if ($email === null) {
            return null;
        }
        $state = ['pendente' => 'queued', 'enviando' => 'queued', 'enviado' => 'sent', 'incerto' => 'unsure'][$email['estado']] ?? 'failed';
        // One in the queue has a reason only when it was refused before, and will be tried again.
        $why = match ($state) {
            'failed' => self::NOT_SENT[$email['erro']] ?? 'other',
            'queued' => $email['erro'] === 'recusado' ? 'refused' : null,
            default => null,
        };
        return ['state' => $state, 'at' => VolunteerArea::moment($email['enviado_em']), 'why' => $why];
    }

    private static function page(HrArea $area, Request $request, array $round): array
    {
        $user = HrArea::user($request);
        return RoundArea::head($round) + ['may_tell' => AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_APPROVE)] + AllocationView::told($area, $request, $round) + [
            'email_service' => HrArea::emailService($area->services->estadoEmails->ler()),
            'people' => array_map(static fn(array $p): array => [
                'id' => $p['candidatura_id'], 'name' => $p['nome'], 'nickname' => $p['apelido'], 'photo' => $p['foto'], 'phone' => $p['telefone'] === null ? null : Telefone::mostrar($p['telefone']),
                'situation' => self::SITUATION[$p['situacao']], 'is_untold' => $p['por_avisar'], 'mark' => $p['impressao'],
                'days' => array_map(AllocationView::day(...), $p['agora']), 'changes' => array_map(AllocationView::dayChange(...), $p['mudancas']),
                'cannot_tell' => $p['por_avisar'] ? $p['impede'] : null, 'told_at' => VolunteerArea::moment($p['enviada_em']), 'answer' => $p['resposta'] === null ? null : AllocationView::answer($p['resposta']), 'email' => self::email($p['email']),
            ], AllocationView::everyPage(static fn(int $number) => $area->services->enviosAlocacao->previa((int) $round['rodada_id'], null, $user, $number))),
        ];
    }
}
