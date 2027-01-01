# Programs and RBAC

Who may do what, and where. "Plan: programs and RBAC": phases 1 and 2
(BAJAAPP-11, BAJAAPP-12) built programs and the RBAC core; phase 3
(BAJAAPP-76) switched every staff page over to it. **Every access check now
goes through `Baja\Rbac\Authorization`.** The legacy codes in
`user.permissions` are read by nothing but the migration and the teams'
own queue codes. See [The switch-over](#the-switch-over-bajaapp-76).

## Programs (BAJAAPP-11)

Every event belongs to a program, stored in `evento.programa_id`:

| programa_id | Name | Under |
|---|---|---|
| BAJA | Baja SAE BRASIL (the national events) | |
| BAJA_SU | Baja Sul | BAJA |
| BAJA_SE | Baja Sudeste | BAJA |
| BAJA_NE | Baja Nordeste | BAJA |
| AERO | AeroDesign | |
| AERO_FORUM | Fórum AeroDesign | AERO |
| FORMULA | Fórmula SAE | |
| ELETROQUAD | Eletroquad | |
| H2 | H2 Challenge | |
| DRONE | Fórmula Drone (no longer run; inactive) | |

Each regional Baja competition is a program of its own under BAJA. A role
on BAJA reaches every Baja event, national and regional, through the
parent; a role on one region (say `BAJA_SU`) reaches that region's events
only, never the national ones in BAJA itself or another region's. They
aren't top-level programs, so the legacy `certificados` code (certificate
manager on every top-level program) and `Authorization::canEverywhere`
are unaffected: a grant on BAJA already covers them.

You choose the program on `juiz/evento.php`. A clone copies it from the
reference event.

Moving an event to another program (BAJAAPP-115) needs `evento.manage` on
the program it leaves (or above it) **and** on the one it goes to: a
manager of the event alone can't take it out of its program's managers'
reach. The page first shows what the move does (`Baja\Rbac\Scope\ReparentEffect`,
in words by `Juiz\MudancaDeLugar`): each place whose grants start or stop
reaching the event, with how many active grants each has there, and saves
only once confirmed. The save writes an `evento.move` row (see
[Places created, moved and deleted](#places-created-moved-and-deleted)).

"Evento padrão site?" (`evento.em_andamento`) is the event a program's
site shows when the address names none. Each program at the top of the tree
has its own ([`program-sites.md`](program-sites.md)). Only someone with
`programa.manage` on the platform (a platform admin) may change it:
`evento.manage` can't be held on the platform node. Anyone else's tick is
ignored, and the form says why.

Programs themselves are created and edited on `juiz/admin_programas.php`
(BAJAAPP-90, linked from "Administração geral" on `admin.php` for those who
may use it), which needs `programa.manage` on the platform. The rules are in
`Baja\Programa\ProgramaAdmin`:

- the code is upper case letters, digits and `_`, at most 16, unique, and
  **never changes** after creation: grants and `role_audit` store it in a
  plain `scope_id` column with no foreign key, so a rename would orphan them.
  A request that sends a new code is refused;
- there is no delete. A program is made inactive instead (`ativo = 0`).
  Only `evento.php` reads `ativo`: an inactive program isn't offered for a
  new event or for moving an event, and events already in it stay. Nothing
  else changes: grants on it still work, and the role page still lists it;
- a program can't go under itself or under one of its descendants. Changing
  the parent first shows what it does, and saves only once confirmed: every
  place whose grants start reaching this program and its events, and every
  place whose grants stop (the old parent **and** its ancestors that aren't
  above the new parent too), each with its count of active grants
  (`ReparentEffect`, BAJAAPP-115);
- every create and every edit writes one `role_audit` row in the same
  transaction: `programa.create` / `programa.update`, `scope_type`
  programa, `scope_id` the code, the actor, and in `details` the fields that
  changed, before and after. A save that changes nothing writes nothing. **No code works out a program from an event code.** The
one exception was `PropelMigration_1793070000`, which filled the column once
for the events that already existed (BR → BAJA, SU → BAJA_SU,
SE → BAJA_SE, NE → BAJA_NE, AR → AERO, FA → AERO_FORUM, FO → FORMULA,
EQ → ELETROQUAD, H2 → H2, FD/FX → DRONE). It refuses to run
if it finds a suffix it doesn't know.

`Baja\Programa\ProgramaResolver` answers "which program is this event in?"
and "which programs are above or below this one?".

## The scope tree

Roles are given on a **node**:

```
platform                      ScopeNode::platform()
  programa                    ScopeNode::programa('AERO')       (programs can nest)
    evento                    ScopeNode::evento('26BR')
      prova                   ScopeNode::prova('26BR', 'END')   stored as '26BR/END'
      fila                    ScopeNode::fila('26BR', 3)        stored as '26BR/3'
```

`Baja\Rbac\Scope\ScopeTree` builds the tree from the real tables:
`prova.evento_id`, `fila.evento_id`, `evento.programa_id` and
`programa.parent_id`. A grant on a node reaches every node below it, and
never a node above it or beside it.

If a node isn't in the tables (an event that was deleted, a misspelled id, a
loop in `programa.parent_id`), it is **unknown**: every check on it says no,
and a warning is logged. Ids must match exactly, case included.

To add a new kind of node, add a `ScopeType` case and give `ScopeTree` a
`ParentFinder` for it. Grants are stored as plain type + id, so they don't
change.

## Permissions

`Baja\Rbac\Permission\Permission` lists them all. Each one names the node
types it **applies to**, meaning the kinds of node it makes sense to ask
about:

| Permission | Applies to | Replaces (legacy) |
|---|---|---|
| evento.manage | programa (create events), evento | `admin` on the event pages |
| prova.configure | evento (add provas), prova | `admin` on the prova pages |
| prova.enter_scores | prova | `<EVT>_<PROVA>` |
| resultado.edit | evento | `admin` on the resultado pages |
| fila.manage | evento (create queues), fila | `<EVT>_FILA_<id>_ADMIN`, `admin` |
| timer.manage | evento | `<EVT>_TIMER_ADMIN` |
| timer.operate | evento | `<EVT>_TIMER_<id>` (per timer before; timers are not nodes) |
| certificado.manage | programa, evento | `certificados` (global before) |
| premiacao.manage | evento | `admin` on the prize pages, and seeing unpublished prizes |
| premiacao.view | evento | `<EVT>_PREMIACAO` (added in phase 3) |
| equipe.manage | evento | `admin` on the team pages. Now the event's cars in the app ([equipes.md](equipes.md)) |
| equipe_permanente.manage | programa, one at the top | (new, BAJAAPP-13) the schools and permanent teams ([equipes.md](equipes.md)) |
| notificacao.send | evento | `admin` on `admin_push.php`, whose place is now `/notificacoes/enviar` in the app |
| contagem.count | prova | `<EVT>_<PROVA>_CONT` |
| contagem.pit_log | prova | `<EVT>_<PROVA>_BOX` |
| contagem.control | prova | `<EVT>_<PROVA>` as race controller, `admin` |
| role.grant | every type | `admin` on the user pages |
| role.manage | platform only | (new) edit role definitions, give system roles |
| programa.manage | platform only | (new, BAJAAPP-90) create and edit programs on `admin_programas.php` |
| voluntario.manage | programa, evento | (new, BAJAAPP-119) volunteers: see [`voluntarios.md`](voluntarios.md) |
| voluntario.read | programa, evento | (new, BAJAAPP-155) see HR's pages about volunteers and change nothing. voluntario.manage includes it, see below |
| voluntario.approve | programa, evento | (new, BAJAAPP-119) approve registrations, decide about candidates, publish a selection |
| voluntario.read_kitchen | programa, evento | (new, BAJAAPP-119) the caterer's list: food restrictions by day, without people's names, logged |
| voluntario.include_late | programa | (new, BAJAAPP-119) with voluntario.manage, give a place to somebody who never signed up |
| voluntario.demand | programa, evento, atividade | (new, BAJAAPP-119) how many volunteers an activity needs, and who is allocated there |
| voluntario.read_cpf | programa, evento | (new, BAJAAPP-119) read a volunteer's CPF, logged |
| voluntario.read_sensitive | programa, evento | (new, BAJAAPP-119) read a volunteer's sensitive texts, logged |

**One permission includes another:** whoever has `voluntario.manage` also has
`voluntario.read` (`Permission::includedIn()`, used by `Role::has()`). It is in
the code and not in `role_permission`, so it is also true for a role somebody
makes on the roles page, and for giving roles: who has `voluntario.manage` may
give `volunteer_reader`.

The pages that draw a round (Mapa, Dia, Pessoas and Seleção, BAJAAPP-176) and a
person's card need `voluntario.read`, and add no permission. Moving somebody from them
needs `voluntario.manage`, as before.

`<EVT>_TIMER_<id>` gave one timer of an event. `timer.operate` is given on
the whole event instead: a timer operator may run every timer of their
event. This is decided, not an oversight. Timers aren't scope nodes, and
making them nodes for this one code isn't worth it.

Two legacy codes have no permission: `index`, which only lets you reach the
judge landing page, and `<EVT>_FILA_<id>_<equipe>`, a team's own access to
its queue. A team isn't staff, so that code isn't a role.

`<EVT>_PREMIACAO` let judges *read* the published prizes. Only `admin` saw
the drafts and edited prizes. Phase 3 kept the two apart: `premiacao.view`
for the first, `premiacao.manage` for the second.

## Roles

A role is a named set of permissions, plus the node types it can be given
on. The first eight come from the phase 2 migration, the next four from
phase 3's (one legacy code each), the volunteer ones from BAJAAPP-119:

| Role | Given on | Carries |
|---|---|---|
| platform_admin (system) | platform | everything |
| program_manager | programa | everything except role.manage, programa.manage, voluntario.approve, voluntario.include_late, voluntario.read_cpf, voluntario.read_kitchen and voluntario.read_sensitive |
| event_manager | evento | everything except certificado.manage, role.manage, programa.manage and the voluntario ones |
| head_judge | prova | prova.enter_scores, contagem.control, contagem.count, contagem.pit_log (BAJAAPP-116, so they can add lap counters and pit loggers), role.grant |
| judge | prova | prova.enter_scores, contagem.control |
| queue_manager | fila | fila.manage |
| timer_manager | evento | timer.manage, timer.operate |
| certificate_manager | programa | certificado.manage |
| lap_counter | prova | contagem.count |
| pit_logger | prova | contagem.pit_log |
| timer_operator | evento | timer.operate |
| awards_viewer | evento | premiacao.view |
| volunteer_manager | programa, evento | voluntario.manage, voluntario.demand |
| volunteer_hr | programa | voluntario.manage, voluntario.approve, voluntario.demand, role.grant (to appoint activity leaders) |
| volunteer_reader | programa | voluntario.read (BAJAAPP-155). SAE's staff: they see HR's pages and change nothing |
| volunteer_late_includer | programa | voluntario.include_late, which no HR role has: a platform admin gives it first |
| activity_leader | atividade | voluntario.demand |
| volunteer_cpf_reader (system) | programa, evento | voluntario.read_cpf |
| volunteer_kitchen_reader (system) | programa, evento | voluntario.read_kitchen |
| volunteer_sensitive_reader (system) | programa, evento | voluntario.read_sensitive |

The three volunteer readers are system roles so that only a platform admin gives
access to CPFs, sensitive answers and the caterer's list. A program manager who was given one of
them holds its permission, and could otherwise pass it on.
`volunteer_hr` is not one: a program manager does not have `voluntario.approve`,
and nobody can give a role that has more than they have. For the same reason the
`role.grant` of `volunteer_hr` only reaches `volunteer_manager`,
`volunteer_reader`, `activity_leader` and itself.

`atividade` is one volunteer activity of a round. It hangs from the activity
above it, and the top ones from the round's event, or from the program while
the round has no event. The users' page does not offer these places:
`activity_leader` is given by `Baja\Voluntario\Lideres`, and ends with the round.

Phase 3 also added `premiacao.view` to platform_admin, program_manager and
event_manager, which carried `premiacao.manage`, so they still see what
they saw. `PropelMigration_1793120000` (BAJAAPP-90) added `programa.manage`
to platform_admin only: moving a program moves whose grants reach it, so it
stays with the platform. `PropelMigration_1799600100` (BAJAAPP-13) added
`equipe_permanente.manage` to platform_admin and program_manager.

Only `platform_admin` and the two volunteer readers are system roles. If the
others were system roles, nobody below the platform could hand them on, and a
head judge couldn't add a judge to their prova.

The migration also gave `platform_admin` to every user whose legacy
permissions included `admin`. It gave nothing to anyone else.

## The rules

**Checking** (`Authorizer::can($user, $permission, $node)`) says yes only
when all of these hold:

1. the permission applies to the node's type;
2. the node exists;
3. the user has an active grant (not revoked, not past `valid_until`) on the
   node or on any node above it;
4. that grant's role carries the permission, and the role is allowed on the
   type of node the grant is on.

Otherwise it says no. Nobody gets special treatment: a platform admin is just
someone holding `platform_admin` on the platform node.

**Granting** (`RoleGranting::grant`) is allowed only when:

1. the node exists;
2. the role is allowed on that type of node, and on a prova, fits that
   kind of prova: a role carrying nothing but lap counting (the lap
   counter, the pit logger; `Role::isOnlyForLapCounting`) only on a prova
   of type `laps` (`ROLE_NOT_FOR_THIS_PROVA`, BAJAAPP-116). This half is
   checked last, so someone who may not give roles there hears that first.
   The place picker doesn't offer such provas either;
3. the granter has role.grant on the node or above it;
4. the granter holds every permission the role carries, on that node. That
   prevents escalation: you can only hand out what you hold yourself;
5. for a system role, the granter has role.manage.

The new grant also **never outlives the granter's own rights there**. See
"Expiry" below.

The rules are checked **inside the transaction that writes**, on the
granter's grants read again from the database with `SELECT ... FOR UPDATE`
(`Authorizer::reloadUserLocked`), not on what the request read at its
start. A granter whose grant another request revoked a moment ago is
refused (BAJAAPP-115). The same goes for revoking.

**Revoking** checks the same five rules. Anyone who could have given a
grant can take it away. A grant on a place that no longer exists can be
taken away only by someone holding role.grant on the platform (and
role.manage for a system role): nobody below the platform covers a place
that isn't in the tree any more. `revokeMany` takes several away, all or
nothing (the role page's "Remover todos"); `mayRevoke` answers "would
revoke allow it?" without writing.

Every grant and every revoke writes one `role_audit` row in the same
transaction. A refused attempt writes nothing and logs a warning.

**Granting on several places** (`RoleGranting::grantOnMany`, BAJAAPP-91)
gives one role on a list of nodes, as the role page sends them. Each node
goes through the five rules, the expiry cap and gets its own grant and
audit row, exactly as with `grant`. But it is **all or nothing**: every
node is checked first, and if any is refused nothing is written and
`BatchRefused` lists each refused node with its reason. Otherwise all the
grants are written in one transaction. Also:

- a node with another asked-for node above it (an event and one of its
  provas) is left out, since the grant above already reaches it; the result
  (`GrantBatch::$covered`) says which, and under which node. No starting
  role may be given on two levels, so with them this only happens with a
  custom role;
- a node where the user already holds the role gets another grant, as
  `grant` does: grants are never merged;
- at most `RoleGranting::MAX_PLACES_AT_ONCE` (200) nodes per call
  (`TOO_MANY_PLACES`), and at least one (`NO_PLACES`). The same node twice
  counts once.

**Granting by authority** (`RoleGranting::grantByAuthority` and
`revokeByAuthority`) is a second, narrower door. A page uses it when it hands
out one fixed role as part of its own work. The only user today is the lap
counting's "Usuários" page: the race controller (judge role, no role.grant)
adds lap counters and pit loggers, as they could before RBAC
(`Contagem\Access\ContagemRoles`). Rules 3 and 4 become "the granter holds
`$authority` (contagem.control) on the node". Rules 1, 2 and 5 still apply,
and so do the expiry cap and the audit row. Only a role carrying nothing
but contagem.count and contagem.pit_log goes through
(`RoleGranting::AUTHORITY_DOOR_PERMISSIONS`, BAJAAPP-115); anything else
is refused (`ESCALATION`), even if a platform admin adds a permission to
lap_counter later. A controller adds counters, never another controller
or anyone who may change the prova. The revoke takes away only grants of
the role the page names.

**Editing a role** (`RoleEditor::save`) needs role.manage and writes a
`role_audit` row with the role before and after.

Grants are never deleted. A revoke fills in `revoked_at` and `revoked_by`.

`role_audit` is append-only, and MySQL itself enforces it: two triggers,
`role_audit_no_update` and `role_audit_no_delete`, refuse every UPDATE and
DELETE on it with an error (SQLSTATE 45000). Our code doesn't try either, and
`tests/Unit/Rbac/AuditIsAppendOnlyTest.php` checks that.
`tests/Rbac/Db/AuditIsAppendOnlyInMysqlTest.php` checks that MySQL refuses
both.

The triggers don't stop TRUNCATE or DROP TABLE, which fire no triggers, or
someone dropping the triggers first. Each of those needs a privilege the
application's MySQL account has today (ALL on `baja_resultados`). Taking
those privileges away from it would be a separate change.

### Places created, moved and deleted

Where an event sits decides whose grants reach it, and a grant left on a
deleted place would come back if the id were used again (grants store the
place as type and id, with no foreign key). So the pages that create, move
or delete a place go through `Baja\Rbac\NodeLifecycle` (BAJAAPP-115),
which writes each change in one transaction with its consequences:

| Page | Change | Written with it |
|---|---|---|
| `evento.php?novo`, `clonar_evento.php` | event created | `evento.create` (its program; `cloned_from` for a clone) |
| `evento.php` | event moved to another program | `evento.move` (`from`, `to`) |
| `evento.php` | event deleted | every grant not yet revoked on it, its provas and queues revoked (a `revoke` row each, `reason` `evento.delete`), then `evento.delete` (`revoked_grants`) |
| `prova.php` | prova deleted | the same for the prova (`prova.delete`) |
| the queues' settings, in the app | queue deleted | the same for the queue (`fila.delete`) |

The person deleting is recorded as the revoker; no other rule is checked,
since the page already checked that they may delete the place.

## Expiry

A grant on an event, or on one of its provas or queues, ends **with the
event: its last day, at 23:59:59**. That's the default when the granter
doesn't give an end. The `config` key `rbac.dias_apos_evento` adds days
after it; it is 0 when not set (BAJAAPP-116; it was 7 before, which left
judges in for a week after the event).

The last day is `evento.data_fim`, a DATE set on `juiz/evento.php` (along
with `data_inicio`, the first day). When an event has no `data_fim`, the
grant is **refused** unless the granter gives `valid_until` explicitly.
Guessing would be wrong both ways: too early locks judges out during the
event, and no end at all leaves access open forever.

`evento.data` stays the free text people read ("20 a 24 de abril de 2022").
Code never reads it. The migration that added the two date columns
(`PropelMigration_1793090000`) read it once, for the events that already
existed. It filled the dates where the text was exactly a date and printed
the events it couldn't read.

Grants on a program or on the platform have no default end of their own.

The dates in `user_role` are São Paulo wall-clock time.
`GrantRepository` reads and writes them in that zone
(`GrantRepository::STORED_ZONE`) whatever PHP's default zone is, and
`src/bootstrap.php` sets São Paulo's zone before anything else runs.
Before BAJAAPP-116 it did so only after the login code had already read
the user's grants, which were then taken as UTC: every limit and end came
out three hours early.

**A grant never outlives the grants that allowed it.** The granter's limit
is, over role.grant and **every permission of the role being given**, the
earliest of the moments the granter stops holding it there: for each
permission, the latest end among their active grants giving it on the node
or above (BAJAAPP-115). Example: role.grant on the program with no end, but
"manage 96BR" only until 20 March: an event manager role given on 96BR
ends by 20 March. If the granter holds all of them with no end, as a
platform admin does, there is no limit. Then:

- an explicit `valid_until` after the limit is **refused**
  (`VALID_UNTIL_AFTER_GRANTER`), and the refusal carries the limit
  (`GrantRefused::$limit`) so the page can say until when they may grant. It is never quietly shortened, because the person asked for that
  date;
- the default end is brought forward to the limit when it would be later.
  So is a grant that has no default end (one on a program). Nobody asked for
  those dates, so taking the latest allowed one surprises no one.

Revoking the covering grant later doesn't end grants made with it. They keep
their own `valid_until`, which is never later than the covering grant's end.
The role page lists the grants a user gave, so a person can take them away
(see [The role page](#the-role-page)); nothing does it by itself.

## The switch-over (BAJAAPP-76)

Phase 3 moved every staff check from the legacy codes to RBAC. A page asks
`Authorization::can($user, Permission::X, $node)` (or `currentUserCan`, or
`require`, which ends the request with the usual refusal). The node comes
from the request:

- the event is `$_SERVER['REDIRECT_EVENT']`, from `/26BR/...` (or picked by
  `src/bootstrap.php`): `Authorization::currentEvent()`;
- a prova of it is `Authorization::prova($_REQUEST['p'])`;
- a queue, a program or another event is built with `ScopeNode::...` from
  the page's own data.

A few questions are not "one permission on one node":

| Method | Answers | Used by |
|---|---|---|
| `hasAnyGrantInEvent($user, $evento)` | any active grant on the event, on one of its provas or queues, or on a node above it | the judge start page, the lap counting door |
| `isStaff($user)` | any active grant anywhere | the results cache cookie |
| `canAnywhere($user, $p)` / `nodesGiving($user, $p)` | the permission held on some node / the nodes where it is given | pages that list what you manage: events, users |
| `canEverywhere($user, $p)` | the permission on every top-level program, so on every event | the certificate pages |

### Every call site

Before the switch-over, `Session::hasPermission($code)` prefixed `$code`
with the request's event (except `index` and `certificados`), then answered
yes for that code or for `admin`. `$user->hasPermission($code)` checked the
exact code, with no `admin` shortcut. Both are gone. In the table, `EVT` is
the request's event and `P` the prova of the page.

**Judge area**

| Call site | Legacy check | Code | Now |
|---|---|---|---|
| `juiz/index.php` (door) | `permissionCheck('index')` | `index` | `hasAnyGrantInEvent(EVT)` |
| `juiz/contagem.php` (door) | `permissionCheck('index')` | `index` | `hasAnyGrantInEvent(EVT)`, then `ContagemAccess::mayEnter` |
| `juiz/index.php`, list of provas | `hasPermission($prova)` | `EVT_P` | prova.enter_scores @ prova EVT/P |
| `juiz/index.php`, lap counted provas | `ContagemAccess::mayEnter` | see lap counting | see lap counting |
| `juiz/index.php`, "Premiações" | `hasPermission('PREMIACAO')` | `EVT_PREMIACAO` | premiacao.view @ evento EVT |
| `juiz/index.php`, "Certificados" | `Acesso::permitido()` | `certificados` | `Acesso::mostrarLink()`: certificado.manage anywhere (BAJAAPP-116). The pages still need every top program; someone with part of it gets a refusal naming the programs they lack (`Acesso::programasQueFaltam`) |
| `juiz/index.php`, "Timers" | `hasPermission('TIMER_ADMIN')` or any code starting `EVT_TIMER_` | `EVT_TIMER_ADMIN`, `EVT_TIMER_<id>` | timer.manage or timer.operate @ evento EVT |
| `juiz/index.php`, "Administração" | `hasPermission('admin')` | `admin` | evento.manage @ evento EVT |
| `entry.php`, `save_entry.php`, `rolling_entry.php`, `save_rolling_entry.php`, `tournament_entry.php`, `dashboard.php` | `permissionCheck($_page)` | `EVT_P` | prova.enter_scores @ prova EVT/P |
| BAJAAPP-103's repeated input blocks on `entry.php` / `save_entry.php`, and `dashboard.php`'s phone layout (BAJAAPP-106) | (develop, after the switch-over began) | | the same prova.enter_scores @ prova EVT/P |

**Prizes**

| Call site | Legacy check | Code | Now |
|---|---|---|---|
| `premiacoes.php`, `premiacao_view.php`, `premiacao_pdf.php` | `permissionCheck('PREMIACAO')` | `EVT_PREMIACAO` | premiacao.view @ evento EVT |
| the same three, drafts (`$isAdmin`) | `$user->hasPermission('admin')` | `admin` | premiacao.manage @ evento EVT |
| `admin_premiacoes.php`, `premiacao_admin.php` | `permissionCheck('admin')` | `admin` | premiacao.manage @ evento EVT |

**Timers**

| Call site | Legacy check | Code | Now |
|---|---|---|---|
| `admin_timers.php`, `timer_admin.php`, `timer_tts.php` | `permissionCheck('TIMER_ADMIN')` | `EVT_TIMER_ADMIN` | timer.manage @ evento EVT |
| `admin_timers.php`, "Voltar" target | `$user->hasPermission('admin')` | `admin` | evento.manage @ evento EVT |
| `TimerAcesso::podeConfigurar` (`timer.php`) | `admin` or `<ev>_TIMER_ADMIN` in the row | `admin`, `EVT_TIMER_ADMIN` | timer.manage @ evento of the timer |
| `TimerAcesso::podeUsar` (`timer.php`, `timer_action.php`, by id) | the above, or `<ev>_TIMER_<id>` | `EVT_TIMER_<id>` | the above, or timer.operate @ evento of the timer |

Opening a timer by its access or view key (`?k=`) needs no session and is
unchanged.

**Lap counting** (`Contagem\Access\ContagemAccess`). Every one also requires
the prova to be in the request's event, as before.

| Call site | Legacy check | Code | Now |
|---|---|---|---|
| `isController` (`contagem.php` hub, `requireController` in `contagem_controle.php`, `contagem_revisao.php`, `contagem_fontes.php`, `contagem_contadores.php`, `contagem_exportar.php`, `Review\Pagina`) | `hasPermission($prova)` | `EVT_P` | contagem.control @ prova |
| `isCounter` | `hasPermission($prova . '_CONT')` | `EVT_P_CONT` | contagem.count @ prova |
| `canUsePitLog` (`contagem_box.php`, `contagem_dispositivo.php`) | controller, or `hasPermission($prova . '_BOX')` | `EVT_P_BOX` | controller, or contagem.pit_log @ prova |
| `canCountOn` (`contagem_contar.php`, `contagem_dispositivo.php`) | controller, or a link in `contagem_fonte_usuario` | `EVT_P` | contagem.control @ prova, or the link (unchanged) |
| `mayEnter` | controller, counter or pit log | | the three above |
| `userMayStillLogStops` (upload endpoint, `Sync\SyncHandler`; no session) | `admin`, `<ev>_<P>` or `<ev>_<P>_BOX` in the row | `admin`, `EVT_P`, `EVT_P_BOX` | contagem.control or contagem.pit_log @ prova, for the device's user |
| `contagem_controle.php`, wiping a started race | `hasPermission('admin')` | `admin` | prova.configure @ prova |
| `CounterLinks::link` / `unlink` (writes) | added / removed `EVT_P_CONT` | | gives / revokes lap_counter @ prova, by the controller's contagem.control (`grantByAuthority`) |
| `PitLoggers::add` / `remove` / `listForProva` | added / removed / searched `EVT_P_BOX` | | gives / revokes / lists pit_logger @ prova, the same way |
| `scripts/contagem-simular-apoio.php` (dev only) | added `EVT_P_BOX` to the simulation user | | gives pit_logger @ prova, straight to the tables |

**Certificates**

| Call site | Legacy check | Code | Now |
|---|---|---|---|
| `Certificado\Insercao\Acesso::exigir` (`certificados.php`, `certificados_lote.php`, `certificados_nome.php`, `certificados_busca.php`, `certificados_requerimentos.php`, `lotes.php`, `lote.php`) and `::permitido` | `hasPermission('certificados')` (global) | `certificados` (`Acesso::PERMISSAO`) | `Acesso::usuarioPode`: certificado.manage on every top-level program |
| BAJAAPP-104's actions on those pages: `certificados_nome.php?requerimento=` (a name filled from a report), the CPF correction and "Baixar linhas com erro" on `certificados_lote.php`, the batch authors and corrections on `lote.php`, the closing of reports on `certificados_requerimentos.php`, revealing a masked document on `certificados_busca.php` | (written on develop after the switch-over began; never had their own check) | | the same `Acesso::exigir` at the top of each page, before any of them runs (`tests/certificado/acesso_paginas_test.php`) |
| `Certificado\Requerimento\Destinatarios::contasComPermissao` (who gets the reports) | `certificados` or `admin` in the row | `certificados`, `admin` | `Acesso::usuarioPode`, per user |

**Queues**

| Call site | Legacy check | Code | Now |
|---|---|---|---|
| `Fila::getFilasUsuario` (the app's `/filas`), "ADMIN" entries | codes containing `FILA` in the row | `EVT_FILA_<n>_ADMIN` | fila.manage @ fila, for every queue of an unfinished event |
| `/api/app/queue` and below (`QueueEndpoints`, BAJAAPP-149) | | | fila.manage @ fila |
| `/api/app/queue/team` and below (`QueueTeamEndpoints`, BAJAAPP-149) | | | `Fila::checkPermissaoFila`: that car's code or fila.manage @ fila |
| `/api/app/queue/settings` (`QueueSettingsEndpoints`, BAJAAPP-149) | `permissionCheck('admin')` | `admin` | fila.manage @ evento |
| `Fila::getFilasUsuario` / `checkPermissaoFila`, team half | the team's code in the row | `EVT_FILA_<n>_<team>` | **unchanged** (not a role; teams package) |
| `admin_filas.php`, `juiz/fila.php` | `permissionCheck('admin')` | `admin` | only lead to the app, which checks |
| `admin_fila_acesso.php` (teams' codes in bulk) | `permissionCheck('admin')` | `admin` | fila.manage on an event or above; each queue touched: fila.manage @ fila |

**Admin pages**

| Call site | Legacy check | Code | Now |
|---|---|---|---|
| `admin.php` | `permissionCheck('admin')` | `admin` | evento.manage @ evento EVT |
| `admin_eventos.php` | `permissionCheck('admin')` | `admin` | evento.manage somewhere; lists the events where it holds |
| `evento.php` | `permissionCheck('admin')` | `admin` | `?id=`: evento.manage @ that event; `?novo`: evento.manage somewhere; saving: evento.manage @ the program chosen; moving to another program: also evento.manage @ the program it leaves, then a confirmation (BAJAAPP-115) |
| `evento.php`, "Evento padrão site?" | `permissionCheck('admin')` | `admin` | programa.manage @ platform (BAJAAPP-115); otherwise ignored |
| `clonar_evento.php` | `permissionCheck('admin')` | `admin` | evento.manage somewhere; cloning: evento.manage @ the reference event's program |
| `ajuda_menu.php` | `permissionCheck('admin')` | `admin` | evento.manage somewhere |
| the event's cars (`/api/app/cars`, `/api/app/car`); was `admin_equipes.php`, `equipe.php` | `permissionCheck('admin')` | `admin` | equipe.manage @ evento EVT |
| `admin_provas.php`, `ajuda_prova.php`, `prova.php?nova` | `permissionCheck('admin')` | `admin` | prova.configure @ evento EVT (`prova.php?nova=true` even when `id` is sent too, BAJAAPP-115) |
| `prova.php?id=P`, `prova_log.php`, `torneio.php` | `permissionCheck('admin')` | `admin` | prova.configure @ prova EVT/P |
| BAJAAPP-102/103's prova settings (positions, repeated input groups) on `prova.php`, and their help on `ajuda_prova.php` / `ajuda_resultado.php` | (develop, after the switch-over began) | | the page's own check above |
| `admin_resultados.php`, `resultado.php`, `ajuda_resultado.php` | `permissionCheck('admin')` | `admin` | resultado.edit @ evento EVT |
| `admin_push.php` | `permissionCheck('admin')` | `admin` | notificacao.send @ evento EVT; now leads to the app (`NotificationSendingEndpoints`), which sends only to EVT's own teams (BAJAAPP-153) |
| `admin_usuarios.php`, `admin_usuario.php` | `permissionCheck('admin')` | `admin` | role.grant somewhere; shown and counted: only grants on places the viewer covers (`GrantableNodes::covers`, BAJAAPP-115) |
| `admin_users.php`, `user.php` | `permissionCheck('admin')` | `admin` | role.grant @ evento EVT (read only now); `user.php`'s log: EVT's provas only, and during spoilers only provas the viewer may configure or score (`Juiz\RegistroDoUsuario`, BAJAAPP-115) |
| `admin_programas.php` (BAJAAPP-90), and its link on `admin.php` | (new page) | | programa.manage @ platform |
| `Auth\StaffCookie::isStaff` (`src/bootstrap.php`) | `index` or `admin` in the row | `index`, `admin` | `isStaff`: any active grant |

**Out of scope, unchanged:**

- a team's own queue code, `EVT_FILA_<n>_<team>`, read and written by
  `Fila` and `admin_fila_acesso.php`. It belongs to the teams package. A
  request for team "ADMIN" never matches the old `_ADMIN` code;
- `resultado.authorized_users`, who sees a resultado past its spoilers
  (`Results\ViewerContext`). It's a list of usernames per resultado, a
  separate concept. The name compared is that of the viewer's row, never the
  forum's, so somebody who only registers a listed name sees nothing early.

### From the legacy codes

`Baja\Rbac\Legacy\LegacyCode` is the table. The migration uses it, and so do
the tests that say "a user with code X":

| Legacy code | Becomes |
|---|---|
| `admin` | platform_admin on the platform (already given in phase 2) |
| `certificados` | certificate_manager on every top-level program |
| `index` | nothing (dropped on purpose) |
| `EVT_PREMIACAO` | awards_viewer on the event |
| `EVT_TIMER_ADMIN` | timer_manager on the event |
| `EVT_TIMER_<id>` | timer_operator on the event |
| `EVT_FILA_<n>_ADMIN` | queue_manager on queue n |
| `EVT_FILA_<n>_<team>` | nothing: kept in `user.permissions` |
| `EVT_P_CONT` | lap_counter on prova P |
| `EVT_P_BOX` | pit_logger on prova P |
| `EVT_P` | judge on prova P (score entry and race control, as the code was) |
| anything else, or one naming an event, prova, queue or timer that doesn't exist | nothing: **listed** as unmapped |

### The data migration

`PropelMigration_1793110000` adds the four roles and `premiacao.view`, then
turns every legacy code into a grant, once (`LegacyGrantPlan`):

- `granted_by` NULL (the migration), `granted_at` now, one `role_audit` row
  per grant whose details name the legacy code;
- a grant on an event, prova or queue ends at 23:59:59 on `data_fim` + the
  configured days (`rbac.dias_apos_evento`, 0 by default), as `GrantExpiry`
  would end it;
- a grant on an event with no `data_fim` ends at 23:59:59 on **31 December
  of the event's year**, read from its code (26BR is 2026; a code that
  doesn't start with two digits uses `evento.ano`, or the current year).
  Never no end (BAJAAPP-115): setting the date later doesn't touch grants
  that exist. The migration lists each such event with the end it gave and
  the grants, so an admin can check them and give the role again where it
  must last longer;
- a grant whose end has already passed (an event that ended earlier) is still
  written, so the record stays, and is listed. It gives nothing. **So judges
  of events that have ended lose access to those events.**
  That's the expiry rule, applied to the old codes;
- a grant the user already holds (the phase 2 platform admins) is not
  written again. Running the plan twice writes nothing the second time;
- codes that map to nothing are listed with their user and a reason.

It prints all of this when it runs. Read the output and act on the lists.

The dev seed (`12-rbac-switchover.sql`) gives the seed users their grants
**with no end**. 26BR ended in March 2026, and with real ends the dev stack's
judges would be locked out.

### Decided differences

`tests/Rbac/Db/CallSiteParityTest.php` asks every call site, for every kind
of legacy code, at matching and non-matching places, and expects the old
answer (`tests/Support/LegacyOracle.php`, a copy of every removed check).
These differences are deliberate. The test lists each one and checks both
the old and the new answer:

1. **The judge start page** opens for anyone with a grant in the event or
   above. Before, `index` opened it in any event (with nothing on it), and a
   user holding only `index` got in.
2. **The staff cookie** follows a grant. `index` alone made you staff.
3. **A timer operator runs every timer of their event**, not one (timers
   aren't scope nodes; decided in phase 2).
4. **A platform admin manages every queue** on the queue site. Before,
   `admin` wasn't enough there: `Fila` read only the queue's own code.

And a few that come from asking about real places:

- a place that doesn't exist answers no. `entry.php?p=XYZ` no longer gets
  past the check for an admin, and a team's code can't be added for a queue
  that doesn't exist;
- a legacy code for a timer, queue or prova that no longer exists maps to
  nothing (and is listed);
- user pages no longer delete user rows (grants and the audit trail refer to
  them).

Program and event managers are new roles with no legacy counterpart. The
event pages (`admin_eventos.php`, `evento.php`, `clonar_evento.php`) work
for them, limited to their program or event.

### The role page

`juiz/admin_usuario.php` replaced editing the raw permission list. It's a
stopgap until the role screens of the new site (BAJAAPP-78). For anyone with
role.grant somewhere, it shows:

- the user's active grants: role, place, end ("sem fim" when none), who gave
  it ("migração" for the migration), and "Remover" where the viewer may take
  it away;
- a form to give a role, step by step (BAJAAPP-116, `Baja\Rbac\Picker`):
  - **Papel** first. Until a role is chosen, "Onde" says "Escolha o papel
    primeiro". The role's allowed place types decide how deep "Onde" goes
    (`PlacePicker::depth`): the platform (nothing to choose), a program,
    an event, or an event's provas and queues;
  - **Onde**: a program select (the tree, regions indented under Baja SAE
    BRASIL, inactive programs last and marked), then that program's events
    (its regions' too, labelled `26SU · Baja Sul · 20–22/11/2026`, newest
    first), then the event's provas and queues as checkboxes with "marcar
    todas". Every list holds only places the viewer may give roles on
    (role.grant there or above, the rule of `GrantableNodes`); a level with
    one option is chosen and shown as text. A program is listed when the
    viewer covers it or one of its own events offers something, so a
    manager of Baja Sul sees only Baja Sul. A type the role also allows
    above its deepest one is a "whole" choice: "o evento inteiro (todas as
    provas, inclusive as criadas depois)", which grants on the event, and
    for a program role "Todos os programas de topo", one grant per top
    program the viewer covers (what the certificate pages need);
  - the events listed at first (`EventWindow`): those to come, in progress,
    ended in the last 30 days, and undated ones whose code is this year or
    next; "mostrar eventos anteriores" lists the rest. The one in progress,
    or else the next to start, is chosen for you;
  - "+ outro lugar" adds another row (program, event, provas), for a batch
    across events. The whole form is still one `grantOnMany`: all or
    nothing, the same place once, at most 200;
  - **Até**: an optional date. Next to it the page says when the role will
    end ("Termina em 22/11/2026 às 23:59"; the earliest, with a note, when
    the places differ), from `RoleGranting::previewEnd`, the same code that
    gives it. An end already gone shows in red ("Já passou: escolha uma
    data.") and the button is refused with those words; an event with no
    `data_fim` asks for a date;
  - a summary line above the button: "Juiz em 3 lugares: 26SU · Enduro,
    Tração, Suspensão".

  Without JavaScript each level is a select with a "continuar" button that
  sends the form back to the page without `act` (nothing is given) to show
  the next one. With it, `default/js/papel-lugares.js` asks the page
  `?lugares=1` with the form's fields and fills the next level in place.
  That JSON is read only (no form token), needs role.grant somewhere like
  the page, and holds nothing the form would not show the viewer. Every
  level, the end note and the summary keep their room while they load, so
  nothing moves by itself. A form whose role or event was changed and sent
  without "continuar" (the ticked provas would be another event's) is
  refused with "A escolha mudou antes de continuar". Places sent as plain
  `nodes[]` (scripts, the HTTP tests) are still accepted and judged.

  If a place is refused nothing is given, the page lists each refused
  place with its reason and keeps the form as it was;
- a team's queue codes, read only, with a link to `admin_fila_acesso.php`;
- "Papéis dados por ...": the active grants this user gave that the viewer
  may take away, each with "Remover", and "Remover todos" (all or nothing,
  `revokeMany`). Each also has a checkbox for "Remover selecionados", and
  so do the user's own grants that the viewer may take away (`act=
  revoke_selected`, all or nothing; ids the viewer may not remove, or of
  another user, are left out first; BAJAAPP-116). Right after the viewer takes away a grant of this user
  that carried role.grant, the page points at that list: those grants
  stay unless someone removes them (BAJAAPP-115).

Only grants on places the viewer covers (role.grant there or above) are
shown, here and in the counts on `admin_usuarios.php`; a grant on a place
that no longer exists only to role.grant holders on the platform.

Every change goes through `RoleGranting::grantOnMany` / `revoke`, with the form's
CSRF token. The delegation rules, the expiry cap and the audit trail apply,
and a refusal is shown in Portuguese (`Juiz\Papeis`), never with the
core's English message.

The juiz start page links to `admin_usuarios.php` ("Papéis") for anyone
holding role.grant somewhere, since a head judge cannot open `admin.php`;
the users page's "Voltar" goes back to `admin.php` for an event manager
and to the start page for everyone else (BAJAAPP-116). `admin_users.php` and
`user.php` (the per-event pages) became read only and link to it.
`admin_usuarios.php` creates a user row holding nothing.

Names: `UserQuery::findOneByUsername()` finds the exact name only (capital
letters aside), as in the forum. The table cannot hold two names that differ
only by an accent, so adding the second one is refused with a message
(`UsernameTaken`). A name never decides who somebody is: see
[Whose row is it](#whose-row-is-it).

### Rolling back

`user.permissions` is left exactly as it was, for one release.
Deploying the previous release puts every page back on the legacy codes,
with the access everyone had before the switch-over. What is lost then:

- roles given after the switch-over (on the role page, or counters and pit
  loggers added by a controller): the old code reads only the column. Before
  rolling back, list them
  (`SELECT * FROM user_role WHERE granted_by IS NOT NULL AND revoked_at IS NULL`)
  and add the matching codes on the old pages afterwards;
- revocations after the switch-over: the old codes are still in the column.

The grants can stay in the database during a rollback; nothing in the old
release reads them. `PropelMigration_1793110000::getDownSQL()` removes the
migration's grants and the four roles. That's only needed to undo the
migration completely, never to roll the code back.

After the release that proves the switch-over, drop the column's staff codes
(everything but the teams' queue codes), or the column itself once the teams
package has moved those.

## Whose row is it

People log in on the forum, and their roles are on a row of our `user` table.
`user.forum_user_id` says whose row it is: the **number** of the forum account
(`phpbb_users.user_id`). The name can't say it. On the forum an account can
change its name, and then somebody else can register the old one. The number
stays with the account.

The rules:

- **Access goes by the number.** `Session` and the API's `Caller` look for the row
  with `UserQuery::findOneByForumAccount()`.
- **A row with no number gives no access to anybody**, and no login fills the
  number in. `Authorization` and the queues' codes (`Fila`) refuse such a row too,
  and nobody can give it a role.
- **A renamed account keeps its roles, and our row keeps the old name.** The score
  log and the lap counting look people up by that name. So whatever is saved or
  looked up by name uses the name of the row, not the forum's. The users' pages
  show the forum's current name beside ours.
- **Whoever takes the old name gets nothing**, and can't be added as a user while
  our row has that name. The page says why.
- **Only `Baja\Auth\UserAccounts` creates rows.** It asks the forum for the account
  first. No account, or no answer from the forum: no row. A test
  (`OnlyUserAccountsCreatesUsersTest`) fails if other code creates one.
- A row without a number that holds a role or a team's queue code is never handed
  over by adding its name on a page. A person confirms it with the command below.

`Session::setForcedSession()` is for tests only.

### The command

`scripts/vincular-contas.php` ties the rows that have no number. It ties a row to
the account with the same name (capital letters aside), and lists apart, each with
the reason, the rows it can't be sure about:

- no account has the name, or more than one does;
- the account is a robot, "Anonymous", switched off, or already another row's;
- the account was registered **after** the row was first used, so the name may have
  changed hands. "First used" is the first score or the first role, whichever came
  first. For roles that came from the old codes, that day is the day of the
  switch-over, not the day the person got them: there, the first score is what
  helps;
- the volunteer's record of the row points to another account.

```
php scripts/vincular-contas.php                         # shows, writes nothing
php scripts/vincular-contas.php --apply                 # ties the first list, all or nothing
php scripts/vincular-contas.php --tie 40=812            # shows one row and one account
php scripts/vincular-contas.php --tie 40=812 --apply    # ties them
```

It may run at any time. It also lists the tied rows whose account is gone, or has
another name now.

### Putting it on a server

**Staging first, then production.** The number has to be there before the code that
asks for it, or nobody has access. So the command runs while the old code is still
serving: it is one file, and needs nothing from the new release.

All commands from `baja-infra/`, with `dc`, `sql` and `BRANCH` as in
[`equipes.md`](equipes.md#the-registry-and-the-import). The names below are invented.

**1. Back up**, and note the version to go back to, as in step 1 there.

**2. Migrate, with the old code still running.** It adds an empty column, which the
old code ignores.

```
M=baja-php/generated-migrations
C=baja-php/scripts/vincular-contas.php
git fetch origin
git show "origin/$BRANCH:$M/PropelMigration_1799650000.php" > "../$M/PropelMigration_1799650000.php"
git show "origin/$BRANCH:$C" > "../$C"
dc exec baja-app sh -c './propel migration:status --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=$PHPBB_DB_USER;password=$PHPBB_DB_PASS"'
```

Expected:

```
1 migration needs to be executed:
   PropelMigration_1799650000 
```

**If the list has others, stop** and find out why they were never applied. Then:

```
dc exec baja-app sh -c './propel migration:migrate --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=$PHPBB_DB_USER;password=$PHPBB_DB_PASS"'
```

Expected:

```
1 migration to execute
Executing migration PropelMigration_1799650000 up
user.forum_user_id, the forum account of each user (BAJAAPP-161)
1 of 1 SQL statements executed successfully on datasource "resultados"
Migration complete. No further migration to execute.
```

**3. See what the command would do.** It writes nothing:

```
dc exec baja-app php scripts/vincular-contas.php
```

Expected, with the server's own names and numbers:

```
Trial: nothing is written. Use --apply to write.

To tie: 4
  row 901, "ana.exemplo" -> account 812, registered on 2011-05-10: PLATFORM ADMINISTRATOR, 1 active role
  row 902, "bruno.exemplo" -> account 815, registered on 2014-02-03: 1 active role
  row 903, "Carla Exemplo" -> account 819, registered on 2016-08-21: 0 active roles
  row 904, "davi.exemplo" -> account 821, registered on 2018-01-30: 0 active roles

Listed apart, not tied: 2
  row 906, "fabio.exemplo": 1 active role
      the account 823 was registered on 2023-11-05, after the row was first used, on 2019-03-22 (a score): the name may have changed hands
      if it is the same person: --tie 906=823 --apply
  row 905, "elisa.antiga": 0 active roles
      there is no forum account with this name

Tied before: 0

ATTENTION: rows listed apart that have an active role or a queue code: 1. They give no access until they are confirmed with --tie.
```

**Stop if your own row is not under "To tie".** Without it, you would be locked out
by the new code. If it is listed apart, step 4 ties it.

**4. The rows listed apart.** Each one loses its access with the new code, until it
is confirmed. The last line says how many of them have any. For each, ask yourself
whether the account is the same person as the row. First look:

```
dc exec baja-app php scripts/vincular-contas.php --tie 906=823
```

Expected:

```
Row 906, "fabio.exemplo": 1 active role.
To tie to the account 823, "fabio.exemplo", registered on 2023-11-05.
ATTENTION: the account 823 was registered on 2023-11-05, after the row was first used, on 2019-03-22 (a score): the name may have changed hands.
Trial: nothing was written. If this is the same person, run it again with --apply.
```

Then, if it is the same person, the same line with `--apply`. Expected: the same,
ending with `Tied.`. Leave the ones that nobody recognises.

**5. Tie the others**, and look once more:

```
dc exec baja-app php scripts/vincular-contas.php --apply
dc exec baja-app php scripts/vincular-contas.php
```

Expected, the first time: the list of step 3 again, with `Tied now:` and the number
of rows near the end. The second time:

```
Trial: nothing is written. Use --apply to write.

To tie: 0

Listed apart, not tied: 1
  row 905, "elisa.antiga": 0 active roles
      there is no forum account with this name

Tied before: 5

Nobody listed apart has an active role or a queue code.
```

**6. The new code.** Remove the two files, so that `git pull` can bring them, and go
on with the rest of the release:

```
rm "../$M/PropelMigration_1799650000.php" "../$C"
git pull
```

**7. Once more.** The old code may have created rows meanwhile, without a number:

```
dc exec baja-app php scripts/vincular-contas.php --apply
```

Expected: `Tied now: 0`, or the rows created since step 5.

**8. Check.** Log in to the app and to the judge area. Expected: the same menus as
before.

### Going back

**The code only** is enough: put back the version of step 1. It goes by the name
again and ignores the column. **Before going forward again, do step 5 again.**

`migration:down` deletes every number. It is only for undoing the whole change, and
never while the new code is running: nobody would have access.

**Locked out** with the new code? On the server's terminal, find your account's
number on the forum (the `u=` in your profile's address) and your row's, and tie them:

```
sql "SELECT user_id, username, forum_user_id FROM user WHERE username = 'ana.exemplo'"
dc exec baja-app php scripts/vincular-contas.php --tie 901=812 --apply
```

**The forum's database was restored from an older backup?** New accounts could get
numbers that our rows already have. Do step 6 of
[`backup-restore.md`](backup-restore.md#restore-a-database) before the forum opens.

## Caching

Roles and grants are read once per `RbacServices` and kept nowhere else (no
Redis). `RbacServices::forRequest()` keeps one set for the length of one PHP
request, so a grant made or revoked shows on the next request. The same goes
for the program tree: `ProgramaResolver`, the parent finders and
`Authorization`'s list of top-level programs keep what they read for one
request only, so an edit on `admin_programas.php` (which redirects after
saving) is seen on the next one. A
long-running script should call `RbacServices::create()` whenever it needs
fresh answers.

## Code

```
src/Baja/Programa/       ProgramaTree, ProgramaResolver, ProgramaAdmin (the program admin page's rules)
src/Baja/Rbac/
  Authorization.php      the one door the pages use (phase 3)
  GrantableNodes.php     the places a user may give roles on, for the role page
  Picker/                the role page's step-by-step place picker (BAJAAPP-116): PlaceCatalog,
                         EventWindow, PickerState, PlacePicker
  Scope/                 ScopeType, ScopeNode, ScopeTree, ParentFinder, Parents/
  Permission/            Permission (the catalogue)
  Role/                  Role, RoleRepository
  Grant/                 Grant, GrantRepository
  Authorization/         Authorizer
  Delegation/            RoleGranting, RoleEditor, GrantRefused, GrantBatch, BatchRefused
  Expiry/                GrantExpiry
  Audit/                 AuditLog, DatabaseAuditLog
  Legacy/                LegacyCode (code -> grant), LegacyGrantPlan (the migration's data step)
  RbacServices.php       wires one request's set
src/Baja/Contagem/Access/ContagemRoles.php   the counter and pit logger roles, by the controller's authority
src/Baja/Juiz/Papeis.php                     refusals in Portuguese, for the role page
src/Baja/Juiz/FimDoPapel.php, LugaresHtml.php the role page's end note and picker rows
```

The tables (`programa`, `role`, `role_permission`, `user_role`,
`role_audit`) and `evento.data_inicio` / `data_fim` are in `schema.xml`, with
comments. The `role_audit` triggers are in `PropelMigration_1793100000`,
which explains them; `schema.xml` can't describe triggers. The RBAC tables are read
with plain SQL, not with generated models.

## Tests

```
docker compose exec baja-app vendor/bin/phpunit --testsuite unit --filter 'Programa|Rbac'
docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite db --group programa
docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite db --group rbac
docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite db --filter HttpJudgePagesTest
```

The page tests of BAJAAPP-115 (`EventoPageTest`, `ProvaPageTest`,
`UserPagesTest`, `ProgramaMovePageTest`,
and BAJAAPP-116's `RolePickerPageTest`, on `RbacPageTestCase`) run the real `juiz/` page files in a PHP
process each, without a web server or forum, so they are in the rbac group
and CI runs them.

The last command needs the whole dev stack (it logs in at the forum and
asks nginx for the pages); CI doesn't run it. Neither does CI run the HTTP
harnesses that give their users grants (`tests/csrf/http-test.sh`,
`tests/certificado/insercao-http-test.sh`, `tests/results-caching/http-test.sh`,
`tests/smoke-test.sh`). Run those before merging a change to access.

The database tests create made-up events (96BR, 96SE, 96AR, 96FA, 97BR),
users (`zzrbac_*`) and roles (`zz_*`), and remove them afterwards. Tests that
need "a user holding legacy code X" give them the grant the migration makes
of X (`tests/Support/LegacyGrants.php`, the same `LegacyCode` table), so each
of them is also a small parity check. The
exception is their `role_audit` rows, which the triggers keep. Those rows
name users and roles that no longer exist, and `AUTO_INCREMENT` never reuses
those ids, so no later test reads them as its own. CI runs both groups.
