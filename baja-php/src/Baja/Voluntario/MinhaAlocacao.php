<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;

/**
 * "What do I do at the event, and when?", for the volunteer's own page
 * (BAJAAPP-119). It shows the last version HR sent, and takes the answer.
 *
 * "NÃO POSSO" is about days: they keep their place until HR decides. Leaving
 * the event is another button (Inscricoes::desistir), and the page should
 * offer both, apart.
 *
 * Every function takes the person who is signed in. A sign-up that is not
 * theirs is answered like one that does not exist.
 */
final class MinhaAlocacao
{
    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /**
     * @return array{numero: int, enviada_em: string, dias: list<array{dia: ?string, inicio: ?string, fim: ?string, atividades: string[]}>, mudancas: list<array{dia: ?string, antes: ?array, agora: ?array}>,
     *         resposta: ?string, dias_que_nao_pode: string[], comentario: ?string, respondida_em: ?string, pode_responder: bool}|null null: nothing was sent yet, or they have no place in this part of the event.
     *         dias: one entry a day, the activities in order; dia is null where there are no days (reports); inicio and fim: AAAA-MM-DD HH:MM:SS, null where there are no hours. Empty: they have no activity for now.
     *         mudancas: against the version before; empty in the first one. resposta: confirmada, nao_posso or null. pode_responder: false once it is over, or when there is nothing to answer
     */
    public function ler(int $candidaturaId, int $pessoaId): ?array
    {
        throw new \LogicException('Not written yet.');
    }

    /**
     * They will be there. It also confirms their place in this part of the event, if they had not done it.
     *
     * @param int $numero the version they had on screen
     * @throws Recusado DESATUALIZADO: a newer one was sent meanwhile. ESTADO: nothing to answer. NAO_EXISTE: not theirs
     */
    public function confirmar(int $candidaturaId, int $pessoaId, int $numero, ?string $comentario = null): void
    {
        throw new \LogicException('Not written yet.');
    }

    /**
     * They cannot come on some of the days. HR sees it at once, and decides. They may still confirm later.
     *
     * @param string[] $dias AAAA-MM-DD, one or more of the version; empty where there are no days
     */
    public function naoPosso(int $candidaturaId, int $pessoaId, int $numero, array $dias, ?string $comentario = null): void
    {
        throw new \LogicException('Not written yet.');
    }
}
