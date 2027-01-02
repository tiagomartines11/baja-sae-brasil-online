<?php
declare(strict_types=1);

namespace Baja\Voluntario\Alocacao;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\ArvoreAtividades;
use DateTimeImmutable;

/**
 * What somebody who leads an activity may change in the allocation
 * (BAJAAPP-174). All the limits of a leader are here. Alocacoes makes one
 * after it locks the round, and Plano asks it at each step, so no page or
 * endpoint can forget one.
 *
 * WHERE. The activities they lead and the ones below. Only places that are
 * wholly theirs: one line for Projeto and Final needs both. Who may write the
 * demand of the whole program is not a leader because of that.
 *
 * WHEN. From HR's first send in the round until the round's last day.
 *
 * WHAT. Somebody who is in one of these places goes to another, or two of them
 * change places, on the same day and at the same hours.
 *
 * WHAT THEY READ. A leader decides with what the work needs. What HR decided
 * about a person because of a team, and whether their registration was
 * approved, is not theirs to know. So each warning is either shown to them,
 * refused, or kept for HR, which reads it in its list of changes. A warning
 * that is not in SABE is kept for HR: a new one is never shown by mistake.
 */
final class AlcadaLider
{
    /** Never says why, nor about whom in a swap. */
    public const FALE_COM_O_RH = 'Esta mudança não pode ser feita. Fale com o RH.';
    public const NAO_AVISADA = 'Esta pessoa não vai receber aviso desta mudança. Fale com ela, ou com o RH.';
    /** The warnings of Retrato that a leader reads, and may go on despite them. */
    private const SABE = [Retrato::NAO_PODE, Retrato::SEM_DIAS, Retrato::FORA_DO_HORARIO, Retrato::CARGO, Retrato::CREDENCIAL];

    /** @param int[] $suas */
    private function __construct(private readonly array $suas, private readonly string $agora)
    {
    }

    /**
     * @param array<string, mixed> $rodada its row, locked
     * @param string $agora AAAA-MM-DD HH:MM:SS
     * @throws Recusado SEM_PERMISSAO: they lead nothing there. ESTADO: it did not start yet, or it is over
     */
    public static function exigir(Banco $banco, array $rodada, User $lider, string $agora): self
    {
        $suas = self::suas($banco, $rodada, $lider);
        if ($suas === []) {
            throw AcessoRodada::recusar();
        }
        $porque = self::porqueNaoAgora($banco, $rodada, $agora);
        return $porque === null ? new self($suas, $agora) : throw new Recusado(Recusado::ESTADO, $porque);
    }

    /** @return int[] the activities of this round that they lead, and the ones below */
    public static function suas(Banco $banco, array $rodada, ?User $usuario): array
    {
        $onde = array_filter(Authorization::nodesGiving($usuario, Permission::VOLUNTARIO_DEMAND), static fn(ScopeNode $n) => $n->type === ScopeType::ATIVIDADE);
        if ($onde === []) {
            return [];
        }
        $arvore = self::arvore($banco, $rodada);
        $lidera = array_filter(array_map(static fn(ScopeNode $n) => (int) $n->id, $onde), $arvore->tem(...));
        return array_values(array_unique(array_merge(...array_map(static fn(int $id) => [$id, ...$arvore->abaixoDe($id)], array_values($lidera)))));
    }

    public static function arvore(Banco $banco, array $rodada): ArvoreAtividades
    {
        return new ArvoreAtividades(array_map(static fn(mixed $id): ?int => $id === null ? null : (int) $id, array_column(
            $banco->linhas('SELECT atividade_id, parent_id FROM voluntario_atividade WHERE rodada_id = ?', [$rodada['rodada_id']]), 'parent_id', 'atividade_id'
        )));
    }

    /** Why no leader may change anything in this round now, in words; null: they may. */
    public static function porqueNaoAgora(Banco $banco, array $rodada, string $agora): ?string
    {
        return match (true) {
            substr($agora, 0, 10) > $rodada['fim'] => 'O evento terminou em ' . (new DateTimeImmutable($rodada['fim']))->format('d/m') . '. Se algo precisa mudar, fale com o RH.',
            self::primeiroEnvio($banco, (int) $rodada['rodada_id']) === null => 'O RH ainda não avisou ninguém. Depois do primeiro aviso, você pode mudar as pessoas de lugar aqui.',
            default => null,
        };
    }

    /** When HR told somebody of the round what they will do, for the first time; null: not yet. */
    public static function primeiroEnvio(Banco $banco, int $rodadaId): ?string
    {
        return $banco->valor('SELECT MIN(e.criado_em) FROM voluntario_alocacao_envio e JOIN voluntario_candidatura c USING (candidatura_id) WHERE c.rodada_id = ?', [$rodadaId]);
    }

    /** Is this place wholly of these activities? @param int[] $suas */
    public static function soDelas(array $linha, array $suas): bool
    {
        $nela = array_column($linha['atividades'], 'atividade_id');
        return $nela !== [] && array_diff($nela, $suas) === [];
    }

    /** Why nobody may be taken off this place, which the leader sees, in words; null: they may. @param int[] $suas */
    public static function porqueFica(array $linha, array $suas, string $agora): ?string
    {
        return match (true) {
            !self::soDelas($linha, $suas) => 'Este lugar também é de outra área. Quem muda é o RH.',
            $linha['fim'] !== null && $linha['fim'] <= $agora => 'Este lugar já terminou. Se algo precisa mudar, fale com o RH.',
            default => null,
        };
    }

    /** May somebody be taken off this place? @param array<string, mixed>|null $linha null: there is no such place in the round */
    public function conferirSaida(?array $linha): void
    {
        if ($linha === null || !self::soDelas($linha, $this->suas)) {
            throw AcessoRodada::recusar();
        }
        $porque = self::porqueFica($linha, $this->suas, $this->agora);
        if ($porque !== null) {
            throw new Recusado(Recusado::ESTADO, $porque);
        }
    }

    /** May somebody who left $deixou go to $linha? @param array<string, mixed>|null $deixou null: they had no place */
    public function conferirEntrada(?array $deixou, array $linha): void
    {
        if ($deixou === null || !self::soDelas($linha, $this->suas)) {
            throw AcessoRodada::recusar();
        }
        $quando = static fn(array $l): array => [$l['dia'], $l['inicio'], $l['fim']];
        if ($quando($deixou) !== $quando($linha)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Aqui as pessoas só mudam de lugar no mesmo dia e no mesmo horário. Para mudar mais que isso, fale com o RH.');
        }
    }

    /**
     * What is not right about somebody in the new place.
     *
     * @param array<string, string> $avisos see Retrato::avisosPorCodigo()
     * @param string|null $impede see Retrato::impede()
     * @return array{0: string[], 1: string[]} what the leader reads and confirms, and what only HR reads
     * @throws Recusado ESTADO: nobody but HR can solve it
     */
    public function separar(array $avisos, ?string $impede): array
    {
        if ($impede !== null || isset($avisos[Retrato::NAO_CONTA])) { // Without the sign-up, nobody knows whether HR keeps them away.
            throw new Recusado(Recusado::ESTADO, self::FALE_COM_O_RH);
        }
        if (isset($avisos[Retrato::SOBREPOE])) {
            throw new Recusado(Recusado::ESTADO, 'Quem iria para este lugar já trabalha em outro neste horário. Fale com o RH.');
        }
        $sabe = array_intersect_key($avisos, array_flip(self::SABE));
        return [array_values($sabe), array_values(array_diff_key($avisos, $sabe))];
    }

    /**
     * What HR will read about it. A leader gives no reason.
     *
     * @param string[] $confirmou what the leader read and said yes to
     * @param string[] $naoLeu what was kept for HR
     */
    public static function registro(array $confirmou, array $naoLeu): ?string
    {
        $partes = [...($confirmou === [] ? [] : ['[Confirmado: ' . implode(' ', $confirmou) . ']']), ...($naoLeu === [] ? [] : ['[Quem lidera não leu: ' . implode(' ', $naoLeu) . ']'])];
        return $partes === [] ? null : mb_substr(implode(' ', $partes), 0, 500);
    }
}
