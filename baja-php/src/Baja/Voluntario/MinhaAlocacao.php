<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Alocacao\Conteudo;
use Baja\Voluntario\Alocacao\Retratos;
use Baja\Voluntario\Alocacao\Versoes;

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
    public function __construct(private Banco $banco, private Clock $relogio, private Inscricoes $inscricoes, private Candidaturas $candidaturas, private Versoes $versoes, private Retratos $retratos, private OrientacoesAtividade $orientacoes)
    {
    }

    /**
     * @return array{numero: int, enviada_em: string, mensagem: ?string, mensagens_anteriores: list<array{enviada_em: string, mensagem: string}>, dias: list<array{dia: ?string, inicio: ?string, fim: ?string, atividades: string[], feito: list<array{inicio: string, fim: string, atividades: string[]}>, orientacoes: list<array{atividade: string, whatsapp: ?string, nota: ?string}>}>, mudancas: list<array{dia: ?string, antes: ?array, agora: ?array}>,
     *         resposta: ?string, dias_que_nao_pode: string[], comentario: ?string, respondida_em: ?string, pode_responder: bool}|null null: nothing was sent yet, or they have no place in this part of the event.
     *         dias: one entry a day, the activities in order; dia is null where there are no days (reports); inicio and fim: AAAA-MM-DD HH:MM:SS, null where there are no hours. Empty: they have no activity for now.
     *         feito: what they already did on that day somewhere else, before HR moved them. inicio is then the hour from which they are in the new place. With atividades empty, there is nothing more on that day
     *         orientacoes: the WhatsApp group and the note for who works there that day, as they are now, under the name the person reads; empty when there is neither (see OrientacoesAtividade)
     *         mensagem: what HR wrote to them with this version, or null. mensagens_anteriores: the ones that came with the versions before, newest first: a new version does not take away what they were told
     *         mudancas: against the version before; empty in the first one. resposta: confirmada, nao_posso or null. comentario: their own words; never what HR noted when the answer came by telephone. pode_responder: false once it is over, or when there is nothing to answer
     */
    public function ler(int $candidaturaId, int $pessoaId): ?array
    {
        $this->inscricoes->exigirDona($candidaturaId, $pessoaId);
        $versoes = $this->versoes->de([$candidaturaId])[$candidaturaId] ?? [];
        if ($versoes === []) {
            return null;
        }
        $versao = $versoes[0];
        $resposta = $versao['respostas'][0] ?? null;
        $c = $this->candidatura($candidaturaId);
        return [
            'numero' => $versao['numero'], 'enviada_em' => $versao['criado_em'], 'mensagem' => $versao['mensagem'],
            'mensagens_anteriores' => array_values(array_map(static fn(array $v) => ['enviada_em' => $v['criado_em'], 'mensagem' => $v['mensagem']], array_filter(array_slice($versoes, 1), static fn(array $v) => $v['mensagem'] !== null))),
            'dias' => $this->comOrientacoes($candidaturaId, (int) $c['rodada_id'], $versao['conteudo']),
            'mudancas' => isset($versoes[1]) ? Conteudo::mudancas($versoes[1]['conteudo'], $versao['conteudo']) : [],
            'resposta' => $resposta['resposta'] ?? null, 'dias_que_nao_pode' => $resposta['dias'] ?? [], 'comentario' => ($resposta['origem'] ?? null) === 'pessoa' ? $resposta['comentario'] : null, 'respondida_em' => $resposta['quando'] ?? null,
            'pode_responder' => Versoes::esperaResposta($versao, $c, $this->agora()),
        ];
    }

    /**
     * In short, for the page that lists their sign-ups: is there something to
     * read, and something to answer? Without the days, so it is quick.
     *
     * @return array{enviada_em: string, resposta: ?string, pode_responder: bool, mudou: bool}|null null as in ler(). mudou: a day is not what they had read in the version before
     */
    public function resumo(int $candidaturaId, int $pessoaId): ?array
    {
        $this->inscricoes->exigirDona($candidaturaId, $pessoaId);
        $versoes = $this->versoes->de([$candidaturaId])[$candidaturaId] ?? [];
        return $versoes === [] ? null : [
            'enviada_em' => $versoes[0]['criado_em'], 'resposta' => $versoes[0]['respostas'][0]['resposta'] ?? null,
            'pode_responder' => Versoes::esperaResposta($versoes[0], $this->candidatura($candidaturaId), $this->agora()),
            'mudou' => isset($versoes[1]) && $versoes[1]['impressao'] !== $versoes[0]['impressao'],
        ];
    }

    /**
     * They will be there. It also confirms their place in this part of the event, if they had not done it.
     *
     * @param int $numero the version they had on screen
     * @throws Recusado DESATUALIZADO: a newer one was sent meanwhile. ESTADO: nothing to answer. NAO_EXISTE: not theirs
     */
    public function confirmar(int $candidaturaId, int $pessoaId, int $numero, ?string $comentario = null): void
    {
        $this->responder($candidaturaId, $pessoaId, $numero, Versoes::CONFIRMADA, [], $comentario);
    }

    /**
     * They cannot come on some of the days. HR sees it at once, and decides. They may still confirm later.
     *
     * @param string[] $dias AAAA-MM-DD, one or more of the version; empty where there are no days
     */
    public function naoPosso(int $candidaturaId, int $pessoaId, int $numero, array $dias, ?string $comentario = null): void
    {
        $this->responder($candidaturaId, $pessoaId, $numero, Versoes::NAO_POSSO, $dias, $comentario);
    }

    /**
     * The days as they read them, each with the group and the note of what they do.
     *
     * Where they really are comes from what was sent. The exception: HR moved them from Tenda 1 to Tenda 2, which they read as "Segurança" all the same. That changes nothing for
     * them, so nothing new is ever sent, and the group they need is the one of Tenda 2. So a day that reads the same as it would now is taken from now.
     *
     * @param list<array<string, mixed>> $enviado the content of the version they read
     */
    private function comOrientacoes(int $candidaturaId, int $rodadaId, array $enviado): array
    {
        $valem = $this->orientacoes->queValem($rodadaId);
        if (array_filter($valem, static fn(array $v) => $v['whatsapp'] !== null || $v['nota'] !== null) === []) {
            return array_map(static fn(array $d) => $d + ['orientacoes' => []], Conteudo::paraLer($enviado));
        }
        $agora = array_column($this->retratos->de((array) AcessoRodada::ler($this->banco, $rodadaId))->conteudo($candidaturaId), null, 'dia');
        $dias = [];
        foreach (Conteudo::paraLer($enviado) as $i => $dia) {
            $hoje = $agora[$dia['dia']] ?? null;
            $certo = $hoje !== null && Conteudo::impressao([$hoje]) === Conteudo::impressao([$enviado[$i]]) ? $hoje : $enviado[$i];
            $orientacoes = [];
            foreach ($certo['atividades'] as $a) {
                foreach ($a['onde'] ?? [$a['id']] as $id) { // Versions sent before this existed only have what they read.
                    $o = ['atividade' => $a['nome']] + ($valem[$id] ?? ['whatsapp' => null, 'nota' => null]);
                    if (($o['whatsapp'] !== null || $o['nota'] !== null) && !in_array($o, $orientacoes, true)) {
                        $orientacoes[] = $o;
                    }
                }
            }
            $dias[] = $dia + ['orientacoes' => $orientacoes];
        }
        return $dias;
    }

    private function responder(int $candidaturaId, int $pessoaId, int $numero, string $resposta, array $dias, ?string $comentario): void
    {
        $this->inscricoes->exigirDona($candidaturaId, $pessoaId);
        $this->banco->transacao(fn() => $this->versoes->registrar($this->candidaturas, $candidaturaId, $numero, $resposta, $dias, $comentario, null, $this->agora()), concorrida: true);
    }

    /** @return array{estado: string, rodada_id: int|string, fim: string} fim: the last day of its round */
    private function candidatura(int $candidaturaId): array
    {
        return (array) $this->banco->linha('SELECT c.estado, c.rodada_id, r.fim FROM voluntario_candidatura c JOIN voluntario_rodada r USING (rodada_id) WHERE c.candidatura_id = ?', [$candidaturaId]);
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
