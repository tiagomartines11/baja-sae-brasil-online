<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Request;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;

/**
 * What HR's pages may show to whoever is asking (BAJAAPP-155).
 *
 * SAE's staff read these pages with voluntario.read. What is not for them never
 * leaves the server: hiding it on the page would not be enough, since anybody
 * can look at what the page received.
 *
 * IT IS ABOUT THE PROGRAM IN THE ADDRESS, since a page shows only the people
 * that program reaches: somebody may manage a regional and only read BAJA, and
 * gets each page as they may see it there. What belongs to another program,
 * like a standing, is asked about that one.
 */
final class Shown
{
    private function __construct(
        /** HR's side: the reasons and notes it writes for itself, head judges' requests, duplicates, and what a button needs. */
        public readonly bool $toHr,
        /** Whether there is a CPF, its state and its last digits. The whole number needs voluntario.read_cpf, and is another request. */
        public readonly bool $cpf,
        /** That there are sensitive answers, or a reason for a standing. What they say needs voluntario.read_sensitive, and is another request. */
        public readonly bool $sensitive,
    ) {
    }

    /** @param ?string $program null: the one in the address */
    public static function to(Request $request, ?string $program = null): self
    {
        $may = static fn(Permission $p): bool => Authorization::can(HrArea::user($request), $p, ScopeNode::programa($program ?? HrArea::program($request)));
        $isHr = $may(Permission::VOLUNTARIO_MANAGE);
        return new self($isHr, $isHr || $may(Permission::VOLUNTARIO_READ_CPF), $isHr || $may(Permission::VOLUNTARIO_READ_SENSITIVE));
    }
}
