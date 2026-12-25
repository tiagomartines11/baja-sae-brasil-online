<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Formulario\Envios;
use Baja\Voluntario\Formulario\Fatos;
use Baja\Voluntario\Formulario\Formularios;
use Baja\Voluntario\Formulario\Respostas;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * Signing up to a campaign (BAJAAPP-119).
 *
 *     formulario()       what to show, with the privacy notice
 *     salvarRascunho()   as they type; nothing is required yet
 *     enviar()           signs up, or changes a sign-up while the campaign is open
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
    ) {
    }

    /**
     * @return array{formulario: array, privacidade: array<string, mixed>}
     * @throws Recusado FECHADA
     */
    public function formulario(int $campanhaId): array
    {
        $c = $this->aberta($campanhaId);
        return ['formulario' => $this->formularios->montar($this->formularios->versaoAtual((int) $c['formulario_id']), $campanhaId), 'privacidade' => $this->textos->ler((int) $c['privacidade_texto_id'])];
    }

    /**
     * @param array<string, mixed> $entrada see Respostas
     * @throws Recusado FECHADA
     * @throws RespostasInvalidas
     */
    public function salvarRascunho(int $campanhaId, int $pessoaId, #[\SensitiveParameter] array $entrada): void
    {
        $formulario = $this->formulario($campanhaId)['formulario'];
        $perguntas = Formularios::perguntas($formulario);
        $respostas = Respostas::conferir($perguntas, $entrada, rascunho: true);
        $this->banco->transacao(function () use ($campanhaId, $pessoaId, $formulario, $perguntas, $respostas): void {
            $this->envios->gravar($this->inscricao($campanhaId, $pessoaId), null, null, $formulario['versao_id'], $perguntas, $respostas, rascunho: true);
        });
    }

    /**
     * @param int $versaoId      the version of the form the person had on screen
     * @param int $privacidadeId the version of the privacy notice they were shown
     * @return array{inscricao_id: int, avisos: string[]} warnings to show, in words
     * @throws Recusado FECHADA; ESTADO when the form or the notice changed meanwhile
     * @throws RespostasInvalidas
     */
    public function enviar(int $campanhaId, int $pessoaId, int $versaoId, int $privacidadeId, #[\SensitiveParameter] array $entrada): array
    {
        ['formulario' => $formulario, 'privacidade' => $privacidade] = $this->formulario($campanhaId);
        if ($formulario['versao_id'] !== $versaoId || (int) $privacidade['texto_id'] !== $privacidadeId) {
            throw new Recusado(Recusado::ESTADO, 'O formulário ou o aviso de privacidade mudou enquanto você respondia. Recarregue a página e confira suas respostas.');
        }
        $perguntas = Formularios::perguntas($formulario);
        $respostas = Respostas::conferir($perguntas, $entrada, rascunho: false);
        $campanha = $this->campanhas->ler($campanhaId);

        return $this->banco->transacao(function () use ($campanha, $campanhaId, $pessoaId, $versaoId, $privacidadeId, $perguntas, $respostas): array {
            $pessoaId = $this->pessoas->sobrevivente($pessoaId);
            $inscricaoId = $this->inscricao($campanhaId, $pessoaId);
            $this->envios->gravar($inscricaoId, null, null, $versaoId, $perguntas, $respostas, rascunho: false);
            $this->textos->registrar($pessoaId, $privacidadeId, 'ciencia', $inscricaoId);
            $fatos = $this->fatos->gravar($pessoaId, (string) $campanha['programa_id'], $perguntas, $respostas);
            $this->candidatar($campanhaId, $inscricaoId, $fatos, (string) (array_column($perguntas, 'codigo', 'fato')['rodadas'] ?? 'rodadas'));
            $agora = $this->relogio->now()->format('Y-m-d H:i:s');
            $this->banco->executar("UPDATE voluntario_inscricao SET estado = 'enviada', enviada_em = ? WHERE inscricao_id = ?", [$agora, $inscricaoId]);
            // Once per sign-up: correcting an answer does not send another e-mail.
            $this->fila->colocar("inscricao_recebida:$inscricaoId", Modelos::INSCRICAO_RECEBIDA, (string) $campanha['programa_id'], $pessoaId, ['campanha_id' => $campanhaId]);
            return ['inscricao_id' => $inscricaoId, 'avisos' => $fatos['avisos']];
        });
    }

    /** The person's sign-up in this campaign, with the state of each round; null when there is none. */
    public function ler(int $campanhaId, int $pessoaId): ?array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $i = $this->banco->linha('SELECT * FROM voluntario_inscricao WHERE campanha_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY pessoa_id = ? DESC LIMIT 1', [$campanhaId, ...$registros, $registros[0]]);
        return $i === null ? null : $i + [
            'candidaturas' => $this->banco->linhas('SELECT c.candidatura_id, c.estado, r.codigo, r.nome FROM voluntario_candidatura c JOIN voluntario_rodada r USING (rodada_id) WHERE c.inscricao_id = ? ORDER BY r.ordem, r.rodada_id', [$i['inscricao_id']]),
            'envio' => $this->envios->ultimo((int) $i['inscricao_id'], null, null, serveRascunho: true),
        ];
    }

    /** At any time, also after being selected: HR has to know. */
    public function desistir(int $candidaturaId, int $pessoaId, ?string $motivo = null): void
    {
        $this->exigirDona($candidaturaId, $pessoaId);
        $this->candidaturas->mudar($candidaturaId, EstadoCandidatura::DESISTIU, 'pessoa', $motivo);
    }

    /** Leaves every round that can still be left. */
    public function cancelar(int $campanhaId, int $pessoaId, ?string $motivo = null): void
    {
        $i = $this->ler($campanhaId, $pessoaId) ?? throw new Recusado(Recusado::NAO_EXISTE, 'Não há inscrição nesta campanha.');
        $this->banco->transacao(function () use ($i, $motivo): void {
            foreach ($i['candidaturas'] as $c) {
                if (in_array(EstadoCandidatura::DESISTIU, EstadoCandidatura::from($c['estado'])->seguintes(), true)) {
                    $this->candidaturas->mudar((int) $c['candidatura_id'], EstadoCandidatura::DESISTIU, 'pessoa', $motivo);
                }
            }
            $this->banco->executar("UPDATE voluntario_inscricao SET estado = 'cancelada' WHERE inscricao_id = ?", [$i['inscricao_id']]);
        });
    }

    /** @throws Recusado NAO_EXISTE, the same for "no such candidacy" and "somebody else's" */
    public function exigirDona(int $candidaturaId, int $pessoaId): void
    {
        $dona = $this->banco->valor('SELECT i.pessoa_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) WHERE c.candidatura_id = ?', [$candidaturaId]);
        if ($dona === null || $this->pessoas->sobrevivente((int) $dona) !== $this->pessoas->sobrevivente($pessoaId)) {
            throw new Recusado(Recusado::NAO_EXISTE, 'Candidatura não encontrada.');
        }
    }

    /**
     * One candidacy for each round chosen, or for every open round when the form does not ask.
     *
     * @param string $perguntaDasRodadas its code, for the error message to point at
     */
    private function candidatar(int $campanhaId, int $inscricaoId, array $fatos, string $perguntaDasRodadas): void
    {
        $abertas = array_column($this->banco->linhas("SELECT rodada_id, codigo FROM voluntario_rodada WHERE campanha_id = ? AND estado = 'aberta'", [$campanhaId]), 'rodada_id', 'codigo');
        $escolhidas = $fatos['rodadas'] === null ? $abertas : array_intersect_key($abertas, array_flip($fatos['rodadas']));
        if ($escolhidas === []) {
            throw new RespostasInvalidas([$perguntaDasRodadas => 'Escolha pelo menos uma rodada.']);
        }
        $atuais = array_column($this->banco->linhas('SELECT candidatura_id, rodada_id, estado FROM voluntario_candidatura WHERE inscricao_id = ?', [$inscricaoId]), null, 'rodada_id');
        foreach ($abertas as $rodadaId) {
            $atual = $atuais[$rodadaId] ?? null;
            $candidaturaId = $atual === null ? null : (int) $atual['candidatura_id'];
            if (!in_array($rodadaId, $escolhidas, true)) {
                if ($candidaturaId !== null) {
                    $this->candidaturas->mudar($candidaturaId, EstadoCandidatura::DESISTIU, 'pessoa');
                }
                continue;
            }
            if ($candidaturaId === null) {
                $candidaturaId = $this->candidaturas->inscrever($inscricaoId, (int) $rodadaId);
            } elseif ($atual['estado'] === EstadoCandidatura::DESISTIU->value) {
                $this->candidaturas->mudar($candidaturaId, EstadoCandidatura::INSCRITO, 'pessoa');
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
        $atual = $this->ler($campanhaId, $registros[0]);
        return $atual !== null ? (int) $atual['inscricao_id'] : $this->banco->inserir('voluntario_inscricao', [
            'campanha_id' => $campanhaId, 'pessoa_id' => $registros[0], 'estado' => 'rascunho', 'origem' => 'inscricao', 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s'),
        ]);
    }

    private function aberta(int $campanhaId): array
    {
        $c = $this->campanhas->ler($campanhaId);
        return Campanhas::recebendo($c, $this->relogio->now()) ? $c : throw new Recusado(Recusado::FECHADA, 'As inscrições desta campanha não estão abertas.');
    }
}
