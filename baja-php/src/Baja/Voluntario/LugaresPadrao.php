<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;

/**
 * The default activity of each day of a round (BAJAAPP-119): where whoever has
 * nothing specific goes, such as Enduro on Sunday. It is optional, and may
 * have a maximum. Its hours are those of the normal day.
 *
 * IT IS NOT DEMAND. The places in it are never needed or missing, so they are
 * counted apart. A place on it is a stored one, as any other: people get it
 * from the selection, or when HR says so, and never because of a change here.
 *
 * CHANGING THE DEFAULT MOVES NOBODY. The activity of before takes nobody new,
 * and keeps its people until HR moves them. That is why there may be more than
 * one on a day: the present one, and older ones with people still on them.
 *
 * In the database it is a line of voluntario_demanda with tipo "padrao": the
 * present one is "aberta", the older ones "fechada".
 *
 * Seeing and changing needs voluntario.manage. Before the result is published,
 * a change here undoes the approval of a selection, as the demand does.
 */
final class LugaresPadrao
{
    private LinhasDemanda $linhas;

    public function __construct(private Banco $banco, private Clock $relogio)
    {
        $this->linhas = new LinhasDemanda($banco);
    }

    /**
     * @return list<array{dia: string, atual: array{demanda_id: int, atividade_id: int, atividade: string, maximo: ?int, pessoas: int}|null, anteriores: list<array{demanda_id: int, atividade_id: int, atividade: string, maximo: ?int, pessoas: int}>}>
     *         every day of the round. atual: null when the day has none. anteriores: activities that were the default before, with people still on them. Empty for a round of reports, which has no days
     */
    public function ler(int $rodadaId, User $leitor): array
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        $dias = $r['conclusao'] === 'entrega' ? [] : array_fill_keys(LinhasDemanda::dias($r), ['atual' => null, 'anteriores' => []]);
        foreach ($this->linhas->daRodada($r, tipos: [LinhasDemanda::PADRAO]) as $l) {
            $lido = ['demanda_id' => $l['demanda_id'], 'atividade_id' => $l['atividades'][0]['atividade_id'], 'atividade' => $l['atividades'][0]['nome'], 'maximo' => $l['quantidade'], 'pessoas' => $l['ocupadas']];
            if ($l['estado'] === 'aberta') {
                $dias[$l['dia']]['atual'] = $lido;
            } elseif ($l['ocupadas'] > 0) {
                $dias[$l['dia']]['anteriores'][] = $lido;
            }
        }
        return array_map(static fn(string $dia, array $d) => ['dia' => $dia] + $d, array_keys($dias), $dias);
    }

    /**
     * Chooses the default activity of a day, changes its maximum, or takes it away. Nobody is moved.
     *
     * @param string   $dia         AAAA-MM-DD, of the round
     * @param int|null $atividadeId of the round; null: this day has none any more
     * @param int|null $maximo      1 to 5000; null: no maximum. May be less than who is there already, and then nobody else goes in
     * @throws Recusado VALOR_INVALIDO: the day, the activity or the maximum. ESTADO: the round has no normal hours yet, or it is one of reports
     */
    public function definir(int $rodadaId, string $dia, ?int $atividadeId, ?int $maximo, User $autor): void
    {
        $this->banco->transacao(function () use ($rodadaId, $dia, $atividadeId, $maximo, $autor): void {
            $r = AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true);
            $this->conferir($r, $dia, $atividadeId, $maximo);
            $doDia = array_filter($this->linhas->daRodada($r, tipos: [LinhasDemanda::PADRAO]), static fn(array $l) => $l['dia'] === $dia);
            $dela = null;
            foreach ($doDia as $id => $l) {
                if ($l['atividades'][0]['atividade_id'] === $atividadeId) {
                    $dela = $id; // Also one that was the default before: its people are on the default again.
                } elseif ($l['estado'] === 'aberta') {
                    $this->mudar($r, $l, ['estado' => 'fechada'], $autor);
                }
            }
            if ($atividadeId === null) {
                return;
            }
            if ($dela !== null) {
                $this->mudar($r, $doDia[$dela], ['estado' => 'aberta', 'quantidade' => $maximo], $autor);
                return;
            }
            $id = $this->banco->inserir('voluntario_demanda', ['rodada_id' => $rodadaId, 'tipo' => LinhasDemanda::PADRAO, 'dia' => $dia, 'quantidade' => $maximo, 'autor_id' => $autor->getUserId(), 'criado_em' => $this->agora()]);
            $this->banco->inserir('voluntario_demanda_atividade', ['demanda_id' => $id, 'ordem' => 1, 'atividade_id' => $atividadeId]);
            $this->linhas->registrar($r, $id, null, $autor->getUserId(), $this->agora());
        });
    }

    /** @param array<string, mixed> $valores columns of voluntario_demanda */
    private function mudar(array $rodada, array $linha, array $valores, User $autor): void
    {
        $this->banco->executar('UPDATE voluntario_demanda SET ' . implode(', ', array_map(static fn(string $c) => "`$c` = ?", array_keys($valores))) . ' WHERE demanda_id = ?', [...array_values($valores), $linha['demanda_id']]);
        $this->linhas->registrar($rodada, $linha['demanda_id'], $linha, $autor->getUserId(), $this->agora());
    }

    private function conferir(array $r, string $dia, ?int $atividadeId, ?int $maximo): void
    {
        if ($r['conclusao'] === 'entrega') {
            throw new Recusado(Recusado::ESTADO, 'Uma rodada de relatórios não tem dias, então não tem atividade padrão.');
        }
        if (!in_array($dia, LinhasDemanda::dias($r), true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha um dia da rodada.');
        }
        if ($atividadeId === null) {
            return;
        }
        if ($this->banco->valor('SELECT 1 FROM voluntario_atividade WHERE atividade_id = ? AND rodada_id = ?', [$atividadeId, $r['rodada_id']]) === null) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha uma atividade desta rodada.');
        }
        if ($maximo !== null && ($maximo < 1 || $maximo > 5000)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O máximo de pessoas é de 1 a 5000. Deixe vazio para não ter máximo.');
        }
        if ($r['dia_comeca'] === null) {
            throw new Recusado(Recusado::ESTADO, "A rodada \"{$r['nome']}\" ainda não tem as horas de um dia normal, que são as da atividade padrão. Informe-as nos ajustes da rodada.");
        }
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
