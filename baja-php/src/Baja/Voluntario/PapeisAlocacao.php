<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;

/**
 * The roles of the judge area that come with an activity (BAJAAPP-119): who
 * is allocated to Suspensão needs "judge" on its prova.
 *
 * NOTHING IS GIVEN BY ITSELF. An activity may say which role it needs. From
 * that comes a list, and somebody gives or takes away each role with a button.
 * The rules of RoleGranting decide who may: it takes role.grant there, and
 * everything the role can do. "RH de voluntários" cannot give judge roles.
 *
 * WHERE. On the activity's prova or queue, or else on the round's event. A
 * role given here ends with the last day of the event.
 *
 * Only roles given here are ever on the list to take away. One that somebody
 * got in another way is left alone.
 */
final class PapeisAlocacao
{
    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /**
     * The activities of the round with the role each one asks for, and the ones it could.
     *
     * @return list<array{atividade_id: int, nome: string, papel: ?string, onde: ?string, papeis: list<array{codigo: string, nome: string}>}> papel: a role's code. onde: in words. papeis: empty while the round has no event
     */
    public function daRodada(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('Not written yet.');
    }

    /** @param string|null $papel a role's code, one of "papeis" in daRodada(); null: none. Needs voluntario.approve */
    public function definir(int $atividadeId, ?string $papel, User $autor): void
    {
        throw new \LogicException('Not written yet.');
    }

    /**
     * What should be given, and what should be taken away.
     *
     * @return array{dar: list<array{candidatura_id: int, nome: string, atividade_id: int, atividade: string, papel: string, onde: string, ate: ?string, confirmada: bool, impede: ?string}>,
     *         tirar: list<array{grant_id: int, candidatura_id: int, nome: string, papel: string, onde: string, ate: ?string, pode: bool}>}
     *         papel: its name. ate: when it would end. confirmada: did they confirm their activities? impede: in words, why this user cannot give it now; null: they can. pode: may this user take it away?
     */
    public function pendentes(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('Not written yet.');
    }

    /** Creates their login of the judge area when they have none. @throws Recusado SEM_PERMISSAO, ESTADO (no forum account connected, not on the list, event without an end) */
    public function dar(int $candidaturaId, int $atividadeId, User $autor): void
    {
        throw new \LogicException('Not written yet.');
    }

    /** @param int $grantId of "tirar" in pendentes() */
    public function tirar(int $grantId, User $autor): void
    {
        throw new \LogicException('Not written yet.');
    }
}
