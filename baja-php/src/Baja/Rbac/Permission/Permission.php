<?php
declare(strict_types=1);

namespace Baja\Rbac\Permission;

use Baja\Rbac\Scope\ScopeType;

/**
 * Every permission there is (BAJAAPP-12). The value is what
 * role_permission.permission stores.
 *
 * Each permission names the node types it APPLIES TO: the kinds of place
 * where asking about it makes sense. "Enter scores" is about one prova, so
 * asking it about a whole event is a mistake in the calling code and is
 * denied, even for a platform admin. Where a permission is HELD is a
 * different thing: a grant on an event, a program or the platform holds
 * it for every prova below. See Authorizer.
 *
 * Since phase 3 (BAJAAPP-76) every staff page asks these, through
 * Baja\Rbac\Authorization. "Legacy" below says which of the old codes in
 * user.permissions each one replaced; the full table, call site by call
 * site, is in docs/rbac.md.
 */
enum Permission: string
{
    /** At a programa: create its events. At an evento: edit or delete it, clone from it. Legacy: 'admin' on evento.php, admin_eventos.php, clonar_evento.php. */
    case EVENTO_MANAGE = 'evento.manage';

    /** At an evento: add provas. At a prova: its parameters and formulas, its log. Legacy: 'admin' on prova.php, admin_provas.php, prova_log.php, torneio.php. */
    case PROVA_CONFIGURE = 'prova.configure';

    /** Type in and save a prova's scores. Legacy: <EVENT>_<PROVA> on entry.php, save_entry.php, rolling_entry.php, tournament_entry.php, dashboard.php. */
    case PROVA_ENTER_SCORES = 'prova.enter_scores';

    /** An event's resultados (the published tables). Legacy: 'admin' on resultado.php, admin_resultados.php. */
    case RESULTADO_EDIT = 'resultado.edit';

    /** At an evento: create its queues. At a fila: run it, its access list. Legacy: <EVENT>_FILA_<id>_ADMIN, and 'admin' on admin_filas.php, fila.php, admin_fila_acesso.php. */
    case FILA_MANAGE = 'fila.manage';

    /** Create and configure an event's timers. Legacy: <EVENT>_TIMER_ADMIN. */
    case TIMER_MANAGE = 'timer.manage';

    /** Operate an event's timers. Legacy: <EVENT>_TIMER_<id>, which was per timer; timers are not nodes, so this is per event. */
    case TIMER_OPERATE = 'timer.operate';

    /** Insert, review and annul certificates. Legacy: 'certificados', which was global. */
    case CERTIFICADO_MANAGE = 'certificado.manage';

    /** An event's prizes: create and edit them, and see the ones not published yet. Legacy: 'admin' on premiacao_admin.php, admin_premiacoes.php, and on the drafts in premiacoes.php, premiacao_view.php, premiacao_pdf.php. */
    case PREMIACAO_MANAGE = 'premiacao.manage';

    /** See an event's published prizes (the judges' list, the page, the PDF). Legacy: <EVENT>_PREMIACAO on premiacoes.php, premiacao_view.php, premiacao_pdf.php and the start page's link. Added in phase 3: the legacy code let people read the prizes, not manage them. */
    case PREMIACAO_VIEW = 'premiacao.view';

    /** An event's teams. Legacy: 'admin' on admin_equipes.php, equipe.php. */
    case EQUIPE_MANAGE = 'equipe.manage';

    /** Send an event's phone notifications, and see the ones sent (docs/notificacoes.md). Legacy: 'admin' on admin_push.php. */
    case NOTIFICACAO_SEND = 'notificacao.send';

    /** Count laps of a lap-counted prova. Legacy: <EVENT>_<PROVA>_CONT. */
    case CONTAGEM_COUNT = 'contagem.count';

    /** Log pit stops of a lap-counted prova. Legacy: <EVENT>_<PROVA>_BOX. */
    case CONTAGEM_PIT_LOG = 'contagem.pit_log';

    /** Race control of a lap-counted prova. Legacy: <EVENT>_<PROVA> (the controller) and 'admin' on contagem_controle.php. */
    case CONTAGEM_CONTROL = 'contagem.control';

    /** Give and take away roles here and below (within the limits in RoleGranting). Legacy: 'admin' on admin_usuarios.php, admin_usuario.php, admin_users.php, user.php. */
    case ROLE_GRANT = 'role.grant';

    /** Edit what roles are (their permissions, where they may be given), and give system roles. Platform only. */
    case ROLE_MANAGE = 'role.manage';

    /**
     * Create and edit the competition programs (juiz/admin_programas.php,
     * BAJAAPP-90). Platform only: a program's parent decides whose grants
     * reach it, so moving one changes who may do what in it. No legacy code;
     * added by PropelMigration_1793120000 to platform_admin.
     */
    case PROGRAMA_MANAGE = 'programa.manage';

    /** Volunteers of a program or an event: their records, sign-ups and history. Reaches a person through a tie to that place (Baja\Pessoa\AcessoPessoa). New in BAJAAPP-119. */
    case VOLUNTARIO_MANAGE = 'voluntario.manage';

    /** See HR's pages about volunteers and change nothing (docs/voluntarios.md, "Who only reads"). voluntario.manage includes it: see includedIn(). New in BAJAAPP-155. */
    case VOLUNTARIO_READ = 'voluntario.read';

    /** Decide about volunteers: approve or refuse a registration, decide about a candidate, join two records, approve a selection and publish it. New in BAJAAPP-119. */
    case VOLUNTARIO_APPROVE = 'voluntario.approve';

    /** Edit how many volunteers an activity needs, and see who is allocated there. On one activity, it is what its leader has (role activity_leader). New in BAJAAPP-119. */
    case VOLUNTARIO_DEMAND = 'voluntario.demand';

    /** Read a volunteer's full CPF; each read is logged (Baja\Pessoa\CofreCpf). Only platform_admin can give it: see docs/rbac.md. New in BAJAAPP-119. */
    case VOLUNTARIO_READ_CPF = 'voluntario.read_cpf';

    /** Read a volunteer's sensitive texts (why a standing changed; later, diet); each read is logged. Only platform_admin can give it. New in BAJAAPP-119. */
    case VOLUNTARIO_READ_SENSITIVE = 'voluntario.read_sensitive';

    /** Put somebody who never signed up in a round, after its result is out (Baja\Voluntario\Inclusoes). With voluntario.manage, and in no HR role by itself. New in BAJAAPP-119. */
    case VOLUNTARIO_INCLUDE_LATE = 'voluntario.include_late';

    /** The caterer's list: every food restriction with its number for each day, without people's names (Baja\Voluntario\Cozinha). One restriction may be enough to know who it is, so no HR role has it by itself. New in BAJAAPP-119. */
    case VOLUNTARIO_READ_KITCHEN = 'voluntario.read_kitchen';

    /** The permanent teams of a program, the link of each car to its team, and the schools and campuses they are of (docs/equipes.md). No legacy code; added by PropelMigration_1799600100. */
    case EQUIPE_PERMANENTE_MANAGE = 'equipe_permanente.manage';

    /** @return ScopeType[] the node types this permission can be asked about */
    public function appliesTo(): array
    {
        return match ($this) {
            self::EVENTO_MANAGE, self::CERTIFICADO_MANAGE,
            self::VOLUNTARIO_MANAGE, self::VOLUNTARIO_READ, self::VOLUNTARIO_APPROVE, self::VOLUNTARIO_READ_CPF, self::VOLUNTARIO_READ_SENSITIVE, self::VOLUNTARIO_READ_KITCHEN => [ScopeType::PROGRAMA, ScopeType::EVENTO],
            self::VOLUNTARIO_INCLUDE_LATE => [ScopeType::PROGRAMA],
            self::VOLUNTARIO_DEMAND => [ScopeType::PROGRAMA, ScopeType::EVENTO, ScopeType::ATIVIDADE],
            self::PROVA_CONFIGURE => [ScopeType::EVENTO, ScopeType::PROVA],
            self::FILA_MANAGE => [ScopeType::EVENTO, ScopeType::FILA],
            self::PROVA_ENTER_SCORES, self::CONTAGEM_COUNT, self::CONTAGEM_PIT_LOG, self::CONTAGEM_CONTROL => [ScopeType::PROVA],
            self::RESULTADO_EDIT, self::TIMER_MANAGE, self::TIMER_OPERATE, self::PREMIACAO_MANAGE,
            self::PREMIACAO_VIEW, self::EQUIPE_MANAGE, self::NOTIFICACAO_SEND => [ScopeType::EVENTO],
            self::ROLE_GRANT => ScopeType::cases(),
            self::ROLE_MANAGE, self::PROGRAMA_MANAGE => [ScopeType::PLATFORM],
            self::EQUIPE_PERMANENTE_MANAGE => [ScopeType::PROGRAMA],
        };
    }

    /**
     * Is this one of the lap counting's permissions? They only mean
     * something on a prova with lap counting (Role::isOnlyForLapCounting).
     */
    public function isLapCounting(): bool
    {
        return match ($this) {
            self::CONTAGEM_COUNT, self::CONTAGEM_PIT_LOG, self::CONTAGEM_CONTROL => true,
            default => false,
        };
    }

    /**
     * The permission that gives this one too: whoever may change something
     * may also see it. It is here and not in role_permission, so a role
     * somebody made on the roles page follows it too (Role::has).
     */
    public function includedIn(): ?self
    {
        return $this === self::VOLUNTARIO_READ ? self::VOLUNTARIO_MANAGE : null;
    }

    public function appliesToType(ScopeType $type): bool
    {
        return in_array($type, $this->appliesTo(), true);
    }
}
