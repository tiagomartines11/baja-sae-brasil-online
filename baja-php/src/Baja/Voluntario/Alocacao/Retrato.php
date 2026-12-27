<?php
declare(strict_types=1);

namespace Baja\Voluntario\Alocacao;

use Baja\Voluntario\Disponibilidade;
use Baja\Voluntario\EstadoCadastro;
use Baja\Voluntario\LinhasDemanda;
use Baja\Voluntario\RelacoesEquipe;
use Baja\Voluntario\Selecao\Motor;
use Closure;

/**
 * The allocation of a round at one moment: the lines, who is on each, and
 * what is known about these people (BAJAAPP-119). Made by Retratos.
 *
 * It answers "what if" without writing anything: por() and tirar() move
 * people in this picture only, com() and comHoras() change lines in a copy.
 *
 * WHAT IS NOT RIGHT comes in two kinds, and this is the only place that says
 * which is which:
 *
 *     impede()   nobody may do it: the activity is one they are kept away from
 *     avisos()   somebody of HR may, saying why: outside their days, hours
 *                that overlap, not what the line asks for (Comitê, a rank, a
 *                credential), answer about teams not evaluated, registration
 *                not approved
 *
 * The words never have personal data: they end up in messages and records.
 */
final class Retrato
{
    /** @var array<int, array<string, mixed>>|null */
    private ?array $pessoas = null;
    /** @var array<int, string[]>|null */
    private ?array $naoPodem = null;

    /**
     * @param array<string, mixed> $rodada its row
     * @param array<int, array<string, mixed>> $linhas see LinhasDemanda::daRodada()
     * @param array<int, int[]> $lugares candidatura_id => the lines they are on
     * @param array<int, array{id: int, nome: string}> $mostradas see Conteudo::mostradas()
     * @param Closure(): array<int, array<string, mixed>> $lerPessoas see Entrada::pessoas(). Only called when something asks about a person
     * @param Closure(): array<int, string[]> $lerNaoPodem the days each person said they cannot, by candidatura_id
     */
    public function __construct(
        public readonly array $rodada,
        private array $linhas,
        private array $lugares,
        private readonly array $mostradas,
        private readonly Closure $lerPessoas,
        private readonly Closure $lerNaoPodem,
    ) {
    }

    /** @return array<int, array<string, mixed>> */
    public function linhas(): array
    {
        return $this->linhas;
    }

    /** @return array<int, int[]> candidatura_id => demanda_id */
    public function lugares(): array
    {
        return $this->lugares;
    }

    /** What the selection knows about them; null when this sign-up does not count (they have another one in the same round, for example). */
    public function pessoa(int $candidaturaId): ?array
    {
        $this->pessoas ??= ($this->lerPessoas)();
        return $this->pessoas[$candidaturaId] ?? null;
    }

    /** The line they are on that day. In a round of reports the day is null. */
    public function linhaDoDia(int $candidaturaId, ?string $dia): ?int
    {
        foreach ($this->lugares[$candidaturaId] ?? [] as $id) {
            if ($this->linhas[$id]['dia'] === $dia) {
                return $id;
            }
        }
        return null;
    }

    public function por(int $candidaturaId, int $demandaId): void
    {
        $this->lugares[$candidaturaId][] = $demandaId;
        $this->linhas[$demandaId]['ocupadas']++;
    }

    public function tirar(int $candidaturaId, int $demandaId): void
    {
        $this->lugares[$candidaturaId] = array_values(array_diff($this->lugares[$candidaturaId], [$demandaId]));
        $this->linhas[$demandaId]['ocupadas']--;
    }

    /** The same, with this line changed. */
    public function com(array $linha): self
    {
        $novo = clone $this;
        $novo->linhas[$linha['demanda_id']] = $linha;
        return $novo;
    }

    /** The same, with other hours for the normal day: they are the hours of every line without its own. "HH:MM" */
    public function comHoras(string $inicio, string $fim): self
    {
        $novo = clone $this;
        foreach ($novo->linhas as $id => $l) {
            if (!$l['horas_proprias']) {
                [$novo->linhas[$id]['inicio'], $novo->linhas[$id]['fim']] = LinhasDemanda::diaNormal(['dia_comeca' => "$inicio:00", 'dia_termina' => "$fim:00"], $l['dia']);
            }
        }
        return $novo;
    }

    /** What they would read, if it were sent now. */
    public function conteudo(int $candidaturaId): array
    {
        return Conteudo::de(array_map(fn(int $id) => $this->linhas[$id], $this->lugares[$candidaturaId] ?? []), $this->mostradas);
    }

    /** Why nobody may put this person on this line; null: somebody may. */
    public function impede(int $candidaturaId, int $demandaId): ?string
    {
        $p = $this->pessoa($candidaturaId);
        return match (true) {
            $p === null => null,
            Motor::vinculoExclui($p) => 'O RH avaliou o vínculo com uma equipe: não elegível enquanto ele durar.',
            Motor::vedada($this->linhas[$demandaId], $p) => 'O RH decidiu que a pessoa fica fora desta atividade.',
            default => null,
        };
    }

    /**
     * What is not right about this person on this line, whether or not they are already there.
     *
     * @return string[] in words
     */
    public function avisos(int $candidaturaId, int $demandaId): array
    {
        $p = $this->pessoa($candidaturaId);
        if ($p === null) {
            return ['Esta inscrição não conta: veja se a pessoa tem outra.'];
        }
        $l = $this->linhas[$demandaId];
        $this->naoPodem ??= ($this->lerNaoPodem)();
        $avisos = [
            'A pessoa respondeu que não pode neste dia.' => in_array($l['dia'], $this->naoPodem[$candidaturaId] ?? [], true),
            'A pessoa não disse em que dias pode ir.' => $l['dia'] !== null && $p['periodos'] === [],
            'Fora dos dias ou horários que a pessoa informou.' => $l['dia'] !== null && $p['periodos'] !== []
                && !Disponibilidade::de(array_map(static fn(array $q) => ['inicio' => $q[0], 'fim' => $q[1]], $p['periodos']))->cobre($l['inicio'], $l['fim']),
            self::porqueNaoServe($l, $p) => !Motor::aceita(['credencial' => null] + $l, $p),
            'Não tem a credencial que o lugar pede.' => !Motor::aceita(['comite' => false, 'cargo' => null] + $l, $p),
            'Falta avaliar o que a pessoa respondeu sobre vínculo com equipes.' => ($p['relacao']['resultado'] ?? null) === RelacoesEquipe::AGUARDA,
            'O cadastro de voluntário não está aprovado.' => $p['cadastro'] !== EstadoCadastro::APROVADO->value,
        ];
        foreach ($this->lugares[$candidaturaId] ?? [] as $id) {
            $o = $this->linhas[$id];
            if ($id !== $demandaId && $l['inicio'] !== null && $o['inicio'] !== null && $l['inicio'] < $o['fim'] && $o['inicio'] < $l['fim']) {
                $avisos['O horário se sobrepõe ao do dia ' . date('d/m', (int) strtotime($o['dia'])) . '.'] = true;
            }
        }
        return array_keys(array_filter($avisos));
    }

    /** In words, for somebody who is not what the line asks for: Comitê, or a rank. */
    private static function porqueNaoServe(array $linha, array $p): string
    {
        return match (true) {
            $linha['comite'] => 'O lugar pede alguém do Comitê, e a pessoa não é Comitê neste evento.',
            Motor::aceita(['credencial' => null] + $linha, ['comite' => false] + $p) => 'A pessoa é Comitê neste evento, e conta como Comitê, não como o cargo que o lugar pede.',
            default => 'Não tem o cargo que o lugar pede.',
        };
    }
}
