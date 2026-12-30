<?php
declare(strict_types=1);

namespace Baja\Contagem\Engine\Data;

/**
 * Where one car stands at "now": its official count, its times and whether
 * it still seems to be running.
 */
final class CarState
{
    public const CORRENDO = 'correndo';
    public const ATRASADO = 'atrasado';
    public const PARADO = 'parado';
    public const NO_BOX = 'no_box';
    /** Logged as inside the fueling station. When a car is in both areas, the one it entered last is shown. */
    public const ABASTECENDO = 'abastecendo';
    /** The race is over for this car: it crossed the line after the finish (see CarStatus::statusAt). */
    public const FINALIZOU = 'finalizou';
    /** The race has not started. It never means that one car is out of the race: nothing records that. */
    public const FORA = 'fora';

    public int $carro;

    /** Official lap count. */
    public int $voltas = 0;

    /** Fused time of the last counted pass. */
    public ?int $ultimaPassagemMs = null;

    /** Duration of the last counted lap. */
    public ?int $ultimaVoltaMs = null;

    /** Best lap among those eligible for best lap. */
    public ?int $melhorVoltaMs = null;

    /**
     * What the pace model expects this car's lap to take right now; after
     * the finish, what it expected at the finish. Null when unknown and
     * before the start.
     */
    public ?int $voltaEsperadaMs = null;

    /**
     * What was expected of it just before each track change of the race, in
     * order. Empty when the track never changed. See LatenessRule.
     *
     * @var array<int, ?int>
     */
    public array $voltasEsperadasAntesMs = [];

    public string $status = self::FORA;

    /** Since when the car is atrasado / parado / no_box / abastecendo / finalizou. Null for the other statuses. */
    public ?int $statusDesdeMs = null;

    /**
     * How many passes each source has for this car after decisions.
     *
     * @var array<int, int> fonteId => count
     */
    public array $contagemPorFonte = [];

    /**
     * What became of each official pass, source by source (CounterAccounts).
     *
     * @var array<int, array<string, mixed>> fonteId => its account
     */
    public array $contaPorFonte = [];

    /**
     * Official passes no counter recorded: a reviewer added them.
     *
     * @var array<int, array{numero_volta: int, ts_ms: int}>
     */
    public array $passagensSemContador = [];

    /** Position in the standings (1 = leader). Null for a car with no laps. */
    public ?int $posicao = null;

    public function __construct(int $carro)
    {
        $this->carro = $carro;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'carro' => $this->carro,
            'voltas' => $this->voltas,
            'ultima_passagem_ms' => $this->ultimaPassagemMs,
            'ultima_volta_ms' => $this->ultimaVoltaMs,
            'melhor_volta_ms' => $this->melhorVoltaMs,
            'volta_esperada_ms' => $this->voltaEsperadaMs,
            'status' => $this->status,
            'status_desde_ms' => $this->statusDesdeMs,
            'contagem_por_fonte' => $this->contagemPorFonte,
            'conta_por_fonte' => $this->contaPorFonte,
            'passagens_sem_contador' => $this->passagensSemContador,
            'posicao' => $this->posicao,
        ];
    }
}
