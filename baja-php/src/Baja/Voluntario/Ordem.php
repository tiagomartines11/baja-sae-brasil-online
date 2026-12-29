<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Recusado;

/**
 * The order HR chose for a list that comes a page at a time (BAJAAPP-157).
 * The database sorts all of it, so the first page has the first ones of the
 * whole list, and not of the page that was on the screen.
 */
final class Ordem
{
    /**
     * What goes after ORDER BY. End it with something no two rows share, or a
     * person could be on two pages.
     *
     * @param array<string, string> $ordens    what the list can be sorted by => the SQL, with {sentido} where the direction goes
     * @param string                $escolhida one of them, with "-" before it for the other way round; '' is the usual order
     */
    public static function sql(array $ordens, string $escolhida, string $deSempre): string
    {
        if ($escolhida === '') {
            return $deSempre;
        }
        $aoContrario = str_starts_with($escolhida, '-');
        $sql = $ordens[$aoContrario ? substr($escolhida, 1) : $escolhida] ?? throw new Recusado(Recusado::VALOR_INVALIDO, 'Ordem desconhecida.');
        return strtr($sql, ['{sentido}' => $aoContrario ? 'DESC' : 'ASC']);
    }
}
