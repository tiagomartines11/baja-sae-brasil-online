<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;

/**
 * Who does what, on which day: HR's work on the allocation (BAJAAPP-119).
 *
 * It starts from the places the selection gave, once the result is published.
 * Volunteers see none of it until HR sends it to them (EnviosAlocacao), so HR
 * can change its mind freely here.
 *
 * ONE LINE PER PERSON PER DAY. A line that is full, and an activity that HR
 * keeps the person away from because of a team, are always refused. Anything
 * else that is not right (outside the days they gave, hours that overlap,
 * without the rank or the credential, an answer about teams that nobody
 * evaluated) is refused with CONFIRMAR: show the message, ask, and send again
 * with $mesmoAssim and a reason.
 *
 * Seeing and changing needs voluntario.manage. Everything is refused with
 * ESTADO before the result is published.
 */
final class Alocacoes
{
    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /**
     * The whole round on one page, by day and hour. Not in pages: it is the timetable.
     *
     * @return array{linhas: list<array{demanda_id: int, dia: ?string, inicio: ?string, fim: ?string, atividades: list<array{atividade_id: int, codigo: string, nome: string}>, quantidade: int, faltam: int,
     *             pessoas: list<array{candidatura_id: int, nome: string, apelido: ?string, avisos: string[], impede: bool}>}>,
     *         faltam: list<array{dia: ?string, atividade_id: int, atividade: string, faltam: int}>, pessoas: int, sem_lugar: int}
     *         avisos: what is not right now, in words, also when it became so after they were put there. impede: one of them can no longer be confirmed, so they must be moved.
     *         faltam: places nobody has, by day and activity; a line of two activities counts in both. pessoas: with a place in the round. sem_lugar: of these, on no line
     */
    public function quadro(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('Not written yet.');
    }

    /**
     * Everybody with a place in the round.
     *
     * @param array{texto?: string, livre_em?: string, sem_lugar?: bool} $filtros texto: part of the name; livre_em: a day (AAAA-MM-DD) on which they can come and have no line; sem_lugar: on no line at all
     * @return Pagina each item: candidatura_id, pessoa_id, nome, apelido, telefone, cargo (name), estado (selecionado or confirmado), lugares (demanda_id, dia, inicio, fim, atividades (names), avisos),
     *         livre (days on which they can come, even if only for some hours, and have no line: dia, periodos (inicio, fim, nota))
     */
    public function pessoas(int $rodadaId, array $filtros, User $leitor, int $pagina = 1): Pagina
    {
        throw new \LogicException('Not written yet.');
    }

    /**
     * Who could be put on this line: everybody with a place in the round, no line on that day, and nothing that forbids it. Whoever fits comes first, by experience and preference.
     *
     * @return Pagina each item: candidatura_id, nome, apelido, cargo (name), experiencia (events in these activities), preferencia (their place for it, or null), lugares (how many days they have already), avisos (empty: they fit)
     */
    public function quemPode(int $demandaId, User $leitor, int $pagina = 1): Pagina
    {
        throw new \LogicException('Not written yet.');
    }

    /**
     * @param string $motivo why, when something is in the way
     * @throws Recusado EM_USO: the line is full. ESTADO: no place in the round, or already on a line that day (use mover). VALOR_INVALIDO: an activity they are kept away from, or no reason.
     *         CONFIRMAR: something is not right
     */
    public function colocar(int $candidaturaId, int $demandaId, User $autor, string $motivo = '', bool $mesmoAssim = false): void
    {
        throw new \LogicException('Not written yet.');
    }

    /** Off one line and on another, of any day, or neither happens. @throws Recusado as in colocar() */
    public function mover(int $candidaturaId, int $deDemandaId, int $paraDemandaId, User $autor, string $motivo = '', bool $mesmoAssim = false): void
    {
        throw new \LogicException('Not written yet.');
    }

    /** They keep their place in the round. */
    public function tirar(int $candidaturaId, int $demandaId, User $autor, string $motivo = ''): void
    {
        throw new \LogicException('Not written yet.');
    }

    /** @return list<array{demanda_id: int, dia: ?string, atividades: string[], origem: string, quem: ?string, quando: string, motivo: ?string, tirada_em: ?string, tirada_por: ?string, tirada_motivo: ?string}> every line they were on, oldest first */
    public function mudancas(int $candidaturaId, User $leitor): array
    {
        throw new \LogicException('Not written yet.');
    }

    /**
     * People for the places nobody has. It only suggests, never moves anybody, and only suggests who fits with nothing to confirm. Nothing is saved.
     *
     * @return list<array{candidatura_id: int, nome: string, demanda_id: int, dia: ?string, atividades: string[], experiencia: int, preferencia: ?int}> by day and line, at most one a day for each person
     */
    public function sugerir(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('Not written yet.');
    }

    /**
     * Puts people where HR accepted the suggestion. Each one is checked again: what is no longer possible is left out and named, the others go on.
     *
     * @param list<array{candidatura_id: int, demanda_id: int}> $escolhidas
     * @return array{colocadas: int, recusadas: list<array{candidatura_id: int, demanda_id: int, motivo: string}>}
     */
    public function aceitar(int $rodadaId, array $escolhidas, User $autor): array
    {
        throw new \LogicException('Not written yet.');
    }
}
