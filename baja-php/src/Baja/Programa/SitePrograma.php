<?php
declare(strict_types=1);

namespace Baja\Programa;

/**
 * The program a visitor's pages are about, when nothing else says it.
 *
 * It comes from the site the person opened, never from the address: a link
 * somebody shares must not register people in another program. BAJAAPP-96
 * makes each domain name its program (SITE_PROGRAMA, set by nginx), and then
 * only this function changes. Until that arrives there is one site, Baja's.
 *
 * HR's pages do not use it: the regionals are programs too, so there the
 * address says which one (Baja\Api\App\Place::programa()).
 */
final class SitePrograma
{
    /** programa.programa_id */
    public static function id(): string
    {
        return 'BAJA';
    }
}
