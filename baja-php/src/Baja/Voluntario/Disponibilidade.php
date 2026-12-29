<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Recusado;
use DateTimeImmutable;

/**
 * When somebody can work: a set of periods, each with an optional note
 * (BAJAAPP-119).
 *
 *     "Saturday, only in the afternoon"     Sat 12:00 to Sun 00:00
 *     "Friday, except from 14:00 to 15:00"  Fri 00:00 to 14:00, Fri 15:00 to Sat 00:00
 *
 * The time is the clock on the wall at the event, with no time zone. A
 * period goes up to its end, without it: one that ends at 14:00 and one
 * that starts at 14:00 do not overlap. A whole day ends at 00:00 of the next.
 *
 * Periods are kept in order and never overlap. Two that do become one, with
 * both notes.
 */
final class Disponibilidade
{
    private const FORMATO = 'Y-m-d H:i:s';
    private const MAXIMO = 60;

    /** @param list<array{inicio: string, fim: string, nota: ?string}> $periodos in order, not overlapping */
    private function __construct(public readonly array $periodos)
    {
    }

    /**
     * @param mixed  $periodos [["inicio" => "2027-03-20 12:00", "fim" => "2027-03-21 00:00", "nota" => "..."], ...]
     * @param mixed  $exceto   times to take away, in the same form, without notes
     * @throws Recusado VALOR_INVALIDO
     */
    public static function de(mixed $periodos, mixed $exceto = []): self
    {
        $livres = self::unir(self::ler($periodos));
        foreach (self::ler($exceto) as $fora) {
            $restam = [];
            foreach ($livres as $p) {
                if ($fora['fim'] <= $p['inicio'] || $fora['inicio'] >= $p['fim']) {
                    $restam[] = $p;
                    continue;
                }
                if ($p['inicio'] < $fora['inicio']) {
                    $restam[] = ['fim' => $fora['inicio']] + $p;
                }
                if ($fora['fim'] < $p['fim']) {
                    $restam[] = ['inicio' => $fora['fim']] + $p;
                }
            }
            $livres = $restam;
        }
        return new self(array_map(static fn(array $p) => ['inicio' => $p['inicio'], 'fim' => $p['fim'], 'nota' => $p['nota']], $livres));
    }

    /** @param mixed $dias whole days, AAAA-MM-DD */
    public static function dosDias(mixed $dias): self
    {
        if (!is_array($dias)) {
            throw self::invalida();
        }
        return self::de(array_map(
            static fn(mixed $dia) => is_string($dia) && Datas::valida($dia) ? ['inicio' => "$dia 00:00", 'fim' => (new DateTimeImmutable($dia))->modify('+1 day')->format('Y-m-d 00:00')] : null,
            array_values($dias)
        ));
    }

    public function vazia(): bool
    {
        return $this->periodos === [];
    }

    /** Is the person free during all of this time? Two periods that touch count as one. */
    public function cobre(string $inicio, string $fim): bool
    {
        $ate = self::hora($inicio) ?? throw self::invalida();
        $fim = self::hora($fim) ?? throw self::invalida();
        foreach ($this->periodos as $p) {
            if ($p['inicio'] <= $ate && $p['fim'] > $ate) {
                $ate = $p['fim'];
            }
        }
        return $ate >= $fim;
    }

    /** Is any of it before the first day, or after the last? */
    public function saiDe(string $primeiroDia, string $ultimoDia): bool
    {
        $depois = (new DateTimeImmutable($ultimoDia))->modify('+1 day')->format('Y-m-d 00:00:00');
        return !$this->vazia() && ($this->periodos[0]['inicio'] < "$primeiroDia 00:00:00" || $this->periodos[count($this->periodos) - 1]['fim'] > $depois);
    }

    /** @return list<array{inicio: string, fim: string, nota: ?string}> */
    private static function ler(mixed $periodos): array
    {
        if (!is_array($periodos) || count($periodos) > self::MAXIMO) {
            throw self::invalida();
        }
        $lidos = [];
        foreach ($periodos as $p) {
            $inicio = self::hora($p['inicio'] ?? null);
            $fim = self::hora($p['fim'] ?? null);
            $nota = $p['nota'] ?? null;
            if ($inicio === null || $fim === null || $fim <= $inicio || ($nota !== null && (!is_string($nota) || mb_strlen($nota) > 200))) {
                throw self::invalida();
            }
            $lidos[] = ['inicio' => $inicio, 'fim' => $fim, 'nota' => $nota === null || trim($nota) === '' ? null : trim($nota)];
        }
        return $lidos;
    }

    private static function unir(array $periodos): array
    {
        usort($periodos, static fn(array $a, array $b) => [$a['inicio'], $a['fim']] <=> [$b['inicio'], $b['fim']]);
        $unidos = [];
        foreach ($periodos as $p) {
            $i = count($unidos) - 1;
            $junta = $i >= 0 && ($p['inicio'] < $unidos[$i]['fim'] || ($p['inicio'] === $unidos[$i]['fim'] && $p['nota'] === $unidos[$i]['nota']));
            if (!$junta) {
                $unidos[] = $p;
                continue;
            }
            $notas = array_unique(array_filter([$unidos[$i]['nota'], $p['nota']], static fn(?string $n) => $n !== null));
            $unidos[$i] = ['inicio' => $unidos[$i]['inicio'], 'fim' => max($unidos[$i]['fim'], $p['fim']), 'nota' => $notas === [] ? null : mb_substr(implode('; ', $notas), 0, 200)];
        }
        return $unidos;
    }

    /** "2027-03-20 12:00", with or without seconds or a "T", as it is stored; null for anything else. */
    private static function hora(mixed $texto): ?string
    {
        if (!is_string($texto) || preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(:00)?$/', $texto, $p) !== 1) {
            return null;
        }
        $lida = DateTimeImmutable::createFromFormat('!Y-m-d H:i', "$p[1] $p[2]");
        return $lida !== false && $lida->format('Y-m-d H:i') === "$p[1] $p[2]" ? $lida->format(self::FORMATO) : null;
    }

    private static function invalida(): Recusado
    {
        return new Recusado(Recusado::VALOR_INVALIDO, 'Confira os períodos: cada um precisa de início e fim, e o fim vem depois do início.');
    }
}
