<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;

/** The question every service about a round asks first: may this user do this here? (BAJAAPP-119) */
final class AcessoRodada
{
    /**
     * @param Permission $permissao a function that only reads says VOLUNTARIO_READ. The default is the stricter one, for whoever forgets
     * @param bool $travar locks the round until the transaction ends: whoever changes what the selection reads, and whoever approves it, take turns
     * @return array<string, mixed> the round's row, with programa_id and campanha (its code)
     * @throws Recusado SEM_PERMISSAO, with the same words when the round does not exist
     */
    public static function exigir(Banco $banco, int $rodadaId, ?User $usuario, Permission $permissao = Permission::VOLUNTARIO_MANAGE, bool $travar = false): array
    {
        $r = self::ler($banco, $rodadaId, $travar);
        if ($r === null || !self::pode($r, $usuario, $permissao)) {
            throw self::recusar();
        }
        return $r;
    }

    public static function pode(array $rodada, ?User $usuario, Permission $permissao): bool
    {
        return Authorization::can($usuario, $permissao, ScopeNode::programa((string) $rodada['programa_id']));
    }

    /**
     * Without asking who wants it: only for code that asks something else.
     *
     * TO CHANGE SOMETHING, $travar: two people of HR then take turns. It must be the FIRST query of the transaction. From its first ordinary
     * SELECT on, a transaction sees the database as it was at that moment. One that looked something up and then waited here would not see
     * what the other person did, and both would give away the last place. So look up which round it is before the transaction begins.
     */
    public static function ler(Banco $banco, int $rodadaId, bool $travar = false): ?array
    {
        return $banco->linha(
            'SELECT r.*, c.programa_id, c.codigo AS campanha, c.nome AS campanha_nome, c.estado AS campanha_estado FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE r.rodada_id = ?' . ($travar ? ' FOR UPDATE' : ''),
            [$rodadaId]
        );
    }

    public static function recusar(): Recusado
    {
        return new Recusado(Recusado::SEM_PERMISSAO, 'Você não pode fazer isso nesta rodada, ou ela não existe.');
    }
}
