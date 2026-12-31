<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Pessoa\ConfirmacaoUniao;
use Baja\Pessoa\Duplicatas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Permission\Permission;
use Baja\Validacao\Telefone;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * Two records that may be the same person. Under /api/app/manage/volunteers/:
 *
 *     GET  duplicates          the pairs waiting for somebody to decide
 *     GET  duplicate?pair=7    the two records, side by side
 *     POST duplicate/decide    the same person, or two people
 *
 * When a forum account would read a record that it did not have, "the same
 * person" waits until the person confirms it, with a link to that record's
 * address (Baja\Pessoa\ConfirmacaoUniao). While a pair waits:
 *
 *     POST duplicate/send-again      another link
 *     POST duplicate/correct-email   the address is old: the link goes to this one
 *     POST duplicate/give-up         the pair is to be decided again
 *
 * A PAIR HAS NO PROGRAM: it is about people. ?prog= says where the user has
 * the permission, and then BOTH people must be ones this user may see (or
 * decide about); for a regional, ones it reaches. A pair with somebody else's
 * person is only counted.
 *
 * Joining moves nothing and can be undone, for now only with
 * scripts/pessoa-duplicatas.php --separar.
 */
final class DuplicateEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $change = static fn(string $path, \Closure $handler): Endpoint => new Endpoint('POST', RegistrationEndpoints::PATH . "/duplicate/$path", Access::permission(Permission::VOLUNTARIO_APPROVE), HrArea::handler($handler), Place::programa());
        $see = static fn(string $path, \Closure $handler, array $query = []): Endpoint => new Endpoint('GET', RegistrationEndpoints::PATH . $path, Access::permission(Permission::VOLUNTARIO_MANAGE), HrArea::handler($handler), Place::programa(), $query);
        return [
            $see('/duplicates', self::list(...)),
            $see('/duplicate', self::read(...), ['pair' => ['/^\d{1,9}$/', true]]),
            $change('decide', self::decide(...)),
            $change('send-again', self::sendAgain(...)),
            $change('correct-email', self::correctEmail(...)),
            $change('give-up', self::giveUp(...)),
        ];
    }

    private static function list(HrArea $area, Request $request): array
    {
        $waiting = $area->services->duplicatas->pendentes(HrArea::user($request), null, $area->reach($request));
        return [
            'pairs' => array_map(static fn(array $p): array => ['id' => $p['par'], 'names' => array_map($area->services->pessoas->nome(...), $p['pessoas']), 'signs' => $p['sinais'], 'waiting_since' => VolunteerArea::moment($p['espera_desde'])], $waiting['pares']),
            'hidden' => $waiting['de_outros'],
        ];
    }

    /**
     * The pair, if this user may do this with both people.
     *
     * @return array{id: int, people: array{0: int, 1: int}, signs: string[]}
     * @throws ApiError 409 when somebody has already decided
     */
    private static function pair(HrArea $area, Request $request, Permission $permission): array
    {
        $id = $request->body['pair'] ?? $request->query['pair'] ?? null;
        $row = is_int($id) || (is_string($id) && ctype_digit($id))
            ? $area->services->banco->linha('SELECT duplicata_id, pessoa_a_id, pessoa_b_id FROM pessoa_duplicata WHERE duplicata_id = ?', [(int) $id])
            : null;
        if ($row === null) {
            throw ApiError::forbidden();
        }
        $people = array_map($area->services->pessoas->sobrevivente(...), [(int) $row['pessoa_a_id'], (int) $row['pessoa_b_id']]);
        foreach ($people as $person) {
            $area->services->acesso->exigir(HrArea::user($request), $permission, $person, $area->reach($request));
        }
        sort($people);
        foreach ($area->services->duplicatas->pendentes(HrArea::user($request), $people[0], $area->reach($request))['pares'] as $pair) {
            if ($pair['pessoas'] === $people) {
                return ['id' => (int) $row['duplicata_id'], 'people' => $people, 'signs' => $pair['sinais']];
            }
        }
        throw new ApiError(409, ApiError::OUT_OF_DATE, 'Alguém já decidiu sobre estes dois cadastros. Nada foi feito agora.');
    }

    /** What Duplicatas::comparar() gives, in the page's names and order. */
    private const LINES = [
        'nickname' => 'apelido', 'cpf' => 'cpf', 'emails' => 'e-mails', 'phone' => 'telefone', 'forum_username' => 'usuario do forum', 'company' => 'empresa', 'other_areas' => 'outras areas',
        'education' => 'formacao', 'teams' => 'equipes', 'history' => 'historico', 'signups' => 'inscricoes', 'registrations' => 'cadastro de voluntario', 'created' => 'criado',
    ];

    private static function read(HrArea $area, Request $request): array
    {
        $pair = self::pair($area, $request, Permission::VOLUNTARIO_MANAGE);
        $registrations = $area->registrationsOf($pair['people'], $request);
        [$user, $reach] = [HrArea::user($request), $area->reach($request)];
        ['espera' => $waiting, 'pergunta' => $asks] = $area->services->duplicatas->confirmacao($pair['id']);
        return [
            'id' => $pair['id'], 'signs' => $pair['signs'],
            // The number was typed by one of them, and nobody checked that it is theirs.
            'cpf_not_checked' => in_array('cpf', $pair['signs'], true) && array_filter($pair['people'], static fn(int $person): bool => !$area->services->cpf->identidadeConferida($person)) !== [],
            // Two numbers: they are two people, or one of the numbers is wrong.
            'cpfs_differ' => $area->services->cpf->diferentes(...$pair['people']),
            'waiting' => $waiting === null ? null : [
                'since' => VolunteerArea::moment($waiting['desde']), 'by' => $waiting['por'], 'stays' => $area->services->duplicatas->comparar($waiting['fica'])['codigo'],
                'email' => $waiting['email'], 'state' => self::STATES[$waiting['estado']], 'valid_until' => VolunteerArea::moment($waiting['vale_ate']), 'both_have_accounts' => $waiting['duas_contas'],
            ],
            'may_decide' => array_filter($pair['people'], static fn(int $person): bool => !$area->services->acesso->pode($user, Permission::VOLUNTARIO_APPROVE, $person, $reach)) === [],
            'records' => array_map(static function (int $person) use ($area, $registrations, $asks): array {
                $says = $area->services->duplicatas->comparar($person);
                // "usuario do forum" is what a spreadsheet said. The account that is connected says more.
                $says['telefone'] = Telefone::mostrar($says['telefone']);
                $says['usuario do forum'] = RegistrationView::account($area, $person)['username'] ?? $says['usuario do forum'];
                return [
                    'code' => $says['codigo'], 'names' => explode(' | ', $says['nome']), 'registration_id' => $registrations[$person] ?? null,
                    'has_cpf' => $area->services->cpf->tem($person), 'has_account' => $says['conta ligada'] === 'sim',
                    // If this record stays, the person has to confirm it, by a link to this address.
                    'asks_person' => $asks[$person] ?? null,
                    // Each a list, empty when there is nothing. The CPF is masked.
                    'says' => array_map(static fn(string $field): array => $says[$field] === '' ? [] : explode(' | ', $says[$field]), self::LINES),
                ];
            }, $pair['people']),
        ];
    }

    private static function decide(HrArea $area, Request $request): array
    {
        $decision = match ($request->body['decision'] ?? null) {
            'same' => Duplicatas::MESMA,
            'same_wrong_cpf' => Duplicatas::MESMA_CPF_ERRADO,
            'different' => Duplicatas::DIFERENTE,
            default => throw ApiError::invalidFields(['decision' => 'Diga se é a mesma pessoa.']),
        };
        $stays = $request->body['stays'] ?? null;
        if ($decision !== Duplicatas::DIFERENTE && (!is_string($stays) || $stays === '')) {
            throw ApiError::invalidFields(['stays' => 'Escolha o cadastro que fica.']);
        }
        self::pair($area, $request, Permission::VOLUNTARIO_APPROVE);
        return $area->services->banco->transacao(static function () use ($area, $request, $decision, $stays): array {
            // The people are locked, in the order the service locks them, and
            // the pair is looked at again: a colleague may have been quicker.
            // The service refuses that too, but as something not possible, and
            // the page has to know that what it shows is old.
            $row = $area->services->banco->linha('SELECT pessoa_a_id, pessoa_b_id FROM pessoa_duplicata WHERE duplicata_id = ?', [(int) $request->body['pair']]);
            $area->services->pessoas->travar((int) $row['pessoa_a_id']);
            $area->services->pessoas->travar((int) $row['pessoa_b_id']);
            $pair = self::pair($area, $request, Permission::VOLUNTARIO_APPROVE);
            if ($decision === Duplicatas::MESMA && $area->services->cpf->diferentes(...$pair['people'])) {
                throw ApiError::invalidFields(['decision' => 'Os dois cadastros têm CPF, e os números são diferentes. Se é a mesma pessoa, diga qual número está errado.']);
            }
            [$result] = $area->services->duplicatas->decidir([['par' => $pair['id'], 'decisao' => $decision, 'fica' => (string) $stays]], HrArea::user($request), true);
            if (!$result['feito']) {
                throw new Recusado(Recusado::EM_USO, $result['texto']);
            }
            return ['decision' => $request->body['decision']] + self::result($result);
        });
    }

    private const STATES = [
        ConfirmacaoUniao::SEM_ENDERECO => 'no_address', ConfirmacaoUniao::NA_FILA => 'queued', ConfirmacaoUniao::ENVIADO => 'sent', ConfirmacaoUniao::NAO_FOI => 'not_sent', ConfirmacaoUniao::VENCIDO => 'expired',
    ];

    /** @param array{espera: bool, guardadas: bool} $result of Duplicatas */
    private static function result(array $result): array
    {
        return ['waits_for_person' => $result['espera'], 'kept_answers_deleted' => $result['guardadas']];
    }

    private static function sendAgain(HrArea $area, Request $request): array
    {
        $pair = self::pair($area, $request, Permission::VOLUNTARIO_APPROVE);
        return self::result($area->services->duplicatas->reenviar($pair['id'], HrArea::user($request)));
    }

    private static function correctEmail(HrArea $area, Request $request): array
    {
        $pair = self::pair($area, $request, Permission::VOLUNTARIO_APPROVE);
        $reason = HrArea::requiredText($request, 'reason', 500, 'Escreva o motivo.');
        try {
            return self::result($area->services->duplicatas->corrigirEmail($pair['id'], HrArea::text($request, 'email'), $reason, HrArea::user($request), HrArea::program($request)));
        } catch (RespostasInvalidas $invalid) {
            throw ApiError::invalidFields(['email' => implode(' ', $invalid->erros)]);
        }
    }

    private static function giveUp(HrArea $area, Request $request): array
    {
        $area->services->duplicatas->desistir(self::pair($area, $request, Permission::VOLUNTARIO_APPROVE)['id'], HrArea::user($request));
        return ['given_up' => true];
    }
}
