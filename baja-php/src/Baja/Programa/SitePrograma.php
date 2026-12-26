<?php
declare(strict_types=1);

namespace Baja\Programa;

/**
 * The program a site is about.
 *
 * ONLY UNTIL #175 (BAJAAPP-96) ARRIVES. It has a class with this name that
 * asks the address, and the two functions here are called as they are there.
 * When both branches meet: keep #175's file whole, delete this one, and change
 * nothing where it is used.
 *
 * Until then there is one site, Baja's. The program never comes from the
 * request's parameters: a link somebody shares must not register people in
 * another program.
 *
 * HR's pages do not use it: the regionals are programs too, so there the
 * address says which one (Baja\Api\App\Place::programa()).
 */
final class SitePrograma
{
    /** The site this request is for. */
    public static function doPedido(): self
    {
        return new self();
    }

    /** programa.programa_id */
    public function id(): string
    {
        return 'BAJA';
    }
}
