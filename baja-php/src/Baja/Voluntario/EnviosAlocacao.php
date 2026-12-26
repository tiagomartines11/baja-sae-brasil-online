<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;

/**
 * Telling people what they will do (BAJAAPP-119). Each time HR sends, the
 * person gets a new version, kept exactly as they read it. They only ever see
 * the newest one, and answer it.
 *
 * WHAT COUNTS AS A CHANGE is what the person reads: day, hours, activities. An
 * activity with mostrar_ao_voluntario off is shown as the nearest one above it
 * that is on, so moving somebody from "Tenda 1" to "Tenda 2" changes nothing
 * for them, and nobody has to confirm again.
 *
 * Seeing needs voluntario.manage. Sending, and writing down an answer that
 * came by telephone, needs voluntario.approve.
 */
final class EnviosAlocacao
{
    /** What HR's list may be filtered by. Nobody is in two of them. */
    public const SITUACOES = ['sem_atividade', 'nunca_enviada', 'mudou', 'nao_pode', 'sem_resposta', 'confirmada'];

    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /**
     * How many people are in each situation.
     *
     * @return array<string, int> by each of SITUACOES. sem_atividade: on no line, and never told otherwise. nunca_enviada: they were told nothing yet. mudou: it is different from what they last read.
     *         The others read the present one, and: nao_pode said that they cannot (they keep the place until HR decides); sem_resposta; confirmada
     */
    public function resumo(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('Not written yet.');
    }

    /**
     * The people, with what sending would change for each: show it before the button.
     *
     * @param string|null $situacao one of SITUACOES; null: everybody
     * @return Pagina each item: candidatura_id, pessoa_id, nome, apelido, telefone, situacao, impressao (for enviar()), agora (what they would read, see MinhaAlocacao::ler()), mudancas (against what they last read: dia, antes, agora, one of them null),
     *         impede (in words, or null: why it cannot be sent), enviada_em, resposta (the newest one to what they last read: resposta, dias, comentario, origem, quando; or null)
     */
    public function previa(int $rodadaId, ?string $situacao, User $leitor, int $pagina = 1): Pagina
    {
        throw new \LogicException('Not written yet.');
    }

    /**
     * Sends to these people, with an e-mail to each. All of them or nobody.
     *
     * @param array<int, string> $quem candidatura_id => the "impressao" HR had on screen
     * @return int how many it was sent to; whoever already read exactly this is left out
     * @throws Recusado DESATUALIZADO: somebody's allocation changed since it was on screen. ESTADO: somebody has no place, was told nothing and has no activity, or is on one they are kept away from. NAO_EXISTE: the text of the e-mail is missing
     */
    public function enviar(int $rodadaId, array $quem, User $autor): int
    {
        throw new \LogicException('Not written yet.');
    }

    /**
     * The person answered by telephone or in person, and HR writes it down.
     *
     * @param string $resposta confirmada or nao_posso
     * @param string[] $dias   AAAA-MM-DD, for nao_posso
     * @param string $comentario required: what they said, and to whom
     */
    public function registrar(int $candidaturaId, string $resposta, array $dias, string $comentario, User $autor): void
    {
        throw new \LogicException('Not written yet.');
    }

    /** @return list<array{numero: int, enviada_em: string, por: ?string, encerrada_em: ?string, dias: array, respostas: list<array{resposta: string, dias: string[], comentario: ?string, origem: string, por: ?string, quando: string}>}> everything one person was told and answered, newest first */
    public function versoes(int $candidaturaId, User $leitor): array
    {
        throw new \LogicException('Not written yet.');
    }
}
