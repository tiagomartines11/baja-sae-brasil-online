<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Alocacao\Conteudo;
use Baja\Voluntario\Alocacao\Retrato;
use Baja\Voluntario\Alocacao\Retratos;
use Baja\Voluntario\Alocacao\Versoes;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;

/**
 * Telling people what they will do (BAJAAPP-119). Each time HR sends, the
 * person gets a new version, kept exactly as they read it. They only ever see
 * the newest one, and answer it.
 *
 * WHAT COUNTS AS A CHANGE is what the person reads: day, hours, activities. So
 * moving somebody from "Tenda 1" to "Tenda 2" is one, and so is another name for
 * Tenda 1: they are told. With the same day, hours and activity at the top
 * (Segurança), what they had answered stays, and they do not confirm again.
 *
 * Seeing needs voluntario.manage. Sending, and writing down an answer that
 * came by telephone, needs voluntario.approve.
 */
final class EnviosAlocacao
{
    /** What HR's list may be filtered by. Nobody is in two of them. */
    public const SITUACOES = ['sem_atividade', 'nunca_enviada', 'mudou', 'nao_pode', 'sem_resposta', 'confirmada'];
    /** Also a filter, beside the situation: what they last read, if anything, is not what they have now. */
    public const POR_AVISAR = 'por_avisar';
    /** HR's page, in the app: who has to be told. */
    public const PAGINA = '/gestao/voluntarios/selecao/alocacao/avisos';

    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Candidaturas $candidaturas,
        private Itens $itens,
        private Fila $fila,
        private Retratos $retratos,
        private Versoes $versoes,
    ) {
    }

    /**
     * How many people are in each situation.
     *
     * @return array<string, int> by each of SITUACOES, and por_avisar and avisadas, which count across them. por_avisar: they have to be told something, also whoever is in nao_pode. avisadas: they were sent something at least once.
     * sem_atividade: on no line, and what they last read says nothing else. nunca_enviada: they were told nothing yet. mudou: it is different from what they last read.
     *         nao_pode: they said that they cannot on a day they still have (they keep the place until HR decides). The others read the present one: sem_resposta, or confirmada
     */
    public function resumo(int $rodadaId, User $leitor): array
    {
        $conta = array_fill_keys([...self::SITUACOES, self::POR_AVISAR, 'avisadas'], 0);
        foreach ($this->situacoes(AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ)) as $p) {
            $conta[$p['situacao']]++;
            $conta[self::POR_AVISAR] += (int) $p['por_avisar'];
            $conta['avisadas'] += (int) ($p['versao'] !== null);
        }
        return $conta;
    }

    /**
     * The people, with what sending would change for each: show it before the button.
     *
     * @param string|null $situacao one of SITUACOES, or POR_AVISAR; null: everybody
     * @return Pagina each item: candidatura_id, pessoa_id, nome, apelido, telefone, foto, situacao, por_avisar, impressao (for enviar()), agora (what they would read, see MinhaAlocacao::ler()), mudancas (against what they last read: dia, antes, agora, one of them null),
     *         impede (in words, or null: why it cannot be sent), enviada_em, resposta (the newest one to what they last read: resposta, dias, comentario, origem, quando; or null),
     *         email (what became of the last message about it: see Fila::ultimos(); null: none was sent)
     */
    public function previa(int $rodadaId, ?string $situacao, User $leitor, int $pagina = 1): Pagina
    {
        if ($situacao !== null && !in_array($situacao, [...self::SITUACOES, self::POR_AVISAR], true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Situação desconhecida.');
        }
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        $retrato = $this->retratos->de($r);
        $lista = array_values(array_filter($this->situacoes($r, $retrato), static fn(array $p) => $situacao === null || ($situacao === self::POR_AVISAR ? $p['por_avisar'] : $p['situacao'] === $situacao)));
        $pagina = max(1, $pagina);
        $daPagina = array_slice($lista, ($pagina - 1) * Pagina::POR_PAGINA, Pagina::POR_PAGINA);
        $emails = $this->fila->ultimos(Modelos::ALOCACAO, array_column($daPagina, 'candidatura_id'));
        return new Pagina(array_map(static function (array $p) use ($retrato, $emails): array {
            $versao = $p['versao'];
            return array_diff_key($p, ['versao' => 0, 'papel' => 0, 'cargo' => 0, 'estado' => 0]) + [
                'impressao' => Conteudo::impressao($p['conteudo']), 'agora' => Conteudo::paraLer($p['conteudo']),
                'mudancas' => $versao === null ? [] : Conteudo::mudancas($versao['conteudo'], $p['conteudo']),
                'impede' => self::impede($p, $retrato), 'enviada_em' => $versao['criado_em'] ?? null, 'resposta' => $versao['respostas'][0] ?? null,
                'email' => $versao === null ? null : $emails[$p['candidatura_id']] ?? null,
            ];
        }, $daPagina), count($lista), $pagina);
    }

    /**
     * Sends to these people, with an e-mail to each. All of them or nobody.
     *
     * @param array<int, string> $quem candidatura_id => the "impressao" HR had on screen
     * @param string|null $mensagem HR's words to the person, the same for everybody it is sent to: on their page and in the e-mail. Whoever is left out does not get it
     * @return int how many it was sent to; whoever already read exactly this is left out
     * @throws Recusado DESATUALIZADO: somebody's allocation changed since it was on screen. ESTADO: somebody has no place, was told nothing and has no activity, or is on one they are kept away from. NAO_EXISTE: the text of the e-mail is missing
     */
    public function enviar(int $rodadaId, array $quem, User $autor, ?string $mensagem = null): int
    {
        $mensagem = Versoes::mensagem($mensagem);
        return $this->banco->transacao(function () use ($rodadaId, $quem, $autor, $mensagem): int {
            $r = AcessoRodada::exigir($this->banco, $rodadaId, $autor, Permission::VOLUNTARIO_APPROVE, travar: true);
            $retrato = $this->retratos->de($r);
            $pessoas = array_column($this->situacoes($r, $retrato), null, 'candidatura_id');
            $mandar = [];
            foreach ($quem as $id => $impressao) {
                $p = $pessoas[$id] ?? throw new Recusado(Recusado::ESTADO, 'Uma destas pessoas não tem mais lugar nesta rodada. Veja a lista de novo.');
                if ($impressao !== Conteudo::impressao($p['conteudo'])) {
                    throw new Recusado(Recusado::DESATUALIZADO, 'A alocação de uma destas pessoas mudou enquanto você conferia. Veja a lista de novo antes de enviar.');
                }
                $impede = self::impede($p, $retrato);
                if ($impede !== null) {
                    throw new Recusado(Recusado::ESTADO, "Uma das pessoas não pode receber. $impede");
                }
                if ($p['por_avisar']) {
                    $mandar[$id] = $p['pessoa_id'];
                }
            }
            $this->mandar($r, $retrato, $mandar, array_fill_keys(array_keys($mandar), $mensagem), $autor);
            return count($mandar);
        });
    }

    /**
     * What each of these people has to be told, after a change that HR is making (Alocacoes). It does not ask who wants it.
     *
     * @param int[] $candidaturaIds with a place in the round
     * @return array<int, array{versao: ?array<string, mixed>, por_avisar: bool, impede: ?string}> versao: what they last read. impede: in words, why it cannot be sent; null also when there is nothing to send
     */
    public function comoEstao(Retrato $retrato, array $candidaturaIds): array
    {
        $versoes = $this->versoes->de($candidaturaIds);
        $como = [];
        foreach ($candidaturaIds as $id) {
            $p = ['candidatura_id' => $id, 'conteudo' => $retrato->conteudo($id), 'versao' => $versoes[$id][0] ?? null];
            $porAvisar = self::porAvisar($p['conteudo'], $p['versao']);
            $como[$id] = ['versao' => $p['versao'], 'por_avisar' => $porAvisar, 'impede' => $porAvisar ? self::impede($p, $retrato) : null];
        }
        return $como;
    }

    /**
     * Writes the new versions and puts the e-mails in the queue. Inside the caller's transaction, which already checked everything.
     *
     * @param array<int, int> $pessoas candidatura_id => pessoa_id
     * @param array<int, ?string> $mensagens candidatura_id => what goes to them with it, from Versoes::mensagem(); whoever is not here gets none
     * @throws Recusado NAO_EXISTE: the text of the e-mail is missing
     */
    public function mandar(array $rodada, Retrato $retrato, array $pessoas, array $mensagens, User $autor): void
    {
        $emails = [];
        $antes = $this->versoes->de(array_keys($pessoas));
        foreach ($pessoas as $id => $pessoaId) {
            $envio = $this->versoes->enviar($id, $retrato->conteudo($id), $mensagens[$id] ?? null, $autor->getUserId(), $this->agora());
            $lida = $antes[$id][0] ?? null;
            if ($lida === null || !$retrato->mesmoCompromisso($id, $lida['conteudo']) || !$this->versoes->manterResposta($lida['envio_id'], $envio)) {
                $this->itens->darPrazo((int) $rodada['rodada_id'], $id, $autor->getUserId(), 'alocacao');
            }
            $emails["alocacao:$envio"] = ['pessoa_id' => $pessoaId, 'candidatura_id' => $id];
        }
        $this->fila->colocarVarios(Modelos::ALOCACAO, (string) $rodada['programa_id'], (int) $rodada['campanha_id'], $emails);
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
        $rodadaId = $this->rodadaDa($candidaturaId);
        $this->banco->transacao(function () use ($rodadaId, $candidaturaId, $resposta, $dias, $comentario, $autor): void {
            AcessoRodada::exigir($this->banco, $rodadaId, $autor, Permission::VOLUNTARIO_APPROVE, travar: true);
            if (trim($comentario) === '') {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'Escreva o que a pessoa disse, e a quem.');
            }
            $this->versoes->registrar($this->candidaturas, $candidaturaId, null, $resposta, $dias, $comentario, $autor->getUserId(), $this->agora());
        });
    }

    /** @return list<array{numero: int, enviada_em: string, por: ?string, encerrada_em: ?string, mensagem: ?string, dias: array, respostas: list<array{resposta: string, dias: string[], comentario: ?string, origem: string, por: ?string, quando: string}>}> everything one person was told and answered, newest first */
    public function versoes(int $candidaturaId, User $leitor): array
    {
        AcessoRodada::exigir($this->banco, $this->rodadaDa($candidaturaId), $leitor);
        return array_map(static fn(array $v) => [
            'numero' => $v['numero'], 'enviada_em' => $v['criado_em'], 'por' => $v['por'], 'encerrada_em' => $v['encerrado_em'], 'mensagem' => $v['mensagem'], 'dias' => Conteudo::paraLer($v['conteudo']), 'respostas' => $v['respostas'],
        ], $this->versoes->de([$candidaturaId], encerradas: true)[$candidaturaId] ?? []);
    }

    /**
     * Everybody with a place in the round, with what they would read now and what they last read.
     *
     * @return list<array<string, mixed>> as Retratos::gente(), and situacao, por_avisar, conteudo, versao (see Versoes::de(), or null)
     */
    private function situacoes(array $rodada, ?Retrato $retrato = null): array
    {
        $retrato ??= $this->retratos->de($rodada);
        $gente = array_filter($rodada['resultado_publicado_em'] === null ? [] : $this->retratos->gente($rodada), static fn(array $p) => in_array(EstadoCandidatura::from($p['estado']), EstadoCandidatura::COM_LUGAR, true));
        $versoes = $this->versoes->de(array_keys($gente));
        return array_values(array_map(static function (array $p) use ($retrato, $versoes): array {
            $conteudo = $retrato->conteudo($p['candidatura_id']);
            $versao = $versoes[$p['candidatura_id']][0] ?? null;
            $resposta = $versao['respostas'][0] ?? null;
            $aFazer = Conteudo::aFazer($conteudo);
            $naoPode = ($resposta['resposta'] ?? null) === Versoes::NAO_POSSO && ($resposta['dias'] === [] ? $aFazer !== [] : array_intersect($resposta['dias'], array_column($aFazer, 'dia')) !== []);
            return $p + ['conteudo' => $conteudo, 'versao' => $versao, 'por_avisar' => self::porAvisar($conteudo, $versao), 'situacao' => match (true) {
                $aFazer === [] && Conteudo::aFazer($versao['conteudo'] ?? []) === [] => 'sem_atividade',
                $versao === null => 'nunca_enviada',
                $naoPode => 'nao_pode',
                !Conteudo::igual($versao['conteudo'], $conteudo) => 'mudou',
                Versoes::confirmou($versao) => 'confirmada',
                default => 'sem_resposta',
            }];
        }, $gente));
    }

    /** Is there something they have to be told? Whoever has nothing to do, and never was told anything, does not. */
    private static function porAvisar(array $conteudo, ?array $versao): bool
    {
        return $versao === null ? Conteudo::aFazer($conteudo) !== [] : !Conteudo::igual($versao['conteudo'], $conteudo);
    }

    /** @param array{candidatura_id: int, conteudo: array, versao: ?array} $p */
    private static function impede(array $p, Retrato $retrato): ?string
    {
        if (Conteudo::aFazer($p['conteudo']) === [] && $p['versao'] === null) {
            return 'A pessoa ainda não tem nenhuma atividade para enviar.';
        }
        foreach ($retrato->lugares()[$p['candidatura_id']] ?? [] as $demandaId) {
            if ($retrato->impede($p['candidatura_id'], $demandaId) !== null) {
                return 'A pessoa está numa atividade de que o RH decidiu que ela fica fora. Mude-a de lugar antes de enviar.';
            }
        }
        return null;
    }

    private function rodadaDa(int $candidaturaId): int
    {
        return (int) $this->banco->valor('SELECT rodada_id FROM voluntario_candidatura WHERE candidatura_id = ?', [$candidaturaId]);
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
