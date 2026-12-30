<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * Somebody who never signed up has to work, and HR gives them a place at the
 * event's desk (BAJAAPP-131, part 5):
 *
 *     POST round/allocation/include/find   are they here already? By CPF, e-mail or phone
 *     POST round/allocation/include        gives them a place, or says what would happen
 *     POST round/allocation/include/link   sends them the link to complete their registration again
 *
 * The first two need voluntario.include_late, a role of its own, and
 * voluntario.manage, which the services ask for.
 *
 * WHAT WAS TYPED about somebody is in the body, never in an address, and no
 * answer has the link: it goes only to their e-mail. A record this user may not
 * see is "not found". With "email", the link corrects the address on file too,
 * with the rules of registration/correct-email.
 *
 * "reason" is for HR only. "message" is what the person reads.
 */
final class InclusionEndpoints
{
    private const PATH = RegistrationEndpoints::PATH . '/round/allocation/include';
    private const BY = ['cpf' => 'cpf', 'email' => 'email', 'phone' => 'telefone'];
    private const STATE = ['pode_incluir' => 'can_include', 'com_lugar' => 'has_place', 'inscrita' => 'signed_up', 'nao_pode' => 'cannot'];
    /** The services' name of each field, and ours. */
    private const FIELDS = ['nome' => 'name', 'telefone' => 'phone', 'email' => 'email', 'cpf' => 'cpf', 'tem_vinculo' => 'has_ties', 'texto' => 'ties'];

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $path, \Closure $handler, Permission $permission): Endpoint => new Endpoint(
            'POST', self::PATH . $path, Access::permission($permission), HrArea::handler($handler), Place::programa()
        );
        return [
            $endpoint('/find', self::find(...), Permission::VOLUNTARIO_INCLUDE_LATE),
            $endpoint('', self::include(...), Permission::VOLUNTARIO_INCLUDE_LATE),
            // And voluntario.include_late or voluntario.approve: the service asks for one of them.
            $endpoint('/link', self::sendLink(...), Permission::VOLUNTARIO_MANAGE),
        ];
    }

    private static function find(HrArea $area, Request $request): array
    {
        $by = $request->body['by'] ?? null;
        if (!is_string($by) || !isset(self::BY[$by])) {
            throw ApiError::invalidFields(['by' => 'Procure por CPF, e-mail ou telefone.']);
        }
        $typed = HrArea::text($request, 'typed');
        $round = RoundArea::read($area, $request);
        try {
            $found = $area->services->inclusoes->procurar((int) $round['rodada_id'], self::BY[$by], $typed, HrArea::user($request));
        } catch (RespostasInvalidas $invalid) {
            throw ApiError::invalidFields(['typed' => implode(' ', $invalid->erros)]);
        }
        return ['people' => array_map(self::found(...), $found)];
    }

    /** NOT INSIDE A TRANSACTION, unlike every other change: a rehearsal undoes the whole of the one it is in. The service opens its own, and locks the round. */
    private static function include(HrArea $area, Request $request): array
    {
        $body = $request->body;
        foreach (['rehearsal' => null, 'confirmed' => false, 'tell' => false] as $field => $without) {
            if (!is_bool($body[$field] ?? $without)) {
                throw ApiError::invalidFields([$field => 'Falta dizer se é para salvar.']);
            }
        }
        [$rehearsal, $mark, $message] = [$body['rehearsal'], $body['mark'] ?? null, HrArea::text($request, 'message')];
        if (!$rehearsal && !is_string($mark)) {
            throw ApiError::invalidFields(['mark' => 'Falta dizer o que estava na tela.']);
        }
        $round = RoundArea::read($area, $request);
        $how = new Mudanca(
            HrArea::user($request), HrArea::text($request, 'reason'), $body['confirmed'] ?? false, $body['tell'] ?? false,
            ensaio: $rehearsal, impressao: $rehearsal ? null : $mark, mensagens: $message === '' ? [] : [0 => $message]
        );
        $at = $area->services->relogio->now()->format('Y-m-d H:i:s');
        try {
            $done = $area->services->inclusoes->incluir((int) $round['rodada_id'], self::whom($area, $body['who'] ?? null), AllocationEndpoints::target($area, $round, $body['to'] ?? null), $how, self::teams($body['teams'] ?? null));
        } catch (RespostasInvalidas $invalid) {
            throw ApiError::invalidFields(array_combine(array_map(static fn(string $f): string => self::FIELDS[$f] ?? $f, array_keys($invalid->erros)), $invalid->erros));
        } catch (Recusado $refused) {
            throw $refused->motivo === Recusado::CONFIRMAR ? new ApiError(409, ApiError::NOT_POSSIBLE_NOW, $refused->getMessage()) : $refused;
        }
        $suggestions = [];
        foreach ($done['sugestoes'] as $field => $better) {
            $suggestions[self::FIELDS[$field] ?? $field] = $better;
        }
        // Somebody new has no number yet. Zero is them, here and in the page's messages.
        $people = array_map(static fn(array $p): array => ['candidatura_id' => $p['candidatura_id'] ?? 0] + $p, $done['pessoas']);
        return AllocationView::change(['pessoas' => $people] + $done, $at) + [
            'is_new' => $done['nova'], 'sends_link' => $done['manda_link'], 'notes' => $done['avisos'], 'suggestions' => (object) $suggestions,
            'similar' => array_map(static fn(array $p): array => self::found($p) + ['same' => array_map(static fn(string $sign): string => self::FIELDS[$sign], $p['sinais'])], $done['parecidas']),
            'board' => $done['salvou'] ? AllocationView::board($area, $request, $round) : null,
        ];
    }

    private static function sendLink(HrArea $area, Request $request): array
    {
        $email = HrArea::text($request, 'email');
        $reason = $email === '' ? '' : HrArea::requiredText($request, 'reason', 500, 'Escreva o motivo.');
        $id = RoundArea::personOf($area, RoundArea::read($area, $request), $request->body['person'] ?? null)['id'];
        try {
            $area->services->inclusoes->reenviarLink($id, HrArea::user($request), $email === '' ? null : $email, $reason);
        } catch (RespostasInvalidas $invalid) {
            throw ApiError::invalidFields(['email' => implode(' ', $invalid->erros)]);
        }
        return ['sent' => true];
    }

    // ---- Shapes ------------------------------------------------------------

    /** @param array<string, mixed> $p an item of Inclusoes::procurar() */
    private static function found(array $p): array
    {
        return ['record' => $p['pessoa_id'], 'name' => $p['nome'], 'nickname' => $p['apelido'], 'state' => self::STATE[$p['estado']], 'why' => $p['motivo'], 'person' => $p['candidatura_id'], 'asks_teams' => $p['pede_equipes'], 'must_complete' => $p['falta_completar']];
    }

    /** Somebody that was found, by the number of their record, or what HR typed about them. @return int|array<string, mixed> */
    private static function whom(HrArea $area, mixed $who): int|array
    {
        if (!is_array($who)) {
            throw ApiError::invalidFields(['name' => 'Diga quem é a pessoa.']);
        }
        if (isset($who['record'])) {
            $exists = is_int($who['record']) && $area->services->banco->valor('SELECT 1 FROM pessoa WHERE pessoa_id = ?', [$who['record']]) !== null;
            return $exists ? $who['record'] : throw ApiError::forbidden();
        }
        return ['nome' => $who['name'] ?? null, 'telefone' => $who['phone'] ?? null, 'email' => $who['email'] ?? null, 'cpf' => $who['cpf'] ?? null, 'sem_cpf' => ($who['without_cpf'] ?? false) === true];
    }

    /** What they said about ties with teams. Null: not asked, because they answered before. */
    private static function teams(mixed $teams): ?array
    {
        if ($teams === null) {
            return null;
        }
        if (!is_array($teams) || !is_bool($teams['has_ties'] ?? null)) {
            throw ApiError::invalidFields(['has_ties' => 'Escolha Sim ou Não.']);
        }
        return ['tem_vinculo' => $teams['has_ties'], 'texto' => $teams['ties'] ?? null];
    }
}
