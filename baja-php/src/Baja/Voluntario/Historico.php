<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Certificado\Insercao\Texto;
use Baja\Certificado\Nome;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Gravacao;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;

/**
 * What people did (table voluntario_historico, BAJAAPP-119).
 *
 * FACTS ONLY, NEVER EDITED. A mistake is corrected by a new row that points
 * at the wrong one (corrigir), or by one that only cancels it (anular), both
 * with a reason. MySQL itself refuses to change or delete a row. A correction
 * is always about the same person: a fact written on the wrong person is
 * cancelled there and written again on the right one.
 *
 * HOW SURE ARE WE. Every fact has a level of certainty, and whoever uses
 * history must say which levels they accept: there is no default.
 */
final class Historico
{
    /** The volunteer said so. */
    public const DECLARADO = 'declarado';
    /** Our records say they were assigned, but nobody checked. */
    public const ALOCADO = 'alocado';
    /** Recorded at the event. */
    public const CONFIRMADO = 'confirmado';

    public const CERTEZAS = [self::DECLARADO, self::ALOCADO, self::CONFIRMADO];
    public const RESULTADOS = ['entregue', 'entregue_atrasado', 'nao_entregue', 'presente', 'ausente'];

    /** How long the answer to "Qual?" may be (atividade_texto). */
    public const QUAL_ATE = 100;

    private const CAMPOS = ['atividade_catalogo_id', 'atividade_texto', 'certeza', 'evento_id', 'evento_texto', 'ano', 'dia', 'rodada_id', 'resultado'];

    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros)
    {
    }

    /**
     * @param array<string, mixed> $fato atividade_catalogo_id, certeza and ano (of the event); evento_id or evento_texto; dia, rodada_id, resultado if known; atividade_texto: what it was, for an activity of the catalogue with pede_qual
     * @param bool $daPessoa they wrote it on their own page (HistoricoProprio)
     */
    public function registrar(int $pessoaId, array $fato, ?int $autorId, bool $daPessoa = false): int
    {
        return $this->gravar($pessoaId, $fato, ['autor_id' => $autorId, 'da_pessoa' => (int) $daPessoa]);
    }

    /**
     * The same, from an import: a fact already imported is not written again.
     * If it is there with another result, DIFERENTE: it is for a person to
     * correct. If a person already corrected it, they have the last word.
     */
    public function importar(int $pessoaId, array $fato, int $importacaoId, ?int $autorId): Gravacao
    {
        $fato = self::validar($fato);
        // No import writes atividade_texto. With it in the fingerprint, what was imported before it existed would come in again.
        // It may have been imported on another record of the same person, before the two were joined.
        $chaves = array_map(
            static fn(int $id) => hash('sha256', json_encode([$id, array_diff_key($fato, ['resultado' => 0, 'atividade_texto' => 0])], JSON_THROW_ON_ERROR)),
            array_unique([$pessoaId, ...(new Pessoas($this->banco, $this->relogio))->registros($pessoaId)])
        );
        $atuais = $this->banco->linhas(
            'SELECT h.resultado, c.historico_id AS correcao FROM voluntario_historico h LEFT JOIN voluntario_historico c ON c.substitui_id = h.historico_id WHERE h.chave_importacao IN (' . Banco::marcas($chaves) . ')',
            array_values($chaves)
        );
        if ($atuais !== []) {
            $iguais = array_filter($atuais, static fn(array $a) => $a['correcao'] !== null || $a['resultado'] === $fato['resultado']);
            return $iguais !== [] ? Gravacao::IGUAL : Gravacao::DIFERENTE;
        }
        $this->gravar($pessoaId, $fato, ['autor_id' => $autorId, 'importacao_id' => $importacaoId, 'chave_importacao' => $chaves[0]]);
        return Gravacao::NOVO;
    }

    /** @param array<string, mixed> $mudancas only what was wrong; the rest is copied from the corrected row */
    public function corrigir(int $historicoId, array $mudancas, string $motivo, ?int $autorId, bool $daPessoa = false): int
    {
        return $this->substituir($historicoId, $mudancas, 'fato', $motivo, $autorId, $daPessoa);
    }

    /** It did not happen, and nothing takes its place. */
    public function anular(int $historicoId, string $motivo, ?int $autorId, bool $daPessoa = false): int
    {
        // What the person wrote is not needed to say that it did not happen.
        return $this->substituir($historicoId, ['atividade_texto' => null], 'anulacao', $motivo, $autorId, $daPessoa);
    }

    /**
     * What stands today: facts nobody corrected or cancelled.
     *
     * @param string[] $certezas the levels accepted
     * @return list<array<string, mixed>> oldest first
     */
    public function vigentes(int $pessoaId, array $certezas): array
    {
        if ($certezas === [] || array_diff($certezas, self::CERTEZAS) !== []) {
            throw self::semCerteza();
        }
        $registros = (new Pessoas($this->banco, $this->relogio))->registros($pessoaId);
        return $this->banco->linhas(
            "SELECT h.* FROM voluntario_historico h
             LEFT JOIN voluntario_historico c ON c.substitui_id = h.historico_id
             WHERE c.historico_id IS NULL AND h.tipo = 'fato' AND h.pessoa_id IN (" . Banco::marcas($registros) . ')
               AND h.certeza IN (' . Banco::marcas($certezas) . ')
             ORDER BY h.ano, h.dia, h.historico_id',
            [...$registros, ...array_values($certezas)]
        );
    }

    /**
     * In how many events the person worked on each activity, counting upwards
     * only (ArvoreAtividades::experiencia).
     *
     * Absent and "not delivered" are not experience. They also undo what is
     * less certain: our records said Projeto on Friday (alocado), the event
     * recorded them absent (confirmado), so Friday's Projeto does not count,
     * whichever levels the caller accepts.
     *
     * @param string[] $certezas
     * @return array<int, int> atividade_catalogo_id => number of events
     */
    public function experiencia(int $pessoaId, array $certezas): array
    {
        if ($certezas === [] || array_diff($certezas, self::CERTEZAS) !== []) {
            throw self::semCerteza();
        }
        return $this->cadastros->arvoreDoCatalogo()->experiencia(self::valem($this->vigentes($pessoaId, self::CERTEZAS), $certezas));
    }

    /**
     * Which facts of one person count as experience: see experiencia().
     *
     * @param list<array<string, mixed>> $todos all that stands about the person, of every certainty
     * @param string[] $certezas
     * @return list<array{atividade: int, evento: string}>
     */
    public static function valem(array $todos, array $certezas): array
    {
        $faltas = array_filter($todos, self::faltou(...));
        $fatos = [];
        foreach ($todos as $h) {
            $desfeito = self::faltou($h) || !in_array($h['certeza'], $certezas, true);
            foreach ($faltas as $falta) {
                $desfeito = $desfeito || (
                    $falta['atividade_catalogo_id'] === $h['atividade_catalogo_id'] && self::evento($falta) === self::evento($h)
                    && ($falta['dia'] === null || $falta['dia'] === $h['dia'])
                    && array_search($falta['certeza'], self::CERTEZAS, true) >= array_search($h['certeza'], self::CERTEZAS, true) + ($h['resultado'] === null ? 0 : 1)
                );
            }
            if (!$desfeito) {
                $fatos[] = ['atividade' => (int) $h['atividade_catalogo_id'], 'evento' => self::evento($h)];
            }
        }
        return $fatos;
    }

    private static function semCerteza(): Recusado
    {
        return new Recusado(Recusado::VALOR_INVALIDO, 'Diga quais níveis de certeza valem: ' . implode(', ', self::CERTEZAS) . '.');
    }

    /** Recorded as absent, or as not having delivered: it happened, and it is not taking part. */
    public static function faltou(array $h): bool
    {
        return in_array($h['resultado'], ['ausente', 'nao_entregue'], true);
    }

    /** What makes two facts the same event: its code, or its year and name when it is not in the system. */
    public static function evento(array $h): string
    {
        return $h['evento_id'] ?? $h['ano'] . ' ' . self::nomeSimples((string) $h['evento_texto']);
    }

    /** The name of an event without what people write in different ways: accents, capitals, spaces. */
    public static function nomeSimples(string $nome): string
    {
        return trim(Texto::normalizarEspacos(Nome::fold($nome)));
    }

    private function substituir(int $historicoId, array $mudancas, string $tipo, string $motivo, ?int $autorId, bool $daPessoa): int
    {
        $motivo = trim($motivo);
        if ($motivo === '' || mb_strlen($motivo) > 500) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Uma correção precisa de um motivo, com até 500 caracteres.');
        }
        if (array_diff_key($mudancas, array_flip(self::CAMPOS)) !== []) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Uma correção não muda a pessoa: anule o fato e registre-o na pessoa certa.');
        }
        // An event is said in one of two ways, so changing one clears the other.
        if (isset($mudancas['evento_id'])) {
            $mudancas += ['evento_texto' => null];
        } elseif (isset($mudancas['evento_texto'])) {
            $mudancas += ['evento_id' => null];
        }
        return $this->banco->transacao(function () use ($historicoId, $mudancas, $tipo, $motivo, $autorId, $daPessoa): int {
            $errada = $this->banco->linha('SELECT * FROM voluntario_historico WHERE historico_id = ? FOR UPDATE', [$historicoId])
                ?? throw new Recusado(Recusado::NAO_EXISTE, 'Fato não encontrado.');
            if ($errada['tipo'] === 'anulacao' || $this->banco->valor('SELECT 1 FROM voluntario_historico WHERE substitui_id = ?', [$historicoId]) !== null) {
                throw new Recusado(Recusado::JA_CORRIGIDO, 'Este fato já foi corrigido: corrija a versão mais nova.');
            }
            return $this->gravar(
                (int) $errada['pessoa_id'],
                $mudancas + array_intersect_key($errada, array_flip(self::CAMPOS)),
                ['tipo' => $tipo, 'substitui_id' => $historicoId, 'motivo' => $motivo, 'autor_id' => $autorId, 'da_pessoa' => (int) $daPessoa]
            );
        });
    }

    private function gravar(int $pessoaId, array $fato, array $resto): int
    {
        return $this->banco->inserir('voluntario_historico', ['pessoa_id' => $pessoaId, 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s')] + $resto + self::validar($fato));
    }

    /** @return array<string, mixed> every one of CAMPOS, in this order, checked */
    private static function validar(array $fato): array
    {
        $fato = array_merge(array_fill_keys(self::CAMPOS, null), $fato);
        $erro = match (true) {
            count($fato) !== count(self::CAMPOS) => 'Campo desconhecido no histórico.',
            !is_int($fato['atividade_catalogo_id']) => 'Falta a atividade.',
            $fato['atividade_texto'] !== null && (!is_string($fato['atividade_texto']) || trim($fato['atividade_texto']) === '' || mb_strlen($fato['atividade_texto']) > self::QUAL_ATE) => 'Escreva qual foi a atividade, com até ' . self::QUAL_ATE . ' letras.',
            !in_array($fato['certeza'], self::CERTEZAS, true) => 'Nível de certeza desconhecido.',
            $fato['resultado'] !== null && !in_array($fato['resultado'], self::RESULTADOS, true) => 'Resultado desconhecido.',
            ($fato['evento_id'] === null) === (trim((string) $fato['evento_texto']) === '') => 'Diga em qual evento, pelo código ou pelo nome.',
            !is_int($fato['ano']) || $fato['ano'] < 1990 || $fato['ano'] > 2200 => 'Ano inválido.',
            $fato['dia'] !== null && !Datas::valida((string) $fato['dia']) => 'Dia inválido.',
            default => null,
        };
        if ($erro !== null) {
            throw new Recusado(Recusado::VALOR_INVALIDO, $erro);
        }
        return $fato;
    }
}
