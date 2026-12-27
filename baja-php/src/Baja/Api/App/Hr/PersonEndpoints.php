<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\StricterLimit;
use Baja\Pessoa\Banco;
use Baja\Pessoa\ContaForum;
use Baja\Pessoa\MesmaPessoa;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Permission\Permission;

/**
 * What HR does on a person's record, besides deciding about the registration.
 * Under /api/app/manage/volunteers/registration/, all with ?prog= and the
 * number of the registration in the body:
 *
 *     POST read-cpf               the full CPF
 *     POST read-answers           the sensitive answers of one sign-up
 *     POST read-standing-reason   why the standing changed
 *     POST check-identity         a document was compared with the record
 *     POST check-name             the name changed after that: does the check still hold?
 *     POST remove-photo           the photo is not suitable. The person reads why, and sends another
 *     POST mistake-is-right       they said something in their history is wrong, and it is right
 *     POST find-account           is there a forum account with this username?
 *     POST connect-account
 *     POST disconnect-account
 *
 * THE ACCOUNT IS FOR WHO APPROVES (voluntario.approve), also to look for one:
 * whoever has the account reads that person's "Meu perfil". The service also
 * deletes the diet they had kept, in case it is the wrong account. Checking the
 * identity gives nobody anything, so voluntario.manage does.
 *
 * READING IS A POST TOO. The first three write down who read what and why
 * (pessoa_acesso_restrito), and the purpose is typed by a person, so it does
 * not belong in an address. The last two of them are on the person's page, so
 * they need voluntario.manage as well.
 */
final class PersonEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $one = static fn(string $path, Permission $permission, \Closure $handler, ?StricterLimit $limit = null): Endpoint => new Endpoint(
            'POST',
            RegistrationEndpoints::PATH . "/registration/$path",
            Access::permission($permission),
            HrArea::handler($handler),
            Place::programa(),
            limit: $limit
        );
        // Enough for a day at the accreditation desk; not for copying everybody's.
        $restricted = new StricterLimit('hr-restricted', perAccount: 120, perAddress: 600);
        return [
            $one('read-cpf', Permission::VOLUNTARIO_READ_CPF, self::readCpf(...), $restricted),
            $one('read-answers', Permission::VOLUNTARIO_READ_SENSITIVE, self::readAnswers(...), $restricted),
            $one('read-standing-reason', Permission::VOLUNTARIO_READ_SENSITIVE, self::readStandingReason(...), $restricted),
            // It says whether a CPF is this person's: a machine could try them all.
            $one('check-identity', Permission::VOLUNTARIO_MANAGE, self::checkIdentity(...), new StricterLimit('hr-identity', perAccount: 200, perAddress: 1000)),
            $one('check-name', Permission::VOLUNTARIO_APPROVE, self::checkName(...)),
            $one('remove-photo', Permission::VOLUNTARIO_APPROVE, self::removePhoto(...)),
            $one('mistake-is-right', Permission::VOLUNTARIO_MANAGE, self::mistakeIsRight(...)),
            $one('find-account', Permission::VOLUNTARIO_APPROVE, self::findAccount(...)),
            $one('connect-account', Permission::VOLUNTARIO_APPROVE, self::connectAccount(...)),
            $one('disconnect-account', Permission::VOLUNTARIO_APPROVE, self::disconnectAccount(...)),
        ];
    }

    private static function purpose(Request $request): string
    {
        return HrArea::requiredText($request, 'purpose', 120, 'Diga para que você precisa ver isto.');
    }

    private static function readCpf(HrArea $area, Request $request): array
    {
        $purpose = self::purpose($request);
        $registration = $area->registration($request, Permission::VOLUNTARIO_READ_CPF);
        return ['cpf' => $area->services->cpf->ler($registration['person'], HrArea::user($request), $purpose)];
    }

    /**
     * What they cannot eat, for example. Only of somebody with a place, once
     * the result is out: the service refuses the rest. The sign-up has to be
     * one of this person's: any other answers like one that does not exist.
     */
    private static function readAnswers(HrArea $area, Request $request): array
    {
        $purpose = self::purpose($request);
        $registration = $area->registration($request, Permission::VOLUNTARIO_READ_SENSITIVE);
        $signup = $request->body['signup'] ?? null;
        $theirs = array_column($area->services->analiseInscricoes->daPessoa($registration['person'], HrArea::program($request), HrArea::user($request)), 'inscricao_id');
        if (!in_array($signup, $theirs, true)) {
            throw ApiError::forbidden();
        }
        return ['answers' => array_map(
            static fn(array $a): array => ['question' => $a['enunciado'], 'answer' => self::inWords($a['valor']), 'is_confirmed' => $a['confirmada']],
            $area->services->envios->lerSigilosasDaInscricao($signup, HrArea::user($request), $purpose)
        )];
    }

    /** Sensitive questions are texts or choices; a choice comes as its options. */
    private static function inWords(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'Sim' : 'Não',
            is_array($value) => implode(', ', array_map(static fn(mixed $o): string => is_array($o) ? (string) ($o['rotulo'] ?? '') : (string) $o, array_is_list($value) ? $value : [$value])),
            default => (string) $value,
        };
    }

    /** The registration, a sign-up and a place stay as they are. "photo" is the one that was on the screen. */
    private static function removePhoto(HrArea $area, Request $request): array
    {
        $reason = HrArea::requiredText($request, 'reason', 500, 'Escreva o motivo. A pessoa vai ler.');
        $person = $area->registration($request, Permission::VOLUNTARIO_APPROVE)['person'];
        if ($area->services->fotos->ler($person)['codigo'] !== ($request->body['photo'] ?? null)) {
            throw new ApiError(409, ApiError::OUT_OF_DATE, 'A foto mudou enquanto a página estava aberta. Nada foi feito. Olhe a de agora.');
        }
        $area->services->fotos->remover($person, $reason, HrArea::user($request));
        return ['photo' => RegistrationView::photo($area, $person, HrArea::program($request))];
    }

    private static function readStandingReason(HrArea $area, Request $request): array
    {
        $purpose = self::purpose($request);
        $registration = $area->registration($request, Permission::VOLUNTARIO_READ_SENSITIVE);
        $standing = $area->services->analiseCadastros->situacao($registration['person'], HrArea::program($request), HrArea::user($request)) ?? throw ApiError::forbidden();
        return ['reason' => $area->services->ficha->lerMotivoDaSituacao((int) $standing['situacao_id'], HrArea::user($request), $purpose)];
    }

    /**
     * HR has a document in front of them, and types its CPF. It only counts
     * as checked when that is the number on file, so nobody has to be allowed
     * to read CPFs to do this.
     */
    private static function checkIdentity(HrArea $area, Request $request): array
    {
        $registration = $area->registration($request);
        $means = HrArea::text($request, 'means');
        if (!in_array($means, ['gov.br', 'e-cpf', 'presencial'], true)) {
            throw ApiError::invalidFields(['means' => 'Escolha como você conferiu.']);
        }
        try {
            $same = $area->services->mesmaPessoa->conferir($registration['person'], HrArea::text($request, 'cpf'));
        } catch (Recusado $refused) {
            throw $refused->motivo === Recusado::CPF_INVALIDO ? ApiError::invalidFields(['cpf' => 'Este número não é um CPF. Confira os dígitos.']) : $refused;
        }
        if ($same !== MesmaPessoa::MESMA) {
            throw ApiError::invalidFields(['cpf' => $area->services->cpf->tem($registration['person'])
                ? 'Não é o CPF que está neste cadastro. Confira os dígitos e a pessoa.'
                : 'Este cadastro ainda não tem CPF. Peça à pessoa que o informe no cadastro dela.']);
        }
        $area->services->cpf->conferirIdentidade($registration['person'], $means, (int) HrArea::user($request)->getUserId());
        return ['identity_checked' => true];
    }

    /** "name" is the new one, as the page showed it: they may have changed it again meanwhile. */
    private static function checkName(HrArea $area, Request $request): array
    {
        $registration = $area->registration($request, Permission::VOLUNTARIO_APPROVE);
        $name = HrArea::requiredText($request, 'name', 200, 'Falta dizer qual nome estava na tela.');
        $keepsCheck = $request->body['keeps_check'] ?? null;
        if (!is_bool($keepsCheck)) {
            throw ApiError::invalidFields(['keeps_check' => 'Diga se a identidade continua conferida.']);
        }
        $area->services->banco->transacao(static function () use ($area, $registration, $request, $name, $keepsCheck): void {
            $area->services->pessoas->travar($registration['person']);
            $change = $area->services->analiseCadastros->ler($registration['id'], HrArea::user($request))['nome_mudou'];
            if ($change !== null && $change['depois'] !== $name) {
                throw new ApiError(409, ApiError::OUT_OF_DATE, 'A pessoa mudou o nome de novo. Confira o nome novo antes de decidir.');
            }
            $area->services->analiseCadastros->conferirNome($registration['person'], $keepsCheck, HrArea::user($request));
        });
        return ['identity_checked' => $keepsCheck];
    }

    /** The mistake has to be about this person's history: any other answers like one that does not exist. */
    private static function mistakeIsRight(HrArea $area, Request $request): array
    {
        $registration = $area->registration($request);
        $history = $area->services->analiseCadastros->ler($registration['id'], HrArea::user($request))['historico'];
        $theirs = array_column(array_filter(array_column($history, 'apontamento')), 'apontamento_id');
        $mistake = $request->body['mistake'] ?? null;
        if (!in_array($mistake, $theirs, true)) {
            throw new ApiError(409, ApiError::OUT_OF_DATE, 'Alguém já respondeu, ou o histórico mudou.');
        }
        $area->services->historicoProprio->responder($mistake, false, HrArea::user($request));
        return ['answered' => true];
    }

    // ---- The forum account -------------------------------------------------

    /** Before connecting: is this the account HR means? The account's address is not shown, only whether we know it. */
    private static function findAccount(HrArea $area, Request $request): array
    {
        $registration = $area->registration($request, Permission::VOLUNTARIO_APPROVE);
        $account = self::accountNamed($area, $request);
        $ours = $area->services->banco->coluna(
            'SELECT email FROM pessoa_email WHERE pessoa_id IN (' . Banco::marcas($records = $area->services->pessoas->registros($registration['person'])) . ')',
            $records
        );
        return [
            'username' => $account->usuario, 'created_on' => $account->criadaEm,
            'has_known_email' => in_array(Pessoas::email($account->email), $ours, true),
            'is_taken' => $area->services->pessoas->porConta($account->id) !== null,
        ];
    }

    private static function connectAccount(HrArea $area, Request $request): array
    {
        $registration = $area->registration($request, Permission::VOLUNTARIO_APPROVE);
        $reason = HrArea::requiredText($request, 'reason', 500, 'Escreva o motivo.');
        $account = self::accountNamed($area, $request);
        $area->services->contas->conectar($registration['person'], $account, $reason, HrArea::user($request), HrArea::program($request));
        return ['username' => $account->usuario];
    }

    private static function disconnectAccount(HrArea $area, Request $request): array
    {
        $registration = $area->registration($request, Permission::VOLUNTARIO_APPROVE);
        $area->services->contas->desconectar($registration['person'], HrArea::requiredText($request, 'reason', 500, 'Escreva o motivo.'), HrArea::user($request));
        return ['username' => null];
    }

    private static function accountNamed(HrArea $area, Request $request): ContaForum
    {
        $username = HrArea::requiredText($request, 'username', 255, 'Escreva o nome de usuário do fórum.');
        $id = ($area->accountNamed)($username);
        return ($id === null ? null : $area->services->forum->buscar($id)) ?? throw ApiError::invalidFields(['username' => 'Nenhuma conta ativa do fórum tem este nome de usuário.']);
    }
}
