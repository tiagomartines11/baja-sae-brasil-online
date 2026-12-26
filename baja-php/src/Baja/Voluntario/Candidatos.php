<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Email\Fila;

/**
 * HR decides about one candidate at a time, outside a run (BAJAAPP-119):
 * refusing somebody, and calling from the waitlist, which is used until the
 * event ends.
 *
 * Seeing needs voluntario.manage, deciding voluntario.approve.
 */
final class Candidatos
{
    /** The states HR may put somebody in with decidir(). A place is only given by a selection or by chamar(). */
    public const DECISOES = [EstadoCandidatura::RECUSADO, EstadoCandidatura::DESISTIU, EstadoCandidatura::LISTA_DE_ESPERA, EstadoCandidatura::CONFIRMADO, EstadoCandidatura::INSCRITO];

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private Candidaturas $candidaturas, private Fila $fila)
    {
    }

    /**
     * The open places: demand lines with fewer people than they need.
     *
     * @return list<array{demanda_id: int, dia: ?string, inicio: ?string, fim: ?string, atividades: string[], quantidade: int, faltam: int, cabem: int}> cabem: people on the waitlist who fit
     */
    public function vagas(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * Who on the waitlist fits this place: they can work then, have the rank and the credential, and are not on another line that day. In the order of the selection.
     *
     * @return Pagina each item: candidatura_id, pessoa_id, nome, apelido, telefone, ordem (null: signed up after the selection), cargo, experiencia (events in these activities),
     *         preferencia (their place for it, or null), outros_lugares (other open lines they fit: demanda_id, dia, atividades), avisos (in words: registration not approved, CPF on another record...)
     */
    public function quemCabe(int $demandaId, User $leitor, int $pagina = 1): Pagina
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * Calls somebody from the waitlist, after the result was published. They read "Selecionado" and get the e-mail at once, and the round is not published again.
     *
     * @param int[] $demandaIds the lines they are counted on, one a day at most; empty: a place with no line yet
     * @throws Recusado ESTADO: not published yet, not on the waitlist, registration not approved, or the round is full. EM_USO: that place was taken meanwhile. VALOR_INVALIDO: they do not fit it
     */
    public function chamar(int $candidaturaId, array $demandaIds, string $motivo, User $autor): void
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * Any other decision, one person at a time. RECUSADO: HR does not want them at the event; the reason is never shown to them. DESISTIU: they told HR that they
     * are not coming. CONFIRMADO: they told HR that they are. LISTA_DE_ESPERA: takes the place back. INSCRITO: undoes a refusal or a withdrawal.
     *
     * @throws Recusado ESTADO when that is not possible from the state they are in
     */
    public function decidir(int $candidaturaId, EstadoCandidatura $para, string $motivo, User $autor): void
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /** @return list<array{de: ?string, para: string, origem: string, motivo: ?string, quem: ?string, quando: string}> everything that happened to a candidate, oldest first */
    public function mudancas(int $candidaturaId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * Who is counted on an activity and on those below it. For HR, and for who leads it (voluntario.demand there). Empty until the result is published.
     *
     * @return Pagina each item: candidatura_id, nome, apelido, telefone, estado, cargo, lugares (demanda_id, dia, inicio, fim, atividades)
     */
    public function daAtividade(int $atividadeId, User $leitor, int $pagina = 1): Pagina
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }
}
