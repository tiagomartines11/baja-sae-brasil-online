<?php
declare(strict_types=1);

namespace Baja\Voluntario;

/** One page of a list for HR (BAJAAPP-119). Pages are counted from 1. */
final class Pagina
{
    public const POR_PAGINA = 50;

    /**
     * @param list<array<string, mixed>> $itens
     * @param int $total how many there are in all the pages
     */
    public function __construct(public readonly array $itens, public readonly int $total, public readonly int $pagina, public readonly int $porPagina = self::POR_PAGINA)
    {
    }

    public function paginas(): int
    {
        return max(1, (int) ceil($this->total / $this->porPagina));
    }
}
