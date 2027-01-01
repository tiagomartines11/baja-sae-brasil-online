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
 * Each of these has a code, because somebody who leads an activity may not
 * read all of them (AlcadaLider).
 *
 * The words never have personal data: they end up in messages and records.
 */
final class Retrato
{
    /** The codes of avisosPorCodigo(). */
    public const NAO_CONTA = 'nao_conta';
    public const NAO_PODE = 'nao_pode';
    public const SEM_DIAS = 'sem_dias';
    public const FORA_DO_HORARIO = 'fora_do_horario';
    public const CARGO = 'cargo';
    public const CREDENCIAL = 'credencial';
    public const EQUIPES = 'equipes';
    public const CADASTRO = 'cadastro';
    public const SOBREPOE = 'sobrepoe';

    /** @var array<int, array<string, mixed>>|null */
    private ?array $pessoas = null;
    /** @var array<int, string[]>|null */
    private ?array $naoPodem = null;

    /**
     * @param array<string, mixed> $rodada its row
     * @param array<int, array<string, mixed>> $linhas see LinhasDemanda::daRodada()
     * @param array<int, int[]> $lugares candidatura_id => the lines they are on
     * @param array<int, list<array{demanda_id: int, inicio: string, fim: string}>> $feitas candidatura_id => the lines they left after working there, and from when until when
     * @param array<int, array{atividade_id: int, atividade_catalogo_id: int, codigo: string, nome: string}> $atividades of the round
     * @param array<int, array{id: int, nome: string, topo_id: int, topo: ?string}> $nomes see Conteudo::nomes()
     * @param Closure(): array<int, array<string, mixed>> $lerPessoas see Entrada::pessoas(). Only called when something asks about a person
     * @param Closure(): array<int, string[]> $lerNaoPodem the days each person said they cannot, by candidatura_id
     */
    public function __construct(
        public readonly array $rodada,
        private array $linhas,
        private array $lugares,
        private array $feitas,
        private readonly array $atividades,
        private readonly array $nomes,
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

    /** @return array<int, array{atividade_id: int, atividade_catalogo_id: int, codigo: string, nome: string}> of the round, by atividade_id */
    public function atividades(): array
    {
        return $this->atividades;
    }

    /** @return list<array<string, mixed>> the lines this person left after working there: as in linhas(), and inicio and fim are the hours they worked */
    public function feitas(int $candidaturaId): array
    {
        return array_map(fn(array $f) => $f + $this->linhas[$f['demanda_id']], $this->feitas[$candidaturaId] ?? []);
    }

    /** From when this person is on that line: from its start, or from when they left another one on the same day. */
    public function inicio(int $candidaturaId, int $demandaId): ?string
    {
        $l = $this->linhas[$demandaId];
        $saiu = $l['inicio'] === null ? [] : array_column(array_filter($this->feitas($candidaturaId), static fn(array $f) => $f['dia'] === $l['dia']), 'fim');
        return $saiu === [] ? $l['inicio'] : max($l['inicio'], ...$saiu);
    }

    public function por(int $candidaturaId, int $demandaId): void
    {
        $this->lugares[$candidaturaId][] = $demandaId;
        $this->ocupar($demandaId, 1);
    }

    /** @param array{0: string, 1: string}|null $trabalhou from when until when they worked there; null: they did not */
    public function tirar(int $candidaturaId, int $demandaId, ?array $trabalhou = null): void
    {
        $this->lugares[$candidaturaId] = array_values(array_diff($this->lugares[$candidaturaId], [$demandaId]));
        $this->ocupar($demandaId, -1);
        if ($trabalhou !== null) {
            $this->feitas[$candidaturaId][] = ['demanda_id' => $demandaId, 'inicio' => $trabalhou[0], 'fim' => $trabalhou[1]];
        }
    }

    /** One line more. */
    public function acrescentar(array $linha): void
    {
        $this->linhas[$linha['demanda_id']] = $linha;
    }

    private function ocupar(int $demandaId, int $quantos): void
    {
        $this->linhas[$demandaId]['ocupadas'] += $quantos;
        $this->linhas[$demandaId]['estado'] = LinhasDemanda::estado($this->linhas[$demandaId]);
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
        return Conteudo::de(array_map(fn(int $id) => ['inicio' => $this->inicio($candidaturaId, $id)] + $this->linhas[$id], $this->lugares[$candidaturaId] ?? []), $this->nomes, $this->feitas($candidaturaId));
    }

    /** Would what they answered to this content still be true of what they would read now? See Conteudo::compromisso(). */
    public function mesmoCompromisso(int $candidaturaId, array $conteudo): bool
    {
        return Conteudo::compromisso($conteudo, $this->nomes) === Conteudo::compromisso($this->conteudo($candidaturaId), $this->nomes);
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
        return array_values($this->avisosPorCodigo($candidaturaId, $demandaId));
    }

    /** @return array<string, string> the same, by its code */
    public function avisosPorCodigo(int $candidaturaId, int $demandaId): array
    {
        $p = $this->pessoa($candidaturaId);
        if ($p === null) {
            return [self::NAO_CONTA => 'Esta inscrição não conta: veja se a pessoa tem outra.'];
        }
        $l = ['inicio' => $this->inicio($candidaturaId, $demandaId)] + $this->linhas[$demandaId];
        $this->naoPodem ??= ($this->lerNaoPodem)();
        $podeTudo = static fn(): bool => Disponibilidade::de(array_map(static fn(array $q) => ['inicio' => $q[0], 'fim' => $q[1]], $p['periodos']))->cobre($l['inicio'], $l['fim']);
        $avisos = [
            self::NAO_PODE => in_array($l['dia'], $this->naoPodem[$candidaturaId] ?? [], true) ? 'A pessoa respondeu que não pode neste dia.' : null,
            self::SEM_DIAS => $l['dia'] !== null && $p['periodos'] === [] ? 'A pessoa não disse em que dias pode ir.' : null,
            self::FORA_DO_HORARIO => $l['dia'] !== null && $p['periodos'] !== [] && !$podeTudo() ? 'Fora dos dias ou horários que a pessoa informou.' : null,
            ...$this->naoServe($candidaturaId, $demandaId),
            self::EQUIPES => ($p['relacao']['resultado'] ?? null) === RelacoesEquipe::AGUARDA ? 'Falta avaliar o que a pessoa respondeu sobre vínculo com equipes.' : null,
            self::CADASTRO => $p['cadastro'] !== EstadoCadastro::APROVADO->value ? 'O cadastro de voluntário não está aprovado.' : null,
        ];
        $junto = [];
        foreach ($this->lugares[$candidaturaId] ?? [] as $id) {
            $o = $this->linhas[$id];
            if ($id !== $demandaId && $l['inicio'] !== null && $o['inicio'] !== null && $l['inicio'] < $o['fim'] && $o['inicio'] < $l['fim']) {
                $junto[] = 'ao do dia ' . date('d/m', (int) strtotime($o['dia']));
            }
        }
        return array_filter($avisos) + ($junto === [] ? [] : [self::SOBREPOE => 'O horário se sobrepõe ' . implode(' e ', $junto) . '.']);
    }

    /** @return array<string, string> by its code, in words, what the line asks for that they are not, or do not have: Comitê, a rank, a credential */
    public function naoServe(int $candidaturaId, int $demandaId): array
    {
        [$l, $p] = [$this->linhas[$demandaId], $this->pessoa($candidaturaId)];
        return $p === null ? [] : array_filter([
            self::CARGO => Motor::aceita(['credencial' => null] + $l, $p) ? null : self::porqueNaoServe($l, $p),
            self::CREDENCIAL => Motor::aceita(['comite' => false, 'cargo' => null] + $l, $p) ? null : 'Não tem a credencial que o lugar pede.',
        ]);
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
