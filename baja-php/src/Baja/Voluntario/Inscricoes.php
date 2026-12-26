<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Formulario\Dono;
use Baja\Voluntario\Formulario\Envios;
use Baja\Voluntario\Formulario\Fatos;
use Baja\Voluntario\Formulario\Formularios;
use Baja\Voluntario\Formulario\Rascunhos;
use Baja\Voluntario\Formulario\Respostas;
use Baja\Voluntario\Formulario\RespostasInvalidas;
use Baja\Voluntario\Formulario\ValoresConhecidos;

/**
 * Signing up to a campaign (BAJAAPP-119).
 *
 * The registration comes first (CadastroVoluntario): enviar() asks for one
 * that was sent. It does not have to be approved yet.
 *
 *     formulario()       what to show, with the privacy notice and what we already know
 *     salvarRascunho()   as they type; nothing is required yet
 *     enviar()           signs up, or changes a sign-up while the campaign is open
 *     minhas()           everything they signed up to that is not over yet
 *     desistir()         leaves one round
 *     cancelar()         leaves the whole campaign
 *
 * Every function takes the person who is signed in, and works only on what
 * is theirs. A number that belongs to somebody else is answered like one
 * that does not exist.
 */
final class Inscricoes
{
    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Pessoas $pessoas,
        private Campanhas $campanhas,
        private Candidaturas $candidaturas,
        private Formularios $formularios,
        private Envios $envios,
        private Fatos $fatos,
        private Textos $textos,
        private Fila $fila,
        private CadastroVoluntario $cadastro,
        private ValoresConhecidos $conhecidos,
        private Modelos $modelos,
        private Rascunhos $rascunhos,
    ) {
    }

    /**
     * "valores" is what we already know, by question code, in the format
     * enviar() takes. See ValoresConhecidos.
     *
     * "salvo" is the last form saved or sent: give its envio_id to
     * salvarRascunho(). "guardadas" are the questions with a saved answer
     * that is not in "valores", because it never goes back to a page. See
     * Rascunhos.
     *
     * @return array{formulario: array, privacidade: array<string, mixed>, valores: array<string, mixed>, salvo: array{envio_id: int, estado: string, em: string}|null, guardadas: string[]}
     * @throws Recusado FECHADA
     */
    public function formulario(int $campanhaId, int $pessoaId): array
    {
        $c = $this->aberta($campanhaId);
        $formulario = $this->montar($c);
        $envio = $this->interna($campanhaId, $pessoaId)['envio'] ?? null;
        return [
            'formulario' => $formulario,
            'privacidade' => $this->textos->ler((int) $c['privacidade_texto_id']),
            'valores' => $this->conhecidos->para(Formularios::perguntas($formulario), $pessoaId, (string) $c['programa_id'], $envio, $campanhaId),
        ] + $this->rascunhos->tela($envio, Formularios::perguntas($formulario));
    }

    /**
     * As they type; nothing is required yet. A wrong answer is left out and
     * named in "erros", and the others are saved.
     *
     * @param array<string, mixed> $entrada see Respostas
     * @param int|null $anterior the envio_id the page started from: of "salvo" in formulario(), or of the last save. Null when there was none
     * @return array{envio_id: int, em: string, erros: array<string, string>} em: when it was saved
     * @throws Recusado FECHADA; DESATUALIZADO when something newer was saved on another device
     */
    public function salvarRascunho(int $campanhaId, int $pessoaId, #[\SensitiveParameter] array $entrada, ?int $anterior): array
    {
        $formulario = $this->montar($this->aberta($campanhaId));
        return $this->banco->transacao(fn() => $this->rascunhos->salvar(Dono::inscricao($this->inscricao($campanhaId, $pessoaId)), $formulario['versao_id'], Formularios::perguntas($formulario), $entrada, $anterior), concorrida: true);
    }

    /**
     * @param int $versaoId      the version of the form the person had on screen
     * @param int $privacidadeId the version of the privacy notice they were shown
     * @return array{inscricao_id: int, avisos: string[]} warnings to show, in words
     * @throws Recusado FECHADA; ESTADO when the form or the notice changed meanwhile, or they never sent their registration, or it was refused
     * @throws RespostasInvalidas
     */
    public function enviar(int $campanhaId, int $pessoaId, int $versaoId, int $privacidadeId, #[\SensitiveParameter] array $entrada): array
    {
        $campanha = $this->aberta($campanhaId);
        $formulario = $this->montar($campanha);
        $this->cadastro->exigirEnviado((string) $campanha['programa_id'], $pessoaId);
        if ($formulario['versao_id'] !== $versaoId || (int) $campanha['privacidade_texto_id'] !== $privacidadeId) {
            throw new Recusado(Recusado::ESTADO, 'O formulário ou o aviso de privacidade mudou enquanto você respondia. Recarregue a página e confira suas respostas.');
        }
        $perguntas = Formularios::perguntas($formulario);
        $respostas = Respostas::conferir($perguntas, $this->rascunhos->completar($this->interna($campanhaId, $pessoaId)['envio'] ?? null, $perguntas, $entrada));

        return $this->banco->transacao(function () use ($campanha, $campanhaId, $pessoaId, $versaoId, $privacidadeId, $perguntas, $respostas): array {
            $pessoaId = $this->pessoas->sobrevivente($pessoaId);
            $inscricaoId = $this->inscricao($campanhaId, $pessoaId);
            $this->envios->gravar(Dono::inscricao($inscricaoId), $versaoId, $perguntas, $respostas, rascunho: false);
            $this->textos->registrar($pessoaId, $privacidadeId, 'ciencia', $inscricaoId);
            $fatos = $this->fatos->gravar($pessoaId, (string) $campanha['programa_id'], $perguntas, $respostas);
            $this->candidatar($campanhaId, $pessoaId, $inscricaoId, $fatos, (string) (array_column($perguntas, 'codigo', 'fato')['rodadas'] ?? 'rodadas'));
            $agora = $this->relogio->now()->format('Y-m-d H:i:s');
            $this->banco->executar("UPDATE voluntario_inscricao SET estado = 'enviada', enviada_em = ? WHERE inscricao_id = ?", [$agora, $inscricaoId]);
            // Once per sign-up: correcting an answer does not send another e-mail.
            $this->fila->colocar("inscricao_recebida:$inscricaoId", Modelos::INSCRICAO_RECEBIDA, (string) $campanha['programa_id'], $pessoaId, ['campanha_id' => $campanhaId]);
            return ['inscricao_id' => $inscricaoId, 'avisos' => $fatos['avisos']];
        }, concorrida: true);
    }

    /**
     * The person's sign-up in this campaign, for their own page; null when
     * there is none. Each round has the state AS THE PERSON MAY KNOW IT, and
     * nothing in the answer tells what happened inside (EstadoPublico).
     *
     * @return array{inscricao_id: int, estado: string, enviada_em: ?string, envio: ?array, candidaturas: list<array{candidatura_id: int, rodada_id: int, codigo: string, nome: string, estado: string, rotulo: string, contato: ?string, inicio: string, fim: string, conclusao: string, evento: ?string}>}|null
     *         contato: who to write to, only for "recusado"; inicio, fim: AAAA-MM-DD; conclusao, evento: see Campanhas::abertas()
     */
    public function ler(int $campanhaId, int $pessoaId): ?array
    {
        $i = $this->interna($campanhaId, $pessoaId);
        if ($i === null) {
            return null;
        }
        $explicacoes = $this->porQueNaoElegivel(array_column($i['candidaturas'], 'candidatura_id'));
        $candidaturas = array_map(function (array $c) use ($campanhaId, $explicacoes): array {
            $estado = EstadoPublico::de(EstadoCandidatura::from($c['estado']), $c['resultado_publicado_em'] !== null);
            return [
                'candidatura_id' => (int) $c['candidatura_id'], 'rodada_id' => (int) $c['rodada_id'], 'codigo' => $c['codigo'], 'nome' => $c['nome'], 'estado' => $estado->value, 'rotulo' => $estado->rotulo(),
                'contato' => $estado === EstadoPublico::RECUSADO ? $this->modelos->remetente((string) $this->campanhas->ler($campanhaId)['programa_id'])['responder_a'] : null,
                'inicio' => $c['inicio'], 'fim' => $c['fim'], 'conclusao' => $c['conclusao'], 'evento' => $c['evento'],
                'explicacao' => $estado === EstadoPublico::NAO_ELEGIVEL ? $explicacoes[$c['candidatura_id']] ?? null : null,
            ];
        }, $i['candidaturas']);
        return ['inscricao_id' => (int) $i['inscricao_id'], 'estado' => $i['estado'], 'enviada_em' => $i['enviada_em'], 'envio' => $i['envio'], 'candidaturas' => $candidaturas];
    }

    /**
     * The rule that kept them out, in the words HR wrote for them, as the
     * approved selection stored it.
     *
     * @param array<int|string> $candidaturaIds
     * @return array<int, string> by candidatura_id
     */
    private function porQueNaoElegivel(array $candidaturaIds): array
    {
        return $candidaturaIds === [] ? [] : array_column($this->banco->linhas(
            "SELECT c.candidatura_id, c.explicacao FROM voluntario_selecao_candidato c JOIN voluntario_selecao s USING (selecao_id)
             WHERE s.estado = 'aprovada' AND c.resultado = 'nao_elegivel' AND c.explicacao IS NOT NULL AND c.candidatura_id IN (" . Banco::marcas($candidaturaIds) . ')',
            $candidaturaIds
        ), 'explicacao', 'candidatura_id');
    }

    /**
     * Everything the person signed up to that is not over, of any program,
     * also after sign-up closed: until the last day of its last round. In the
     * order it happens. The states are the public ones, as in ler().
     *
     * A form they began and never sent is here only while it can still be sent.
     *
     * @return list<array{campanha_id: int, codigo: string, nome: string, programa_id: string, fecha_em: ?string, recebendo: bool, inscricao_id: int, estado: string, enviada_em: ?string, candidaturas: list<array<string, mixed>>}>
     *         recebendo: they can still change their answers; the rest is as in ler()
     */
    public function minhas(int $pessoaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $agora = $this->relogio->now();
        $minhas = [];
        foreach ($this->banco->linhas(
            'SELECT c.* FROM voluntario_campanha c JOIN (SELECT campanha_id, MIN(inicio) AS comeca, MAX(fim) AS termina FROM voluntario_rodada GROUP BY campanha_id) r USING (campanha_id)
             WHERE r.termina >= ? AND c.campanha_id IN (SELECT campanha_id FROM voluntario_inscricao WHERE pessoa_id IN (' . Banco::marcas($registros) . ')) ORDER BY r.comeca, c.campanha_id',
            [$agora->format('Y-m-d'), ...$registros]
        ) as $c) {
            $i = $this->ler((int) $c['campanha_id'], $registros[0]);
            $recebendo = Campanhas::recebendo($c, $agora);
            if ($i !== null && ($i['estado'] !== 'rascunho' || $recebendo)) {
                $minhas[] = ['campanha_id' => (int) $c['campanha_id'], 'codigo' => $c['codigo'], 'nome' => $c['nome'], 'programa_id' => $c['programa_id'], 'fecha_em' => $c['fecha_em'], 'recebendo' => $recebendo]
                    + array_diff_key($i, ['envio' => 0]);
            }
        }
        return $minhas;
    }

    /**
     * The same with the internal states. Never leaves this class.
     *
     * Somebody whose records were joined may have a sign-up on each. The form
     * is the one of the last they sent. The rounds are those of all of them,
     * once each: where they signed up twice, the one they did not leave, and
     * a refusal before any other.
     *
     * "enviada_em" is empty when only an import put them in the campaign:
     * they never filled in the form.
     */
    private function interna(int $campanhaId, int $pessoaId): ?array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $em = Banco::marcas($registros);
        $i = $this->banco->linha(
            "SELECT * FROM voluntario_inscricao WHERE campanha_id = ? AND pessoa_id IN ($em) ORDER BY FIELD(estado, 'enviada', 'rascunho', 'cancelada'), enviada_em DESC, pessoa_id = ? DESC, inscricao_id LIMIT 1",
            [$campanhaId, ...$registros, $registros[0]]
        );
        if ($i === null) {
            return null;
        }
        $candidaturas = [];
        foreach ($this->banco->linhas(
            "SELECT c.candidatura_id, c.estado, c.rodada_id, r.codigo, r.nome, r.resultado_publicado_em, r.inicio, r.fim, r.conclusao, e.nome AS evento
             FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN voluntario_rodada r USING (rodada_id) LEFT JOIN evento e ON e.evento_id = r.evento_id
             WHERE i.campanha_id = ? AND i.pessoa_id IN ($em) ORDER BY r.ordem, r.rodada_id, c.estado = 'desistiu', c.estado <> 'recusado', c.inscricao_id = ? DESC, c.candidatura_id",
            [$campanhaId, ...$registros, $i['inscricao_id']]
        ) as $c) {
            $candidaturas[$c['rodada_id']] ??= $c;
        }
        return $i + ['candidaturas' => array_values($candidaturas), 'envio' => $this->envios->ultimo(Dono::inscricao((int) $i['inscricao_id']), serveRascunho: true)];
    }

    /** At any time, also after being selected: HR has to know. */
    public function desistir(int $candidaturaId, int $pessoaId, ?string $motivo = null): void
    {
        $this->exigirDona($candidaturaId, $pessoaId);
        self::emPalavras(fn() => $this->candidaturas->mudar($candidaturaId, EstadoCandidatura::DESISTIU, 'pessoa', $motivo), 'Esta parte do evento já terminou, então não dá mais para desistir dela.');
    }

    /** What Candidaturas says when a change is not possible names the internal states: the person reads this instead. */
    private static function emPalavras(callable $mudanca, string $mensagem): void
    {
        try {
            $mudanca();
        } catch (Recusado $e) {
            throw $e->motivo === Recusado::ESTADO ? new Recusado(Recusado::ESTADO, $mensagem) : $e;
        }
    }

    /** Leaves every round that can still be left. */
    public function cancelar(int $campanhaId, int $pessoaId, ?string $motivo = null): void
    {
        $i = $this->interna($campanhaId, $pessoaId) ?? throw new Recusado(Recusado::NAO_EXISTE, 'Você não tem inscrição neste evento.');
        $this->banco->transacao(function () use ($i, $motivo): void {
            foreach ($i['candidaturas'] as $c) {
                if (in_array(EstadoCandidatura::DESISTIU, EstadoCandidatura::from($c['estado'])->seguintes(), true)) {
                    $this->candidaturas->mudar((int) $c['candidatura_id'], EstadoCandidatura::DESISTIU, 'pessoa', $motivo);
                }
            }
            $registros = $this->pessoas->registros((int) $i['pessoa_id']);
            $this->banco->executar("UPDATE voluntario_inscricao SET estado = 'cancelada' WHERE campanha_id = ? AND pessoa_id IN (" . Banco::marcas($registros) . ')', [$i['campanha_id'], ...$registros]);
        });
    }

    /** @throws Recusado NAO_EXISTE, the same for "no such candidacy" and "somebody else's" */
    public function exigirDona(int $candidaturaId, int $pessoaId): void
    {
        $dona = $this->banco->valor('SELECT i.pessoa_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) WHERE c.candidatura_id = ?', [$candidaturaId]);
        if ($dona === null || $this->pessoas->sobrevivente((int) $dona) !== $this->pessoas->sobrevivente($pessoaId)) {
            throw new Recusado(Recusado::NAO_EXISTE, 'Inscrição não encontrada.');
        }
    }

    /**
     * One candidacy for each round chosen, or for every open round when the form does not ask.
     *
     * @param string $perguntaDasRodadas its code, for the error message to point at
     */
    private function candidatar(int $campanhaId, int $pessoaId, int $inscricaoId, array $fatos, string $perguntaDasRodadas): void
    {
        $abertas = array_column($this->banco->linhas("SELECT rodada_id, codigo FROM voluntario_rodada WHERE campanha_id = ? AND estado = 'aberta'", [$campanhaId]), 'rodada_id', 'codigo');
        $escolhidas = $fatos['rodadas'] === null ? $abertas : array_intersect_key($abertas, array_flip($fatos['rodadas']));
        if ($escolhidas === []) {
            throw new RespostasInvalidas([$perguntaDasRodadas => 'Escolha pelo menos uma parte do evento.']);
        }
        $atuais = array_column($this->interna($campanhaId, $pessoaId)['candidaturas'], null, 'rodada_id');
        foreach ($abertas as $rodadaId) {
            $atual = $atuais[$rodadaId] ?? null;
            $candidaturaId = $atual === null ? null : (int) $atual['candidatura_id'];
            if (!in_array($rodadaId, $escolhidas, true)) {
                if ($candidaturaId !== null) {
                    self::emPalavras(fn() => $this->candidaturas->mudar($candidaturaId, EstadoCandidatura::DESISTIU, 'pessoa'), 'Uma das partes do evento que você desmarcou já terminou, então não dá mais para desistir dela.');
                }
                continue;
            }
            if ($candidaturaId === null) {
                $candidaturaId = $this->candidaturas->inscrever($inscricaoId, (int) $rodadaId);
            } elseif ($atual['estado'] === EstadoCandidatura::DESISTIU->value) {
                $this->candidaturas->voltar($candidaturaId);
            }
            if (array_key_exists($rodadaId, $fatos['disponibilidade'])) {
                $this->candidaturas->gravarDisponibilidade($candidaturaId, $fatos['disponibilidade'][$rodadaId]);
            }
            if (array_key_exists($rodadaId, $fatos['preferencia'])) {
                $this->candidaturas->gravarPreferencias($candidaturaId, (int) $rodadaId, $fatos['preferencia'][$rodadaId]);
            }
        }
    }

    /** The person's sign-up, created as a draft on the first use. */
    private function inscricao(int $campanhaId, int $pessoaId): int
    {
        $registros = $this->pessoas->travar($pessoaId);
        $atual = $this->interna($campanhaId, $registros[0]);
        return $atual !== null ? (int) $atual['inscricao_id'] : $this->banco->inserir('voluntario_inscricao', [
            'campanha_id' => $campanhaId, 'pessoa_id' => $registros[0], 'estado' => 'rascunho', 'origem' => 'inscricao', 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s'),
        ]);
    }

    private function montar(array $campanha): array
    {
        return $this->formularios->montar($this->formularios->versaoAtual((int) $campanha['formulario_id']), (int) $campanha['campanha_id']);
    }

    private function aberta(int $campanhaId): array
    {
        $c = $this->campanhas->ler($campanhaId);
        return Campanhas::recebendo($c, $this->relogio->now()) ? $c : throw new Recusado(Recusado::FECHADA, 'As inscrições para este evento não estão abertas.');
    }
}
