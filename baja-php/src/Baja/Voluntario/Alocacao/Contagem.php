<?php
declare(strict_types=1);

namespace Baja\Voluntario\Alocacao;

use Baja\Voluntario\LinhasDemanda;

/**
 * "4 de 5": how many people are in an activity on a day, against how many were
 * asked for (BAJAAPP-174). The only place that counts this, so that HR, who
 * leads the activity and everybody else read the same.
 *
 * AN EXTRA PERSON FILLS AN EMPTY PLACE. The demand asks for 4, 3 came, and HR
 * made an extra place for Ana: "4 de 4". On which line each one is does not
 * matter to whoever needs hands at the tent.
 *
 * WHAT THE NUMBER DOES NOT SAY comes after it. Each place the demand asks for
 * is given to somebody who is there and is right for it, as many as possible.
 * The places nobody is right for are what is missing:
 *
 *     4 de 4, falta 1 juiz                      a rank, Comitê or a credential
 *     4 de 4, falta 1 das 13:00 às 18:00        when not all have the same hours
 *
 * Who is on the default activity of the day is counted apart (no_padrao):
 * nobody asked for a number of them.
 *
 * A line of two activities counts in both, with its people. A closed line asks
 * for nobody, but whoever is still on it is there.
 *
 * @phpstan-type Conta array{dia: ?string, atividade_id: int, atividade: string, pessoas: int, pedidas: int, no_padrao: int, faltam: list<array{demanda_id: int, quantas: int, o_que: string}>, texto: ?string}
 *         pessoas: who is there, without no_padrao. pedidas: how many were asked for.
 *         faltam: only what the two numbers do not say. o_que: in words, "juiz" or "das 13:00 às 18:00".
 *         texto: all of it in words, without no_padrao; null: nobody asked for and nobody there
 */
final class Contagem
{
    /** @var array<string, int> "line/number" of a place the demand asks for => who was given it (candidatura_id) */
    private array $dadas = [];

    /**
     * @param array<int, array<string, mixed>> $pedidas the open lines of the demand, of one activity and one day, by demanda_id
     * @param array<int, int> $pessoas candidatura_id => the line they are on
     */
    private function __construct(private Retrato $retrato, private array $pedidas, private array $pessoas)
    {
    }

    /** @return array<string, Conta> by "day activity", as in "2027-03-20 15" (chave()): each activity that has a line on that day, in the order of the lines */
    public static function de(Retrato $retrato): array
    {
        $naLinha = [];
        foreach ($retrato->lugares() as $candidaturaId => $demandas) {
            foreach ($demandas as $demandaId) {
                $naLinha[$demandaId][$candidaturaId] = $demandaId;
            }
        }
        $grupos = [];
        foreach ($retrato->linhas() as $id => $l) {
            $gente = $naLinha[$id] ?? [];
            if ($l['estado'] !== 'aberta' && $gente === []) {
                continue;
            }
            foreach ($l['atividades'] as $a) {
                $g = &$grupos[self::chave($l['dia'], $a['atividade_id'])];
                $g ??= ['dia' => $l['dia'], 'atividade_id' => $a['atividade_id'], 'atividade' => $a['nome'], 'linhas' => [], 'gente' => [], 'no_padrao' => 0];
                if ($l['tipo'] === LinhasDemanda::PADRAO) {
                    $g['no_padrao'] += count($gente);
                } else {
                    $g['linhas'][$id] = $l;
                    $g['gente'] += $gente;
                }
                unset($g);
            }
        }
        return array_map(static function (array $g) use ($retrato): array {
            $pedidas = array_filter($g['linhas'], static fn(array $l) => $l['tipo'] === LinhasDemanda::PEDIDA && $l['estado'] === 'aberta');
            $conta = ['pessoas' => count($g['gente']), 'pedidas' => array_sum(array_column($pedidas, 'quantidade')), 'no_padrao' => $g['no_padrao']];
            $horas = array_unique(array_map(static fn(array $l) => "{$l['inicio']} {$l['fim']}", $g['linhas']));
            $faltam = (new self($retrato, $pedidas, $g['gente']))->faltam(count($horas) > 1);
            return array_diff_key($g, ['linhas' => 0, 'gente' => 0]) + $conta + ['faltam' => $faltam, 'texto' => self::texto($conta, $faltam)];
        }, $grupos);
    }

    public static function chave(?string $dia, int $atividadeId): string
    {
        return "$dia $atividadeId";
    }

    /**
     * Gives the places, first the ones that ask for something: a judge who is there is never counted as anybody while "1 juiz" is missing.
     *
     * @param bool $comHoras not everybody is there at the same hours, so say which hours are missing
     * @return list<array{demanda_id: int, quantas: int, o_que: string}>
     */
    private function faltam(bool $comHoras): array
    {
        $exigem = array_filter($this->pedidas, self::exige(...));
        foreach ([$exigem, array_diff_key($this->pedidas, $exigem)] as $linhas) {
            foreach ($linhas as $id => $l) { // Each one keeps the place they are on, so that it is never the one that seems empty.
                $suas = array_filter(array_keys($this->pessoas, $id, true), fn(int $c) => !in_array($c, $this->dadas, true) && $this->serve($c, $id));
                foreach (array_slice($suas, 0, $l['quantidade']) as $n => $candidaturaId) {
                    $this->dadas["$id/$n"] = $candidaturaId;
                }
            }
            foreach ($linhas as $id => $l) {
                for ($n = 0; $n < $l['quantidade']; $n++) {
                    $vistas = [];
                    isset($this->dadas["$id/$n"]) || $this->dar("$id/$n", $vistas);
                }
            }
        }
        $faltam = [];
        foreach ($this->pedidas as $id => $l) {
            $vazias = $l['quantidade'] - count(array_filter(array_keys($this->dadas), static fn(string $lugar) => (int) $lugar === $id));
            $oQue = trim(self::emPalavras($l) . ($comHoras ? ' das ' . substr((string) $l['inicio'], 11, 5) . ' às ' . substr((string) $l['fim'], 11, 5) : ''));
            if ($vazias > 0 && $oQue !== '') {
                $faltam[] = ['demanda_id' => $id, 'quantas' => $vazias, 'o_que' => $oQue];
            }
        }
        return $faltam;
    }

    /**
     * Finds somebody for this place. If whoever is right for it already has another, they change when that other one has somebody else (Kuhn's algorithm).
     *
     * @param array<int, true> $vistas who was already tried
     */
    private function dar(string $lugar, array &$vistas): bool
    {
        foreach (array_keys($this->pessoas) as $candidaturaId) {
            if (isset($vistas[$candidaturaId]) || !$this->serve($candidaturaId, (int) $lugar)) {
                continue;
            }
            $vistas[$candidaturaId] = true;
            $outro = array_search($candidaturaId, $this->dadas, true);
            if ($outro === false || $this->dar($outro, $vistas)) {
                $this->dadas[$lugar] = $candidaturaId;
                return true;
            }
        }
        return false;
    }

    /** Is this person there during the hours of the line, and what it asks for? */
    private function serve(int $candidaturaId, int $demandaId): bool
    {
        [$l, $sua] = [$this->pedidas[$demandaId], $this->retrato->linhas()[$this->pessoas[$candidaturaId]]];
        if ($l['inicio'] !== null && $sua['inicio'] !== null && ($sua['inicio'] >= $l['fim'] || $sua['fim'] <= $l['inicio'])) {
            return false;
        }
        return !self::exige($l) || ($this->retrato->pessoa($candidaturaId) !== null && $this->retrato->naoServe($candidaturaId, $demandaId) === []);
    }

    private static function exige(array $linha): bool
    {
        return $linha['comite'] || $linha['cargo'] !== null || $linha['credencial'] !== null;
    }

    /** What the line asks for: "juiz", "assessor técnico ou acima com CNH", "do Comitê". Empty: anybody. */
    private static function emPalavras(array $linha): string
    {
        $cargo = $linha['cargo'] === null ? '' : self::minusculas($linha['cargo']['nome']) . ($linha['cargo']['exato'] ? '' : ' ou acima');
        return trim(($linha['comite'] ? 'do Comitê' : $cargo) . ($linha['credencial'] === null ? '' : " com {$linha['credencial']['nome']}"));
    }

    /** "Assessor Técnico" in the middle of a sentence. An abbreviation stays as it is. */
    private static function minusculas(string $nome): string
    {
        return implode(' ', array_map(static fn(string $p) => mb_strlen($p) > 1 && mb_strtoupper($p) === $p ? $p : mb_strtolower($p), explode(' ', $nome)));
    }

    /**
     * @param array{pessoas: int, pedidas: int} $conta
     * @param list<array{quantas: int, o_que: string}> $faltam
     */
    private static function texto(array $conta, array $faltam): ?string
    {
        if ($conta['pedidas'] === 0) {
            return $conta['pessoas'] === 0 ? null : $conta['pessoas'] . ($conta['pessoas'] === 1 ? ' pessoa' : ' pessoas') . ', nenhuma pedida';
        }
        // HR chooses the names of the ranks, so their plural is not known: "faltam 2 (juiz)".
        $partes = array_map(static fn(array $f) => $f['quantas'] === 1 || preg_match('/^(do|das|com) /', $f['o_que']) === 1 ? "{$f['quantas']} {$f['o_que']}" : "{$f['quantas']} ({$f['o_que']})", $faltam);
        $ultima = array_pop($partes);
        $lista = $partes === [] ? $ultima : implode(', ', $partes) . " e $ultima";
        return "{$conta['pessoas']} de {$conta['pedidas']}" . ($faltam === [] ? '' : ($faltam[0]['quantas'] === 1 ? ', falta ' : ', faltam ') . $lista);
    }
}
