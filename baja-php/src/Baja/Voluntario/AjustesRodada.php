<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;

/**
 * What HR sets in a round before the selection (BAJAAPP-119): the hours of a
 * normal day, the limit of people, how many must approve. Each change is
 * written down in voluntario_rodada_mudanca, with who and when.
 *
 * THE NORMAL DAY is what a demand line without hours means. It is always read
 * as it is now, so changing it changes all those lines at once. A line with
 * hours of its own keeps them. There is no default anywhere: until HR sets
 * it, a line without hours is refused.
 *
 * Any change here is a change of what the selection reads: approvals given
 * before it no longer count (Selecoes).
 *
 * Seeing and changing needs voluntario.manage. Changing the hours after the
 * result is published, or how many must approve, needs voluntario.approve.
 */
final class AjustesRodada
{
    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /**
     * @return array{rodada_id: int, codigo: string, nome: string, conclusao: string, inicio: string, fim: string, evento_id: ?string, publicada_em: ?string,
     *         horas: array{inicio: string, fim: string}|null, limite_pessoas: ?int, aprovacoes_necessarias: int, linhas_sem_horas: int, pode_mudar_horas: bool,
     *         mudancas: list<array{campo: string, de: ?string, para: ?string, quem: ?string, quando: string}>}
     *         horas: "HH:MM", null while HR has not set them. linhas_sem_horas: demand lines that use them. mudancas: the newest first
     */
    public function ler(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * Sets the hours of a normal day, or clears them (both null).
     *
     * @param string|null $inicio "HH:MM"
     * @param string|null $fim    "HH:MM", after the start, on the same day
     * @return array{linhas: int, pessoas_fora: int} how many demand lines this changed, and how many people already counted on them cannot work all of the new hours
     * @throws Recusado EM_USO: cleared while a line depends on them. SEM_PERMISSAO: published, and without voluntario.approve
     */
    public function mudarHoras(int $rodadaId, ?string $inicio, ?string $fim, User $autor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /** How many people the round takes. The places kept for newcomers are a share of it, so a selection needs it. */
    public function mudarLimite(int $rodadaId, int $pessoas, User $autor): void
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /** How many different people must approve a selection. Needs voluntario.approve. */
    public function mudarAprovacoes(int $rodadaId, int $quantas, User $autor): void
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }
}
