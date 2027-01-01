<?php
declare(strict_types=1);

namespace Baja\Voluntario\Alocacao;

/**
 * Where HR puts somebody on the allocation (BAJAAPP-119):
 *
 *     Lugar::linha(12)                                  this line, if it has room
 *     Lugar::atividade(5, '2027-03-21')                 any activity of the round, on the normal day
 *     Lugar::atividade(5, '2027-03-21', '12:00', '18:00')   the same, at other hours
 *     Lugar::mesmasHoras(5)                             any activity, on the day and at the hours of the place they leave
 *     Lugar::padrao('2027-03-21')                       the default activity of that day
 *     Lugar::nenhum()                                   nowhere
 *
 * An activity always has room: when no place of the demand is free and right
 * for the person, it is an extra place, made for them.
 */
final class Lugar
{
    private function __construct(
        public readonly string $tipo,
        public readonly ?int $id = null,
        public readonly ?string $dia = null,
        public readonly ?string $inicio = null,
        public readonly ?string $fim = null,
    ) {
    }

    public static function linha(int $demandaId): self
    {
        return new self('linha', $demandaId);
    }

    /**
     * @param string|null $dia    AAAA-MM-DD; null only in a round of reports
     * @param string|null $inicio "HH:MM"; $inicio and $fim null: the hours of the normal day. An end before the start is on the next day
     */
    public static function atividade(int $atividadeId, ?string $dia, ?string $inicio = null, ?string $fim = null): self
    {
        return new self('atividade', $atividadeId, $dia, $inicio, $fim);
    }

    /** Only to move somebody. When it is the default activity of that day and has room, they go there instead of to an extra place. */
    public static function mesmasHoras(int $atividadeId): self
    {
        return new self('mesmas_horas', $atividadeId);
    }

    public static function padrao(string $dia): self
    {
        return new self('padrao', dia: $dia);
    }

    public static function nenhum(): self
    {
        return new self('nenhum');
    }
}
