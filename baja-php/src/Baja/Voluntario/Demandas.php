<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;

/**
 * How many volunteers a round needs, and for what (BAJAAPP-119).
 *
 * A LINE is one person's job on one day, times how many people. The job may be
 * several activities, one after the other: FIN, then DIN, then SPP. Nobody has
 * two lines on one day. In a round of reports a line has no day.
 *
 * WHO. Needs voluntario.demand on EVERY activity of the line, to change it. HR
 * has it on the program. Who leads an activity has it there and below: they
 * edit the lines that are only theirs, and only see a line shared with another
 * activity. Every change is written down.
 */
final class Demandas
{
    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros)
    {
    }

    /**
     * The lines this user may see, by day and hour. Not in pages: they are the round's timetable.
     *
     * @return list<array{demanda_id: int, dia: ?string, inicio: ?string, fim: ?string, horas_proprias: bool, quantidade: int, ocupadas: int, estado: string,
     *         cargo: array{cargo_id: int, codigo: string, nome: string, exato: bool}|null, credencial: array{tipo_credencial_id: int, codigo: string, nome: string}|null,
     *         atividades: list<array{atividade_id: int, codigo: string, nome: string}>, nota: ?string, pode_editar: bool}>
     *         inicio and fim: AAAA-MM-DD HH:MM:SS, the round's normal day when horas_proprias is false. ocupadas: people counted on it now
     * @throws Recusado SEM_PERMISSAO when they may see no activity of the round
     */
    public function listar(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * Creates a line, or changes one ($demandaId).
     *
     * @param array{atividades: int[], quantidade: int, dia?: ?string, inicio?: ?string, fim?: ?string, cargo_id?: ?int, cargo_exato?: bool, tipo_credencial_id?: ?int, nota?: ?string} $dados
     *        the whole line, also when changing it. atividades: atividade_id of this round, in order. dia: AAAA-MM-DD, required in a round people go to.
     *        inicio and fim: "HH:MM", or neither, for the round's normal day. An end that is not after the start is on the next day
     * @return int demanda_id
     * @throws Recusado VALOR_INVALIDO, with what to correct. ESTADO: no hours, and the round has no normal day yet.
     *         EM_USO: people are already counted on it, and more than the quantity would change, or it would be less than they are
     */
    public function salvar(int $rodadaId, ?int $demandaId, array $dados, User $autor): int
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /** No longer needed. It stays on file, and may be opened again. @throws Recusado EM_USO while people are counted on it */
    public function fechar(int $demandaId, User $autor): void
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    public function reabrir(int $demandaId, User $autor): void
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /** @return list<array{antes: ?array, depois: array, quem: ?string, quando: string}> the newest first */
    public function mudancas(int $demandaId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }
}
