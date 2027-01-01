<?php
declare(strict_types=1);

namespace Baja\Voluntario\Alocacao;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Voluntario\Candidaturas;
use Baja\Voluntario\EstadoCandidatura;

/**
 * Reads and writes the versions people were sent and what they answered
 * (tables voluntario_alocacao_envio and voluntario_alocacao_resposta,
 * BAJAAPP-119). It does not ask who wants it.
 */
final class Versoes
{
    public const CONFIRMADA = 'confirmada';
    public const NAO_POSSO = 'nao_posso';
    /** Letters in what HR may write to a person with a version. */
    public const TAMANHO_DA_MENSAGEM = 500;

    public function __construct(private Banco $banco)
    {
    }

    /**
     * @param int[] $candidaturaIds
     * @param bool $encerradas also the ones from before they lost their place and got it back, which no longer count
     * @return array<int, list<array{envio_id: int, numero: int, conteudo: array, impressao: string, mensagem: ?string, criado_em: string, por: ?string, encerrado_em: ?string,
     *         respostas: list<array{resposta: string, dias: string[], comentario: ?string, origem: string, por: ?string, quando: string}>}>> by candidatura_id, the newest first in both lists
     */
    public function de(array $candidaturaIds, bool $encerradas = false): array
    {
        if ($candidaturaIds === []) {
            return [];
        }
        $valores = array_values($candidaturaIds);
        $quais = 'candidatura_id IN (' . Banco::marcas($valores) . ')' . ($encerradas ? '' : ' AND encerrado_em IS NULL');
        $respostas = [];
        foreach ($this->banco->linhas("SELECT r.envio_id, r.resposta, r.dias, r.comentario, r.origem, u.username AS por, r.criado_em AS quando FROM voluntario_alocacao_resposta r LEFT JOIN user u ON u.user_id = r.autor_id
            WHERE r.envio_id IN (SELECT envio_id FROM voluntario_alocacao_envio WHERE $quais) ORDER BY r.resposta_id DESC", $valores) as $r) {
            $respostas[$r['envio_id']][] = ['dias' => $r['dias'] === null ? [] : json_decode($r['dias'], true)] + array_diff_key($r, ['envio_id' => 0]);
        }
        $versoes = [];
        foreach ($this->banco->linhas("SELECT e.*, u.username AS por FROM voluntario_alocacao_envio e LEFT JOIN user u ON u.user_id = e.autor_id WHERE $quais ORDER BY numero DESC", $valores) as $v) {
            $versoes[(int) $v['candidatura_id']][] = [
                'envio_id' => (int) $v['envio_id'], 'numero' => (int) $v['numero'], 'conteudo' => json_decode($v['conteudo'], true), 'impressao' => $v['impressao'],
                'mensagem' => $v['mensagem'], 'criado_em' => $v['criado_em'], 'por' => $v['por'], 'encerrado_em' => $v['encerrado_em'], 'respostas' => $respostas[$v['envio_id']] ?? [],
            ];
        }
        return $versoes;
    }

    /** Did they confirm what they last read? */
    public static function confirmou(?array $versao): bool
    {
        return ($versao['respostas'][0]['resposta'] ?? null) === self::CONFIRMADA;
    }

    /**
     * The days on which they said that they cannot come, and never confirmed since.
     *
     * @param list<array<string, mixed>> $versoes of one person, the newest first
     * @return string[] AAAA-MM-DD
     */
    public static function diasQueNaoPode(array $versoes): array
    {
        $dias = [];
        foreach (array_reverse($versoes) as $v) {
            foreach (array_reverse($v['respostas']) as $r) {
                $dias = $r['resposta'] === self::NAO_POSSO ? [...$dias, ...$r['dias']] : array_diff($dias, array_column($v['conteudo'], 'dia'));
            }
        }
        $dias = array_values(array_unique($dias));
        sort($dias);
        return $dias;
    }

    /** What HR typed for the person, ready to keep; null: nothing. */
    public static function mensagem(?string $texto): ?string
    {
        $texto = trim((string) $texto);
        if (mb_strlen($texto) > self::TAMANHO_DA_MENSAGEM) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'A mensagem tem até ' . self::TAMANHO_DA_MENSAGEM . ' caracteres.');
        }
        return $texto === '' ? null : $texto;
    }

    /** @param string|null $mensagem what HR writes to them with this version, from mensagem() */
    public function enviar(int $candidaturaId, array $conteudo, ?string $mensagem, ?int $autorId, string $agora): int
    {
        $numero = 1 + (int) $this->banco->valor('SELECT MAX(numero) FROM voluntario_alocacao_envio WHERE candidatura_id = ?', [$candidaturaId]);
        return $this->banco->inserir('voluntario_alocacao_envio', [
            'candidatura_id' => $candidaturaId, 'numero' => $numero, 'conteudo' => json_encode($conteudo, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'impressao' => Conteudo::impressao($conteudo),
            'mensagem' => $mensagem, 'autor_id' => $autorId, 'criado_em' => $agora,
        ]);
    }

    /**
     * What the person answered to one version counts for the next one too: see Conteudo::compromisso(). In one
     * statement, after the next one is written: an answer that was being given meanwhile is not lost.
     *
     * @return bool false: they had not answered
     */
    public function manterResposta(int $deEnvioId, int $paraEnvioId): bool
    {
        return $this->banco->executar(
            'INSERT INTO voluntario_alocacao_resposta (envio_id, resposta, dias, comentario, origem, autor_id, criado_em)
             SELECT ?, resposta, dias, comentario, origem, autor_id, criado_em FROM voluntario_alocacao_resposta WHERE envio_id = ? ORDER BY resposta_id DESC LIMIT 1',
            [$paraEnvioId, $deEnvioId]
        ) > 0;
    }

    /**
     * Writes down an answer to the newest version. Confirming also confirms the place in the round, if it was not. Inside a transaction.
     *
     * @param int|null $numero the version the person had on screen; null: whichever is the newest
     * @param string[] $dias for NAO_POSSO, days of that version
     * @param int|null $autorId who of HR writes it down for them; null: the person answered
     * @throws Recusado DESATUALIZADO, ESTADO (nothing to answer) or VALOR_INVALIDO
     */
    public function registrar(Candidaturas $candidaturas, int $candidaturaId, ?int $numero, string $resposta, array $dias, ?string $comentario, ?int $autorId, string $agora): void
    {
        // Locked: a version sent at this very moment waits, and an answer waits for one that is being sent.
        $c = $this->banco->linha('SELECT c.estado, r.fim FROM voluntario_candidatura c JOIN voluntario_rodada r USING (rodada_id) WHERE c.candidatura_id = ? FOR UPDATE OF c', [$candidaturaId]);
        $versao = $this->de([$candidaturaId])[$candidaturaId][0] ?? null;
        if ($versao !== null && $numero !== null && $versao['numero'] !== $numero) {
            throw new Recusado(Recusado::DESATUALIZADO, 'Suas atividades mudaram enquanto você lia. Recarregue a página e confira de novo.');
        }
        if ($versao === null || !self::esperaResposta($versao, $c, $agora)) {
            throw new Recusado(Recusado::ESTADO, 'Não há atividades para responder agora. Recarregue a página.');
        }
        $comentario = trim((string) $comentario) === '' ? null : trim((string) $comentario);
        $dias = array_values(array_unique($dias));
        sort($dias);
        $daVersao = array_filter(array_column(Conteudo::aFazer($versao['conteudo']), 'dia'));
        $diasCertos = $resposta === self::CONFIRMADA ? $dias === [] : array_diff($dias, $daVersao) === [] && ($dias !== [] || $daVersao === []);
        if (!in_array($resposta, [self::CONFIRMADA, self::NAO_POSSO], true) || !$diasCertos) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Marque em quais dos dias não dá para ir.');
        }
        if (mb_strlen((string) $comentario) > 500) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O comentário tem até 500 caracteres.');
        }
        $antes = $versao['respostas'][0] ?? null;
        if ($antes === null || [$antes['resposta'], $antes['dias'], $antes['comentario']] !== [$resposta, $dias, $comentario]) { // Pressing the button twice is one answer.
            $this->responder($versao['envio_id'], $resposta, $dias, $comentario, $autorId, $agora);
        }
        if ($resposta === self::CONFIRMADA && $c['estado'] === EstadoCandidatura::SELECIONADO->value) {
            $candidaturas->mudar($candidaturaId, EstadoCandidatura::CONFIRMADO, $autorId === null ? 'pessoa' : 'rh', $autorId === null ? null : 'Confirmou as atividades. ' . mb_substr((string) $comentario, 0, 470), $autorId);
        }
    }

    /** Is there something to answer, and still time to? @param array{estado: string, fim: string} $c the candidacy, and the last day of its round */
    public static function esperaResposta(array $versao, array $c, string $agora): bool
    {
        return Conteudo::aFazer($versao['conteudo']) !== [] && in_array(EstadoCandidatura::from($c['estado']), EstadoCandidatura::COM_LUGAR, true) && "{$c['fim']} 23:59:59" >= $agora;
    }

    /** @param string[] $dias */
    private function responder(int $envioId, string $resposta, array $dias, ?string $comentario, ?int $autorId, string $agora): void
    {
        $this->banco->inserir('voluntario_alocacao_resposta', [
            'envio_id' => $envioId, 'resposta' => $resposta, 'dias' => $dias === [] ? null : json_encode(array_values($dias), JSON_THROW_ON_ERROR), 'comentario' => $comentario,
            'origem' => $autorId === null ? 'pessoa' : 'rh', 'autor_id' => $autorId, 'criado_em' => $agora,
        ]);
    }
}
