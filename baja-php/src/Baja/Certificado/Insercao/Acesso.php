<?php

namespace Baja\Certificado\Insercao;

use Baja\Model\ProgramaQuery;
use Baja\Model\User;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Session;

/**
 * The gate on every certificate insertion page.
 *
 * certificado.manage on EVERY top-level program (Authorization::canEverywhere):
 * these pages work across events (one form takes any event, one batch may
 * mix them, the search covers all), so until they ask per event they are
 * for someone whose permission covers every event. A platform admin, or a
 * certificate_manager on each program: what the legacy global code
 * `certificados` became. Being a judge says nothing here: it does not say
 * a person may assert that somebody participated in an event.
 *
 * One function so that adding a page cannot mean adding a subtly different
 * check. Callers use the returned user rather than asking Session again — it
 * is the same object, and having it in hand is what puts the operator's name
 * in the page header.
 */
final class Acesso
{
    public const PERMISSAO = Permission::CERTIFICADO_MANAGE;

    public static function exigir(): User
    {
        // Resolves the phpBB session and redirects to login if there is none,
        // exactly as every other juiz page does. A user authenticated at the
        // forum but with no row here lands on the unprovisioned page.
        $usuario = Session::getCurrentUser();

        if (!self::usuarioPode($usuario)) {
            // With certificate access on some programs but not all, the
            // page says which are missing: the start page showed them the
            // link (temAlgumAcesso()), so a bare "no access" would puzzle.
            Template::negarAcesso($usuario, self::temAlgumAcesso($usuario) ? self::programasQueFaltam($usuario) : []);
        }

        return $usuario;
    }

    /** May the logged-in user use these pages? */
    public static function permitido(): bool
    {
        return self::usuarioPode(Session::getCurrentUser());
    }

    /**
     * Whether the juiz start page shows the "Certificados" link: to anyone
     * with certificate access ANYWHERE, even on one program only.
     *
     * Wider than usuarioPode() on purpose. One day access may be given per
     * program; until the pages support that, someone with part of it sees
     * the link, and the page tells them which programs they still lack
     * (exigir()) instead of hiding the link and leaving them to wonder.
     */
    public static function mostrarLink(): bool
    {
        return self::temAlgumAcesso(Session::getCurrentUser());
    }

    /** certificado.manage anywhere at all (a program, an event, the platform). */
    public static function temAlgumAcesso(?User $usuario): bool
    {
        return Authorization::canAnywhere($usuario, self::PERMISSAO);
    }

    /**
     * The names of the top-level programs where the user lacks certificate
     * access, e.g. ["Fórmula Drone"]: what stands between them and the pages.
     *
     * @return string[]
     */
    public static function programasQueFaltam(?User $usuario): array
    {
        $nomes = [];
        foreach (Authorization::topLevelProgramsWithout($usuario, self::PERMISSAO) as $programaId) {
            $programa = ProgramaQuery::create()->findPk($programaId);
            $nomes[] = $programa !== null ? (string) $programa->getNome() : $programaId;
        }
        return $nomes;
    }

    /** The rule itself, for any user: also who gets the reports (Requerimento\Destinatarios). */
    public static function usuarioPode(?User $usuario): bool
    {
        return Authorization::canEverywhere($usuario, self::PERMISSAO);
    }
}
