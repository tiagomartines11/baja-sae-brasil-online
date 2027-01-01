<?php
declare(strict_types=1);

namespace Baja\Voluntario\Alocacao;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\LinhasDemanda;
use DateTimeImmutable;

/**
 * One change of the allocation, step by step, before anything is saved
 * (BAJAAPP-119). A swap, for example:
 *
 *     tirar(Ana, Projeto)   tirar(Bia, Final)   por(Ana, Final)   por(Bia, Projeto)
 *
 * Each step changes only $retrato, the copy in memory, and is refused at once
 * when no reason could make it right. conferir() then asks for the
 * confirmation and the reason, and gravar() saves all of it.
 *
 * WHOEVER LEAVES A PLACE THAT HAS STARTED was there until some hour, or never
 * came. HR says which. The hours they worked stay with them (trabalhou_de and
 * trabalhou_ate), and on the same day they are somewhere else only from then on.
 *
 * IT KNOWS NOBODY'S NAME, because its refusals become messages and records.
 *
 * SOMEBODY WHO LEADS AN ACTIVITY may do less ($alcada, see AlcadaLider). Every
 * step asks, and what they may not read goes to $soRh, for the record.
 */
final class Plano
{
    private const CONFIRMAR = 'Falta a sua confirmação: %s Para fazer mesmo assim, confirme e diga o motivo.';

    /** @var array<int, array{confirmar: string[], ate_sugerido: ?string}> by candidatura_id: everybody this touches */
    private array $pessoas = [];
    /** @var array<int, string[]> candidatura_id => what is not right about them, and the leader who makes the change does not read */
    private array $soRh = [];
    /** @var list<array{0: int, 1: int, 2: array{0: string, 1: string}|null}> who leaves which line, and from when until when they worked there */
    private array $saem = [];
    /** @var list<array{0: int, 1: int}> */
    private array $entram = [];
    /** @var array<int, int> demanda_id => how many left it here. Somebody else may take their place, also when nobody new could: a swap needs no room */
    private array $vagou = [];
    /** @var array<int, array{atividade_id: int, dia: ?string, inicio: ?string, fim: ?string}> extra places to make, by a number below zero that stands for them until they are saved */
    private array $novas = [];

    /**
     * @param array<int, string|null> $estados candidatura_id => where they are in the round, just read and locked
     * @param string $agora AAAA-MM-DD HH:MM:SS
     * @param AlcadaLider|null $alcada the limits of the leader who makes the change; null: HR does
     */
    public function __construct(public readonly Retrato $retrato, private Mudanca $como, private array $estados, private string $agora, private ?AlcadaLider $alcada = null)
    {
    }

    /** @return array<int, array{confirmar: string[], ate_sugerido: ?string}> */
    public function pessoas(): array
    {
        return $this->pessoas;
    }

    /** Does it make a place the demand did not ask for? */
    public function aMao(): bool
    {
        return $this->novas !== [];
    }

    /** @return string[] everything HR has to know before saying yes */
    public function confirmar(): array
    {
        return array_values(array_unique(array_merge(...array_values(array_column($this->pessoas, 'confirmar')))));
    }

    /** One more thing HR has to know about this person. */
    public function perguntar(int $candidaturaId, string $oQue): void
    {
        $this->pessoas[$candidaturaId]['confirmar'][] = $oQue;
    }

    /** @throws Recusado ESTADO: they are not there any more. VALOR_INVALIDO: the hour until which they worked is missing, or is not possible */
    public function tirar(int $candidaturaId, int $demandaId): void
    {
        $this->alcada?->conferirSaida($this->retrato->linhas()[$demandaId] ?? null);
        if (!in_array($demandaId, $this->retrato->lugares()[$candidaturaId] ?? [], true)) {
            throw new Recusado(Recusado::ESTADO, 'Esta pessoa não está mais neste lugar. Veja de novo o quadro.');
        }
        [$sugerido, $trabalhou] = $this->trabalhou($candidaturaId, $demandaId);
        $this->retrato->tirar($candidaturaId, $demandaId, $trabalhou);
        $this->saem[] = [$candidaturaId, $demandaId, $trabalhou];
        $this->vagou[$demandaId] = ($this->vagou[$demandaId] ?? 0) + 1;
        $this->pessoas[$candidaturaId] = ['confirmar' => $this->pessoas[$candidaturaId]['confirmar'] ?? [], 'ate_sugerido' => $sugerido];
    }

    /**
     * @param bool $soSeCouber refuses also what HR could confirm, for when nobody is there to ask
     * @throws Recusado EM_USO: no room. ESTADO: no place in the round, already somewhere that day, or the day has no default activity. VALOR_INVALIDO: an activity they are kept away from,
     *         the same place again, or it would end before they get there. NAO_EXISTE. CONFIRMAR: only with $soSeCouber
     */
    public function por(int $candidaturaId, Lugar $para, bool $soSeCouber = false): void
    {
        if (!in_array(EstadoCandidatura::tryFrom((string) ($this->estados[$candidaturaId] ?? '')), EstadoCandidatura::COM_LUGAR, true)) {
            throw new Recusado(Recusado::ESTADO, 'Esta pessoa não tem lugar nesta rodada: chame-a da lista de espera antes.');
        }
        [$linha, $nova, $confirmar] = match ($para->tipo) {
            'linha' => [$this->comVaga($para->id), null, []],
            'padrao' => [$this->doPadrao((string) $para->dia), null, []],
            'atividade' => $this->daAtividade($candidaturaId, $para),
            'mesmas_horas' => $this->nasMesmasHoras($candidaturaId, (int) $para->id),
            'nenhum' => throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha para onde a pessoa vai.'),
        };
        $id = $linha['demanda_id'];
        $this->alcada?->conferirEntrada($this->deixou($candidaturaId), $linha);
        if (in_array([$candidaturaId, $id], array_map(static fn(array $s) => [$s[0], $s[1]], $this->saem), true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha outro lugar: é o mesmo em que a pessoa já está.');
        }
        if ($this->retrato->linhaDoDia($candidaturaId, $linha['dia']) !== null) {
            throw new Recusado(Recusado::ESTADO, $linha['dia'] === null ? 'Esta pessoa já tem um lugar nesta rodada. Mude-a de lugar.' : 'Esta pessoa já tem um lugar neste dia. Mude-a de lugar.');
        }
        $retrato = $nova === null ? $this->retrato : $this->retrato->com($linha);
        $impede = $retrato->impede($candidaturaId, $id);
        $avisos = [...$retrato->avisosPorCodigo($candidaturaId, $id), ...$confirmar];
        [$confirmar, $soRh] = $this->alcada?->separar($avisos, $impede) ?? [array_values($avisos), []];
        if ($impede !== null) {
            throw new Recusado(Recusado::VALOR_INVALIDO, $impede);
        }
        if ($linha['fim'] !== null && $retrato->inicio($candidaturaId, $id) >= $linha['fim']) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O novo lugar termina antes da hora em que a pessoa saiu do outro. Se ela não trabalhou no outro, diga isso.');
        }
        if ($soSeCouber && $confirmar !== []) {
            throw new Recusado(Recusado::CONFIRMAR, sprintf(self::CONFIRMAR, implode(' ', $confirmar)));
        }
        if ($nova !== null) {
            $this->novas[$id] = $nova;
            $this->retrato->acrescentar($linha);
        }
        $this->retrato->por($candidaturaId, $id);
        $this->entram[] = [$candidaturaId, $id];
        $this->soRh[$candidaturaId] = $soRh;
        $this->vagou[$id] = max(0, ($this->vagou[$id] ?? 0) - 1);
        $this->pessoas[$candidaturaId] = ['confirmar' => [...($this->pessoas[$candidaturaId]['confirmar'] ?? []), ...$confirmar], 'ate_sugerido' => $this->pessoas[$candidaturaId]['ate_sugerido'] ?? null];
    }

    /** @return array<int, list<array<string, mixed>>> candidatura_id => what the places they go to say, without numbers that change when it is saved. For the fingerprint of the change */
    public function destinos(): array
    {
        $destinos = [];
        foreach ($this->entram as [$c, $id]) {
            $l = $this->retrato->linhas()[$id];
            $destinos[$c][] = [$l['tipo'], $l['dia'], $l['inicio'], $l['fim'], array_column($l['atividades'], 'atividade_id')];
        }
        return $destinos;
    }

    /** @throws Recusado CONFIRMAR: HR has to say yes. VALOR_INVALIDO: the reason for it is missing. An extra place alone needs none */
    public function conferir(): void
    {
        if ($this->alcada !== null) { // Who leads an activity says yes, and gives no reason.
            if ($this->confirmar() !== [] && !$this->como->mesmoAssim) {
                throw new Recusado(Recusado::CONFIRMAR, 'Leia e confirme antes de salvar: ' . implode(' ', $this->confirmar()));
            }
            return;
        }
        Confirmacao::motivo($this->confirmar(), $this->como->motivo, $this->como->mesmoAssim, self::CONFIRMAR);
    }

    /** Saves it. Inside the transaction that read $retrato. */
    public function gravar(Banco $banco, int $rodadaId): void
    {
        $autor = $this->como->autor->getUserId();
        foreach ($this->saem as [$c, $id, $trabalhou]) {
            $mudou = $banco->executar(
                'UPDATE voluntario_alocacao SET encerrada_em = ?, encerrada_por = ?, encerrada_motivo = ?, trabalhou_de = ?, trabalhou_ate = ? WHERE candidatura_id = ? AND demanda_id = ? AND encerrada_em IS NULL',
                [$this->agora, $autor, Confirmacao::motivo([], $this->como->motivo, true, ''), $trabalhou[0] ?? null, $trabalhou[1] ?? null, $c, $id]
            );
            if ($mudou !== 1) { // They left the round at this very moment, from their own page.
                throw new Recusado(Recusado::ESTADO, 'Esta pessoa não está mais neste lugar. Veja de novo o quadro.');
            }
        }
        $ids = [];
        foreach ($this->novas as $provisorio => $n) {
            $ids[$provisorio] = $banco->inserir('voluntario_demanda', ['rodada_id' => $rodadaId, 'tipo' => LinhasDemanda::MAO, 'dia' => $n['dia'], 'inicio' => $n['inicio'], 'fim' => $n['fim'], 'quantidade' => 1, 'autor_id' => $autor, 'criado_em' => $this->agora]);
            $banco->inserir('voluntario_demanda_atividade', ['demanda_id' => $ids[$provisorio], 'ordem' => 1, 'atividade_id' => $n['atividade_id']]);
        }
        foreach ($this->entram as [$c, $id]) {
            $motivo = $this->alcada === null ? Confirmacao::motivo($this->pessoas[$c]['confirmar'], $this->como->motivo, true, '') : AlcadaLider::registro($this->pessoas[$c]['confirmar'], $this->soRh[$c]);
            $banco->inserir('voluntario_alocacao', ['candidatura_id' => $c, 'demanda_id' => $ids[$id] ?? $id, 'origem' => $this->alcada === null ? 'rh' : 'lider', 'autor_id' => $autor, 'criado_em' => $this->agora, 'motivo' => $motivo]);
        }
    }

    /** The line this person leaves in this change; null: none so far. */
    private function deixou(int $candidaturaId): ?array
    {
        $suas = array_filter($this->saem, static fn(array $s) => $s[0] === $candidaturaId);
        return $suas === [] ? null : $this->retrato->linhas()[end($suas)[1]];
    }

    /** The day of a leader's change: it is always one. In a round of reports, null. */
    public function dia(): ?string
    {
        return $this->saem === [] ? null : $this->retrato->linhas()[$this->saem[0][1]]['dia'];
    }

    /** @return int[] every activity of the places that somebody leaves or takes */
    public function atividades(): array
    {
        $linhas = array_map(fn(array $x) => $this->retrato->linhas()[$x[1]], [...$this->saem, ...$this->entram]);
        return array_values(array_unique(array_merge(...array_map(static fn(array $l) => array_column($l['atividades'], 'atividade_id'), $linhas))));
    }

    /** @return array{0: ?string, 1: array{0: string, 1: string}|null} the hour to suggest ("HH:MM", null when the place has not started), and from when until when they worked there */
    private function trabalhou(int $candidaturaId, int $demandaId): array
    {
        $l = $this->retrato->linhas()[$demandaId];
        $inicio = $this->retrato->inicio($candidaturaId, $demandaId);
        $resposta = $this->como->trabalhouAte[$candidaturaId] ?? null;
        $limite = $inicio === null ? null : substr(min($this->agora, $l['fim']), 0, 16) . ':00';
        if ($inicio === null || $limite <= $inicio) {
            return is_string($resposta) ? throw new Recusado(Recusado::VALOR_INVALIDO, 'Este lugar ainda não começou, então ninguém trabalhou nele.') : [null, null];
        }
        $sugerido = substr($limite, 11, 5);
        if ($resposta === null && !$this->como->ensaio) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Este lugar já começou. Diga até que horas a pessoa trabalhou nele, ou que ela não trabalhou.');
        }
        if ($resposta === false) {
            return [$sugerido, null];
        }
        $resposta ??= $sugerido;
        if (!is_string($resposta) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $resposta) !== 1) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Escreva a hora assim: 12:30.');
        }
        $ate = substr($inicio, 0, 10) . " $resposta:00";
        if ($ate < $inicio && substr($l['fim'], 0, 10) > substr($inicio, 0, 10)) { // The place goes past midnight.
            $ate = (new DateTimeImmutable($ate))->modify('+1 day')->format('Y-m-d H:i:s');
        }
        if ($ate <= $inicio || $ate > $limite) {
            throw new Recusado(Recusado::VALOR_INVALIDO, sprintf('A pessoa trabalhou neste lugar até alguma hora depois das %s e até as %s. Se ela não trabalhou, diga isso.', substr($inicio, 11, 5), $sugerido));
        }
        return [$sugerido, [$inicio, $ate]];
    }

    private function comVaga(int $demandaId): array
    {
        $l = $this->retrato->linhas()[$demandaId] ?? throw new Recusado(Recusado::NAO_EXISTE, 'Este lugar não é desta rodada.');
        if (($this->vagou[$demandaId] ?? 0) === 0 && !LinhasDemanda::temVaga($l)) {
            throw new Recusado(Recusado::EM_USO, 'Este lugar já foi preenchido ou foi fechado. Veja de novo o quadro.');
        }
        return $l;
    }

    private function doPadrao(string $dia): array
    {
        foreach ($this->retrato->linhas() as $l) {
            if ($l['tipo'] === LinhasDemanda::PADRAO && $l['estado'] === 'aberta' && $l['dia'] === $dia) {
                return LinhasDemanda::temVaga($l) || ($this->vagou[$l['demanda_id']] ?? 0) > 0 ? $l : throw new Recusado(Recusado::EM_USO, 'A atividade padrão deste dia já tem o máximo de pessoas.');
            }
        }
        throw new Recusado(Recusado::ESTADO, 'Este dia não tem atividade padrão.');
    }

    /** Another activity, on the day and at the hours of the place this person leaves. @return array{0: array<string, mixed>, 1: ?array<string, mixed>, 2: array<string, string>} as daAtividade() */
    private function nasMesmasHoras(int $candidaturaId, int $atividadeId): array
    {
        $deixou = $this->deixou($candidaturaId) ?? throw new Recusado(Recusado::ESTADO, 'Esta pessoa não está mais neste lugar. Veja de novo o quadro.');
        if (array_column($deixou['atividades'], 'atividade_id') === [$atividadeId]) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha outra atividade: a pessoa já está nesta.');
        }
        $hora = static fn(string $campo): ?string => $deixou['horas_proprias'] ? substr($deixou[$campo], 11, 5) : null;
        $achou = $this->daAtividade($candidaturaId, Lugar::atividade($atividadeId, $deixou['dia'], $hora('inicio'), $hora('fim')));
        foreach ($achou[1] === null ? [] : $this->retrato->linhas() as $l) { // Before making an extra place: is it the default activity of the day?
            if ($l['tipo'] === LinhasDemanda::PADRAO && array_column($l['atividades'], 'atividade_id') === [$atividadeId] && [$l['dia'], $l['inicio'], $l['fim']] === [$deixou['dia'], $deixou['inicio'], $deixou['fim']] && LinhasDemanda::temVaga($l)) {
                return [$l, null, []];
            }
        }
        return $achou;
    }

    /** @return array{0: array<string, mixed>, 1: array{atividade_id: int, dia: ?string, inicio: ?string, fim: ?string}|null, 2: array<string, string>} the line, what to save when it is an extra place, and what the demand asks for that the person is not */
    private function daAtividade(int $candidaturaId, Lugar $para): array
    {
        $atividade = $this->retrato->atividades()[$para->id] ?? throw new Recusado(Recusado::NAO_EXISTE, 'Esta atividade não é desta rodada.');
        [$inicio, $fim] = LinhasDemanda::horas($this->retrato->rodada, $para->dia, $para->inicio, $para->fim);
        $horas = $inicio !== null ? [$inicio, $fim] : LinhasDemanda::diaNormal($this->retrato->rodada, $para->dia);
        $pedidas = array_filter($this->retrato->linhas(), static fn(array $l) => $l['tipo'] === LinhasDemanda::PEDIDA && $l['estado'] === 'aberta' && $l['dia'] === $para->dia && array_column($l['atividades'], 'atividade_id') === [$para->id]);
        $servem = array_filter($pedidas, fn(array $l) => $this->retrato->naoServe($candidaturaId, $l['demanda_id']) === []);
        foreach ($servem as $l) {
            if ([$l['inicio'], $l['fim']] === $horas && LinhasDemanda::temVaga($l)) {
                return [$l, null, []];
            }
        }
        $nova = [
            'demanda_id' => -1 - count($this->novas), 'dia' => $para->dia, 'inicio' => $horas[0], 'fim' => $horas[1], 'horas_proprias' => $inicio !== null, 'tipo' => LinhasDemanda::MAO, 'quantidade' => 1, 'ocupadas' => 0,
            'estado' => 'aberta', 'comite' => false, 'cargo' => null, 'credencial' => null, 'atividades' => [$atividade], 'nota' => null,
        ];
        return [$nova, ['atividade_id' => $para->id, 'dia' => $para->dia, 'inicio' => $inicio, 'fim' => $fim], $pedidas !== [] && $servem === [] ? $this->retrato->naoServe($candidaturaId, array_key_first($pedidas)) : []];
    }
}
