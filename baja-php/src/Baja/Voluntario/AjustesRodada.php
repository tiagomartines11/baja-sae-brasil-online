<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Alocacao\Retratos;

/**
 * What HR sets in a round before the selection (BAJAAPP-119): the hours of a
 * normal day, the limit of people, how many must approve. Each change is
 * written down in voluntario_rodada_mudanca, with who and when.
 *
 * THE NORMAL DAY is what a demand line without hours means. It is always read
 * as it is now, so changing it changes all those lines at once. A line with
 * hours of its own keeps them. There is no default anywhere: until HR sets
 * it, a line without hours is refused.
 *
 * Changing the hours or the limit changes what the selection reads: an
 * approval given before it no longer counts (Selecoes).
 *
 * Seeing and changing needs voluntario.manage. After the result is
 * published, changing needs voluntario.approve. Changing how many must
 * approve always does.
 */
final class AjustesRodada
{
    private const CAMPOS = ['horas', 'limite_pessoas', 'aprovacoes_necessarias'];

    public function __construct(private Banco $banco, private Clock $relogio, private Retratos $retratos)
    {
    }

    /**
     * @return array{rodada_id: int, codigo: string, nome: string, conclusao: string, inicio: string, fim: string, evento_id: ?string, publicada_em: ?string,
     *         horas: array{inicio: string, fim: string}|null, limite_pessoas: ?int, aprovacoes_necessarias: int, linhas_sem_horas: int, pode_mudar_horas: bool,
     *         mudancas: list<array{campo: string, de: ?string, para: ?string, quem: ?string, quando: string}>}
     *         horas: "HH:MM", null while HR has not set them. linhas_sem_horas: demand lines that use them. mudancas: the newest first
     */
    public function ler(int $rodadaId, User $leitor): array
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        return [
            'rodada_id' => $rodadaId, 'codigo' => $r['codigo'], 'nome' => $r['nome'], 'conclusao' => $r['conclusao'], 'inicio' => $r['inicio'], 'fim' => $r['fim'], 'evento_id' => $r['evento_id'],
            'publicada_em' => $r['resultado_publicado_em'],
            'horas' => $r['dia_comeca'] === null ? null : ['inicio' => substr($r['dia_comeca'], 0, 5), 'fim' => substr($r['dia_termina'], 0, 5)],
            'limite_pessoas' => $r['limite_pessoas'] === null ? null : (int) $r['limite_pessoas'], 'aprovacoes_necessarias' => (int) $r['aprovacoes_necessarias'],
            'linhas_sem_horas' => count($this->semHoras($rodadaId)), 'pode_mudar_horas' => $r['resultado_publicado_em'] === null || AcessoRodada::pode($r, $leitor, Permission::VOLUNTARIO_APPROVE),
            'mudancas' => $this->banco->linhas(
                'SELECT m.campo, m.de, m.para, u.username AS quem, m.criado_em AS quando FROM voluntario_rodada_mudanca m LEFT JOIN user u ON u.user_id = m.autor_id WHERE m.rodada_id = ? ORDER BY m.mudanca_id DESC',
                [$rodadaId]
            ),
        ];
    }

    /**
     * What mudarHoras() would do, before saving.
     *
     * @return array{linhas: int, pessoas_fora: int, confirmar_de_novo: int, ja_confirmadas: int} linhas, pessoas_fora: as in mudarHoras(). confirmar_de_novo: people who were sent hours that
     *         would now be different, and would have to be sent them again and confirm. ja_confirmadas: how many of these had already confirmed
     */
    public function previaHoras(int $rodadaId, string $inicio, string $fim, User $leitor): array
    {
        self::conferirHoras($inicio, $fim);
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        $igual = $r['dia_comeca'] === "$inicio:00" && $r['dia_termina'] === "$fim:00";
        $deNovo = $this->confirmariamDeNovo($r, $inicio, $fim);
        return ['linhas' => $igual ? 0 : count($this->semHoras($rodadaId)), 'pessoas_fora' => $igual ? 0 : $this->pessoasFora(['dia_comeca' => "$inicio:00", 'dia_termina' => "$fim:00"] + $r), 'confirmar_de_novo' => $deNovo['todas'], 'ja_confirmadas' => $deNovo['confirmadas']];
    }

    /**
     * Sets the hours of a normal day, or clears them (both null).
     *
     * @param string|null $inicio "HH:MM"
     * @param string|null $fim    "HH:MM", after the start, on the same day
     * @return array{linhas: int, pessoas_fora: int} how many demand lines this changed, and how many people already counted on them cannot work all of the new hours
     * @param bool $mesmoAssim HR was told how many people would have to confirm again
     * @throws Recusado CONFIRMAR: some would. EM_USO: cleared while a line depends on them. SEM_PERMISSAO: published, and without voluntario.approve
     */
    public function mudarHoras(int $rodadaId, ?string $inicio, ?string $fim, User $autor, bool $mesmoAssim = false): array
    {
        $limpar = $inicio === null && $fim === null;
        if (!$limpar) {
            self::conferirHoras($inicio, $fim);
        }
        return $this->banco->transacao(function () use ($rodadaId, $inicio, $fim, $autor, $mesmoAssim, $limpar): array {
            $r = $this->travar($rodadaId, $autor);
            $de = $r['dia_comeca'] === null ? null : substr($r['dia_comeca'], 0, 5) . '-' . substr($r['dia_termina'], 0, 5);
            $para = $limpar ? null : "$inicio-$fim";
            $linhas = $this->semHoras($rodadaId);
            if ($de === $para) {
                return ['linhas' => 0, 'pessoas_fora' => 0];
            }
            if ($limpar && $linhas !== []) {
                throw new Recusado(Recusado::EM_USO, count($linhas) . ' linha(s) da demanda usam as horas do dia normal. Dê horas próprias a elas antes de apagar.');
            }
            $deNovo = $limpar ? 0 : $this->confirmariamDeNovo($r, $inicio, $fim)['todas'];
            if ($deNovo > 0 && !$mesmoAssim) {
                throw new Recusado(Recusado::CONFIRMAR, "$deNovo pessoa(s) já receberam as atividades com as horas de antes: será preciso enviar de novo, e elas terão de confirmar outra vez. Para mudar mesmo assim, confirme.");
            }
            $this->banco->executar('UPDATE voluntario_rodada SET dia_comeca = ?, dia_termina = ? WHERE rodada_id = ?', [$inicio, $fim, $rodadaId]);
            $this->registrar($rodadaId, 'horas', $de, $para, $autor);
            return ['linhas' => count($linhas), 'pessoas_fora' => $this->pessoasFora((array) AcessoRodada::ler($this->banco, $rodadaId))];
        });
    }

    /**
     * How many people the round takes. The places kept for newcomers are a share of it, so a selection needs it.
     *
     * @throws Recusado EM_USO: more people than that already have a place
     */
    public function mudarLimite(int $rodadaId, int $pessoas, User $autor): void
    {
        if ($pessoas < 1 || $pessoas > 5000) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O limite de pessoas precisa ser de 1 a 5000.');
        }
        $this->banco->transacao(function () use ($rodadaId, $pessoas, $autor): void {
            $r = $this->travar($rodadaId, $autor);
            $comLugar = array_column(EstadoCandidatura::COM_LUGAR, 'value');
            // Before publishing, a new selection may still take places back.
            $quantas = $r['resultado_publicado_em'] === null ? 0 : (int) $this->banco->valor('SELECT COUNT(*) FROM voluntario_candidatura WHERE rodada_id = ? AND estado IN (' . Banco::marcas($comLugar) . ')', [$rodadaId, ...$comLugar]);
            if ($quantas > $pessoas) {
                throw new Recusado(Recusado::EM_USO, "Já há $quantas pessoas com lugar nesta rodada.");
            }
            $this->mudar($r, 'limite_pessoas', $pessoas, $autor);
        });
    }

    /** How many different people must approve a selection. Needs voluntario.approve. */
    public function mudarAprovacoes(int $rodadaId, int $quantas, User $autor): void
    {
        if ($quantas < 1 || $quantas > 9) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O número de aprovações precisa ser de 1 a 9.');
        }
        $this->banco->transacao(fn() => $this->mudar(AcessoRodada::exigir($this->banco, $rodadaId, $autor, Permission::VOLUNTARIO_APPROVE, travar: true), 'aprovacoes_necessarias', $quantas, $autor));
    }

    /** The round, locked, for whoever may change its settings now. */
    private function travar(int $rodadaId, User $autor): array
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true);
        if ($r['resultado_publicado_em'] !== null && !AcessoRodada::pode($r, $autor, Permission::VOLUNTARIO_APPROVE)) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'O resultado desta rodada já foi publicado: agora só quem aprova a seleção pode mudar isto.');
        }
        return $r;
    }

    private function mudar(array $rodada, string $campo, int $para, User $autor): void
    {
        $de = $rodada[$campo] === null ? null : (int) $rodada[$campo];
        if ($de !== $para) {
            $this->banco->executar("UPDATE voluntario_rodada SET `$campo` = ? WHERE rodada_id = ?", [$para, $rodada['rodada_id']]);
            $this->registrar((int) $rodada['rodada_id'], $campo, $de === null ? null : (string) $de, (string) $para, $autor);
        }
    }

    private function registrar(int $rodadaId, string $campo, ?string $de, ?string $para, User $autor): void
    {
        assert(in_array($campo, self::CAMPOS, true));
        $this->banco->inserir('voluntario_rodada_mudanca', [
            'rodada_id' => $rodadaId, 'campo' => $campo, 'de' => $de, 'para' => $para, 'autor_id' => $autor->getUserId(), 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s'),
        ]);
    }

    /** @return int[] the lines that use the normal day, closed ones too: they may be opened again */
    private function semHoras(int $rodadaId): array
    {
        return $this->banco->coluna('SELECT demanda_id FROM voluntario_demanda WHERE rodada_id = ? AND dia IS NOT NULL AND inicio IS NULL', [$rodadaId]);
    }

    /** How many people counted on a line without hours of its own cannot work all of the normal day. */
    private function pessoasFora(array $rodada): int
    {
        $linhas = (new LinhasDemanda($this->banco))->daRodada($rodada);
        $lugares = $this->banco->linhas('SELECT a.candidatura_id, a.demanda_id FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE d.rodada_id = ? AND a.encerrada_em IS NULL AND d.dia IS NOT NULL AND d.inicio IS NULL', [$rodada['rodada_id']]);
        if ($lugares === []) {
            return 0;
        }
        $quando = [];
        foreach ($this->banco->linhas('SELECT candidatura_id, inicio, fim, nota FROM voluntario_disponibilidade WHERE candidatura_id IN (' . Banco::marcas($lugares) . ')', array_column($lugares, 'candidatura_id')) as $p) {
            $quando[$p['candidatura_id']][] = $p;
        }
        $fora = array_filter($lugares, static fn(array $l) => !Disponibilidade::de($quando[$l['candidatura_id']] ?? [])->cobre($linhas[$l['demanda_id']]['inicio'], $linhas[$l['demanda_id']]['fim']));
        return count(array_unique(array_column($fora, 'candidatura_id')));
    }

    /** @return array{todas: int, confirmadas: int} */
    private function confirmariamDeNovo(array $rodada, string $inicio, string $fim): array
    {
        $retrato = $this->retratos->de($rodada);
        return $this->retratos->confirmariamDeNovo($retrato, $retrato->comHoras($inicio, $fim));
    }

    private static function conferirHoras(?string $inicio, ?string $fim): void
    {
        if (!self::hora($inicio) || !self::hora($fim) || $fim <= $inicio) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'As horas de um dia normal são HH:MM, e o fim vem depois do início, no mesmo dia.');
        }
    }

    private static function hora(?string $hora): bool
    {
        return $hora !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $hora) === 1;
    }
}
