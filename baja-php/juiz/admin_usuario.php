<?php
namespace Baja\Juiz;

use Baja\Auth\Csrf;
use Baja\Auth\UserAccounts;
use Baja\Contagem\Access\ContagemAccess;
use Baja\Contagem\Access\ContagemRoles;
use Baja\Fila\Fila;
use Baja\Model\ProvaQuery;
use Baja\Model\UserQuery;
use Baja\Rbac\Authorization;
use Baja\Rbac\Delegation\BatchRefused;
use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\GrantableNodes;
use Baja\Rbac\Grant\GrantRepository;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Picker\EventWindow;
use Baja\Rbac\Picker\PickerState;
use Baja\Rbac\Picker\PlaceCatalog;
use Baja\Rbac\Picker\PlacePicker;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Session;
use DateTimeImmutable;
use Propel\Runtime\Propel;

// One user's roles (BAJAAPP-76): their active grants, each with its place
// and end, and a form to give a role or take one away. Every change goes
// through RoleGranting, so the delegation rules, the expiry cap and the
// audit trail apply (docs/rbac.md). A stopgap until the role screens of the
// new site (BAJAAPP-78).
//
// For anyone who may give roles somewhere (role.grant): a platform admin
// everywhere, a head judge on their prova. The form offers only the places
// they cover, and RoleGranting checks again. Several places may be given
// at once (BAJAAPP-91): RoleGranting::grantOnMany gives them all or none.
//
// The places are chosen step by step (BAJAAPP-116, Baja\Rbac\Picker): the
// role, then the program, the event, the provas. Without JavaScript each
// step is a select and a "continuar" button that sends the form back here
// (without act, so nothing is given) to show the next one. With it, the
// script js/papel-lugares.js asks this page for the next step
// (?lugares=1, below) and fills it in place. "+ outro lugar" adds another
// row of the same, for a batch across events. Next to "Até", the page says
// when the role will end, worked out by the code that gives it.
//
// The legacy permission list (user.permissions) is not edited here any
// more: it is frozen for one release, for rollback. Teams' own queue codes,
// which are not roles, are shown read-only and managed in
// admin_fila_acesso.php.
//
// Since BAJAAPP-115 the page shows only grants on places the viewer covers
// (GrantableNodes::covers), and lists the grants this user GAVE that the
// viewer may take away, with "remove all": a grant outlives the revoking of
// the grant it was made with, so after taking away someone's right to give
// roles, these are what is left to look at. Nothing is taken away by
// itself: a person decides.

$granter = Session::getCurrentUser();
if (!Authorization::canAnywhere($granter, Permission::ROLE_GRANT)) {
    die(Authorization::REFUSAL);
}

// Giving and taking roles: refused without the form's token (Baja\Auth\Csrf).
if (isset($_REQUEST['act'])) Csrf::enforce();

$rbac = Authorization::services();
$h = fn($s) => htmlspecialchars((string)$s);

// The roles the viewer may pick. A system role only for those who may
// edit roles (RoleGranting refuses it to anyone else anyway). A role given
// only on places this form does not have (volunteer activities) is left out.
$papeis = array_filter($rbac->roles->all(), fn($r) => PlacePicker::depth($r) !== PlacePicker::DEPTH_NONE && (!$r->isSystem
    || Authorization::can($granter, Permission::ROLE_MANAGE, ScopeNode::platform())));
usort($papeis, fn($a, $b) => strcmp($a->name, $b->name));
$papelPorCodigo = [];
foreach ($papeis as $r) $papelPorCodigo[$r->code] = $r;

// The place picker: every place there is, offered only where the viewer
// may give roles (GrantableNodes' rule: role.grant on it or above).
$picker = new PlacePicker(
    PlaceCatalog::fromDatabase(Propel::getReadConnection('resultados')),
    fn(ScopeNode $node): bool => Authorization::can($granter, Permission::ROLE_GRANT, $node),
    new EventWindow($rbac->clock->now()),
);
$rotuloDe = fn(ScopeNode $node): string => $picker->label($node);

// Everything the form shows for one state of it: each row's levels, the
// places it asks for, the end note and the summary line. The same for the
// page and for the script (?lugares=1), so both show the same thing.
$montar = function (PickerState $estado) use ($picker, $papelPorCodigo, $rbac, $granter): array {
    $papel = $papelPorCodigo[$estado->roleCode] ?? null;
    $linhas = [];
    foreach ($estado->rows as $numero => $linha) {
        $linhas[$numero] = $picker->rowView($papel, $linha, $estado);
    }
    $lugares = $picker->places($papel, $linhas, $estado);

    // The end each place would get, from the code that gives it.
    $dia = $estado->validUntil === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $estado->validUntil);
    $fim = $dia === false
        ? ['texto' => 'Data de término inválida.', 'erro' => true]
        : FimDoPapel::nota($papel === null ? [] : $lugares, fn(ScopeNode $node) => $rbac->granting->previewEnd(
            (int) $granter->getUserId(), $papel->code, $node, $dia?->setTime(23, 59, 59)));

    return [
        'papel' => $papel,
        'profundidade' => PlacePicker::depth($papel),
        'linhas' => $linhas,
        'lugares' => $lugares,
        'fim' => $fim,
        'resumo' => $picker->summary($papel, $lugares),
    ];
};

// The script's question (BAJAAPP-116): the form's fields in, the next
// level out, as JSON. Read only, so no form token; nothing in it the form
// itself would not show this viewer.
if (isset($_GET['lugares'])) {
    $montado = $montar(PickerState::fromRequest($_GET));
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'profundidade' => $montado['profundidade'],
        'papel' => $montado['papel']?->code ?? '',
        // An object keyed by row number, as the rows are named in the form.
        'linhas' => (object) $montado['linhas'],
        'fim' => $montado['fim'],
        'resumo' => $montado['resumo'],
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

if (!isset($_REQUEST['id'])) { header("Location: admin_usuarios.php"); exit(); }

$user = UserQuery::create()->findOneByUserId($_REQUEST['id']);
if (!$user) { header("Location: admin_usuarios.php"); exit(); }

// A refusal is shown in the table of the form that asked: giving in the
// form at the bottom, taking away in the list of grants.
$erroDar = null;
$erroRemover = null;
$aviso = $_GET['ok'] ?? null;

// What the form holds: as it was sent ("continuar", "+ outro lugar", or a
// refused "Dar papel"), or empty.
$estado = PickerState::fromRequest($_SERVER['REQUEST_METHOD'] === 'POST' && !in_array($_REQUEST['act'] ?? '', ['revoke', 'revoke_selected', 'revoke_given'], true) ? $_POST : []);
if (isset($_POST['remover_linha']) && is_string($_POST['remover_linha'])) $estado = $estado->withoutRow((int) $_POST['remover_linha']);
if (isset($_POST['mais_linha'])) $estado = $estado->withNewRow();
$montado = $montar($estado);

// The places refused in the last batch, each with its reason (BAJAAPP-91).
$recusados = [];

if (@$_REQUEST['act'] == 'grant') {
    $roleCode = $estado->roleCode;
    $nodes = $montado['lugares'];
    // A ticked place of a kind there is not ("xyz:1"): from a tampered form.
    $valoresInvalidos = false;
    foreach ($estado->nodes as $valor) {
        $parts = explode(':', $valor, 2);
        if (count($parts) !== 2 || ScopeNode::fromStored($parts[0], $parts[1]) === null) $valoresInvalidos = true;
    }

    // Empty end date: the RBAC core decides (the event's last day, never
    // after the granter's own right to grant there). A date: until 23:59:59
    // that day, on every place.
    $validUntil = null;
    if ($estado->validUntil !== '') {
        $dia = DateTimeImmutable::createFromFormat('!Y-m-d', $estado->validUntil);
        $validUntil = $dia === false ? false : $dia->setTime(23, 59, 59);
    }

    if (PlacePicker::isStale($estado, $montado['linhas'])) {
        // Without JavaScript: a select changed and "Dar papel" pressed
        // before "continuar". The provas ticked may be another event's.
        $erroDar = 'A escolha mudou antes de "continuar": confira os lugares abaixo e envie de novo.';
    } elseif ($roleCode === '' || ($nodes === [] && !$valoresInvalidos)) {
        $erroDar = 'Escolha o papel e pelo menos um lugar.';
    } elseif ($valoresInvalidos) {
        $erroDar = 'Um dos lugares marcados não existe.';
    } elseif ($validUntil === false) {
        $erroDar = 'Data de término inválida.';
    } else {
        // All or nothing (RoleGranting::grantOnMany): one refused place and
        // no place is given; the page then lists each refused one.
        try {
            $batch = $rbac->granting->grantOnMany((int) $granter->getUserId(), (int) $user->getUserId(), $roleCode, $nodes, $validUntil);
            $cobertos = [];
            foreach ($batch->covered as $c) $cobertos[$c['node']->key()] = $c['by']->key();
            header('Location: admin_usuario.php?' . http_build_query(['id' => $user->getUserId(), 'ok' => 'dado', 'n' => count($batch->granted), 'cobertos' => $cobertos]));
            exit();
        } catch (BatchRefused $batchRefused) {
            foreach ($batchRefused->refusals as $r) {
                $recusados[] = [$rotuloDe($r['node']), Papeis::recusa($r['refused'])];
            }
            $erroDar = count($recusados) === 1
                ? 'um lugar foi recusado, e por isso nenhum foi dado. Desmarque-o ou corrija e envie de novo.'
                : count($recusados) . ' lugares foram recusados, e por isso nenhum foi dado. Desmarque-os ou corrija e envie de novo.';
        } catch (GrantRefused $refused) {
            $erroDar = Papeis::recusa($refused);
        }
    }
}

// After a batch: how many places got the role, and which ticked places
// were left out because a ticked place above them already reaches them.
// Read back from the redirect's query string; only labels are shown.
$dadosEm = (int) ($_GET['n'] ?? 0);
$cobertosAviso = [];
foreach (is_array($_GET['cobertos'] ?? null) ? $_GET['cobertos'] : [] as $de => $por) {
    $partsDe = explode(':', (string) $de, 2);
    $partsPor = explode(':', (string) $por, 2);
    $nodeDe = count($partsDe) === 2 ? ScopeNode::fromStored(...$partsDe) : null;
    $nodePor = count($partsPor) === 2 ? ScopeNode::fromStored(...$partsPor) : null;
    if ($nodeDe !== null && $nodePor !== null) $cobertosAviso[] = [$rotuloDe($nodeDe), $rotuloDe($nodePor)];
}

// The grants this user gave that the viewer may take away (BAJAAPP-115).
$dadosPeloUsuario = fn(): array => array_values(array_filter(
    $rbac->grants->activeGrantedBy((int) $user->getUserId(), $rbac->clock->now()),
    fn($g) => GrantableNodes::covers($granter, $g) && $rbac->granting->mayRevoke((int) $granter->getUserId(), $g)
));

if (@$_REQUEST['act'] == 'revoke') {
    $grantId = (int) ($_POST['grant_id'] ?? 0);
    // Taking away a grant that let this user give roles: the page then
    // points at the roles they gave with it, which stay (see above).
    $davaPapeis = false;
    foreach ($rbac->authorizer->activeGrants((int) $user->getUserId()) as $g) {
        if ($g->id === $grantId) $davaPapeis = (bool) $rbac->roles->byId($g->roleId)?->has(Permission::ROLE_GRANT);
    }
    try {
        $rbac->granting->revoke((int) $granter->getUserId(), $grantId);
        $voltar = ['id' => $user->getUserId(), 'ok' => 'removido'];
        if ($davaPapeis) $voltar['davapapeis'] = 1;
        header('Location: admin_usuario.php?' . http_build_query($voltar)); exit();
    } catch (GrantRefused $refused) {
        $erroRemover = Papeis::recusa($refused);
    }
}

// "Remover selecionados" (BAJAAPP-116): the user's own grants ticked in the
// first table. Only those still active and that the viewer may take away
// are removed, all or nothing (RoleGranting::revokeMany). As with one
// "Remover", the page then points at the roles they gave, when one of the
// grants let them give roles.
if (@$_REQUEST['act'] == 'revoke_selected') {
    $marcados = array_map('intval', is_array($_POST['grant_ids'] ?? null) ? $_POST['grant_ids'] : []);
    $removiveis = [];
    $davaPapeis = false;
    foreach ($rbac->authorizer->activeGrants((int) $user->getUserId()) as $g) {
        if (in_array($g->id, $marcados, true) && $rbac->granting->mayRevoke((int) $granter->getUserId(), $g)) {
            $removiveis[] = $g->id;
            $davaPapeis = $davaPapeis || (bool) $rbac->roles->byId($g->roleId)?->has(Permission::ROLE_GRANT);
        }
    }
    if ($removiveis === []) {
        $erroRemover = 'Marque pelo menos um papel para remover.';
    } else {
        try {
            $rbac->granting->revokeMany((int) $granter->getUserId(), $removiveis);
            $voltar = ['id' => $user->getUserId(), 'ok' => 'removido', 'n' => count($removiveis)];
            if ($davaPapeis) $voltar['davapapeis'] = 1;
            header('Location: admin_usuario.php?' . http_build_query($voltar)); exit();
        } catch (GrantRefused $refused) {
            $erroRemover = 'Nenhum foi removido: ' . Papeis::recusa($refused);
        }
    }
}

// "Remover todos" / "Remover selecionados" in the second table: the grants
// this user gave that the page listed (their ids come back with the form,
// all of them or the ticked ones) and that the viewer may still take away.
// All or nothing (RoleGranting::revokeMany).
$erroRemoverDados = null;
if (@$_REQUEST['act'] == 'revoke_given') {
    $mostrados = array_map('intval', is_array($_POST['grant_ids'] ?? null) ? $_POST['grant_ids'] : []);
    $aindaRevogaveis = array_map(fn($g) => $g->id, $dadosPeloUsuario());
    $remover = array_values(array_intersect($mostrados, $aindaRevogaveis));
    try {
        $rbac->granting->revokeMany((int) $granter->getUserId(), $remover);
        header('Location: admin_usuario.php?' . http_build_query(['id' => $user->getUserId(), 'ok' => 'removidos', 'n' => count($remover)])); exit();
    } catch (GrantRefused $refused) {
        $erroRemoverDados = 'Nenhum foi removido: ' . Papeis::recusa($refused);
    }
}

// Only the grants on places the viewer covers (BAJAAPP-115).
$grants = array_values(array_filter(
    $rbac->authorizer->activeGrants((int) $user->getUserId()),
    fn($g) => GrantableNodes::covers($granter, $g)
));
$dados = $dadosPeloUsuario();
// After a change of name on the forum: ours stays, for the logs' sake (docs/rbac.md).
$nomeNoForum = UserAccounts::forRequest()->changedNames([$user])[$user->getUserId()] ?? null;
$nomes = [];
$nomeDe = function (?int $userId) use (&$nomes): string {
    if ($userId === null) return 'migração';
    return $nomes[$userId] ??= (string) (UserQuery::create()->findPk($userId)?->getUsername() ?? "#$userId");
};

// A team's queue codes ({EVT}_FILA_{n}_{team}), like the grants: only those
// of queues the viewer covers (BAJAAPP-115).
$codigosDeEquipe = array_values(array_filter(Fila::codigosDeEquipe($user), function ($codigo) use ($granter): bool {
    $partes = explode('_', (string) $codigo);
    return count($partes) === 4 && preg_match('/^\d+$/', $partes[2]) === 1
        && Authorization::can($granter, Permission::ROLE_GRANT, ScopeNode::fila($partes[0], (int) $partes[2]));
}));

// Where "continuar", "+ outro lugar" and the like send the form: this page, without act=grant.
$voltar = 'admin_usuario.php?id=' . $user->getUserId();

Template::printHeader("Papéis de Usuário", false, false);
// Phone first, as dashboard.php (BAJAAPP-106): the page fits 360 px. The
// lists of grants scroll sideways in their own box; the form's controls
// are as wide as the screen allows and big enough for a finger. Only this
// page's look changes here; the shared theme is left as it is.
//
// Nothing moves by itself (BAJAAPP-116): every level of the place picker,
// the end note and the summary line keep their room while they load; the
// provas list is a box of fixed height that scrolls.
?>
<style>
    /* theme.blue.css gives every judge page a body of at least 520 px. */
    body { min-width: 0; }
    .rolagem { max-width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }

    #dar [hidden] { display: none !important; }
    #dar td { text-align: left; }
    #dar td:first-child { width: 1%; white-space: nowrap; }
    #dar select, #dar input[type="date"] { max-width: 100%; min-height: 32px; font-size: 15px; }
    #dar button, #dar input[type="submit"] { min-height: 32px; }
    button.link { background: none; border: none; padding: 6px 0; min-height: 32px; color: #004785;
        text-decoration: underline; cursor: pointer; font: inherit; font-size: 13px; }

    /* Which part of "Onde" shows, by how deep the role goes (PlacePicker::depth). */
    #lugares .so-sem-papel, #lugares .so-plataforma { display: none; min-height: 32px; line-height: 32px; }
    #lugares[data-profundidade="nenhum"] .so-sem-papel { display: block; }
    #lugares[data-profundidade="plataforma"] .so-plataforma { display: block; font-weight: bold; }
    #lugares[data-profundidade="nenhum"] #linhas, #lugares[data-profundidade="nenhum"] .mais,
    #lugares[data-profundidade="plataforma"] #linhas, #lugares[data-profundidade="plataforma"] .mais { display: none; }

    .linha + .linha { border-top: 1px solid #cdcdcd; margin-top: 6px; padding-top: 6px; }
    .linha-aviso, .aviso { color: #a60; }
    /* Each level keeps the height of a select, shown as a select or as text. */
    .nivel { min-height: 32px; margin-bottom: 4px; }
    .nivel[hidden] { display: none; }
    .unico { display: inline-block; line-height: 32px; font-weight: bold; }
    /* One line, never two: what it says changes when an answer comes in. */
    .evento-pe { height: 32px; display: flex; align-items: center; gap: 8px; white-space: nowrap; overflow: hidden; }
    .itens-caixa { height: 14em; overflow-y: auto; -webkit-overflow-scrolling: touch; box-sizing: border-box;
        border: 1px solid #cdcdcd; background: white; padding: 2px 6px; }
    .itens-caixa label, #outros-marcados label { display: block; padding: 5px 0; }
    .itens-caixa .inteiro { border-bottom: 1px solid #cdcdcd; }
    .grupo-titulo { font-weight: bold; margin-top: 4px; }
    .remover { font-size: 12px; }

    /* The end note and the summary keep two lines each, filled or not. */
    .fim-nota { min-height: 2.8em; font-size: 13px; margin-top: 4px; }
    .fim-erro { color: red; font-weight: bold; }
    .resumo { min-height: 2.8em; font-weight: normal; font-size: 14px; padding: 4px; }
</style>
    <div style="max-width: 820px; margin: 0 auto;">
        <div class="rolagem">
        <table id="grants" class="tablesorter" style="margin-bottom: 0;">
            <thead>
            <tr style="height: 50px">
                <th colspan="6" style="vertical-align: middle;" class="sorter-false">
                    <span style="float:left"><a href="admin_usuarios.php" style="color: white; font-size: 12px;">&nbsp;Voltar</a></span>
                    <span style="font-size: 28px;"><?= $h($user->getUsername()) ?></span>
<?php if ($nomeNoForum !== null) { ?>
                    <div id="nome-no-forum" style="font-weight: normal;">no fórum: <?= $h($nomeNoForum) ?></div>
<?php } ?>
                </th>
            </tr>
            <tr>
                <th class="sorter-false"></th>
                <th>Papel</th>
                <th>Onde</th>
                <th>Até</th>
                <th>Dado por</th>
                <th class="sorter-false"></th>
            </tr>
            </thead>
            <tbody>
<?php if (!$user->isTied()) { ?>
            <tr><td colspan="6" id="sem-conta" class="aviso">Este usuário não está ligado a uma conta do fórum: nenhum papel dele vale, e não dá para dar outro.
                Quem cuida do servidor confere de quem é a conta e liga (scripts/vincular-contas.php).</td></tr>
<?php } ?>
<?php if ($erroRemover !== null) { ?>
            <tr><td colspan="6" id="erro" style="color: red; font-weight: bold;"><?= $h($erroRemover) ?></td></tr>
<?php } elseif ($aviso === 'removido') { ?>
            <tr><td colspan="6" id="ok" style="color: green; font-weight: bold;"><?= (int) ($_GET['n'] ?? 1) > 1 ? (int) $_GET['n'] . ' papéis removidos.' : 'Papel removido.' ?>
<?php if (!empty($_GET['davapapeis']) && $dados) { ?>
                <div id="aviso-dados" style="color: #a60;">Com esse papel, <?= $h($user->getUsername()) ?> podia dar papéis a outras pessoas, e
                os papéis que deu continuam valendo. Eles estão em <a href="#dados">"Papéis dados por <?= $h($user->getUsername()) ?>"</a>, abaixo:
                remova-os também, se for o caso.</div>
<?php } ?>
            </td></tr>
<?php } ?>
<?php if (!$grants) { ?>
            <tr><td colspan="6">Nenhum papel ativo.</td></tr>
<?php } ?>
<?php $algumRemovivel = false;
foreach ($grants as $g) {
        $role = $rbac->roles->byId($g->roleId);
        $node = $g->scope();
        $nomePapel = $role?->name ?? '?';
        // The pit log is named as its prova names it: "Registro de box", or
        // "... e abastecimento" when the prova logs the fueling station.
        if ($role?->code === ContagemRoles::PIT_LOGGER && $node !== null && $node->type->value === 'prova') {
            [$ev, $pv] = $node->eventAndLocalId();
            $provaDoPapel = ProvaQuery::create()->filterByEventoId($ev)->findOneByProvaId($pv);
            if ($provaDoPapel !== null) $nomePapel = ContagemAccess::pitLogLabel($provaDoPapel);
        }
?>
            <tr class="grant" data-grant="<?= (int) $g->id ?>">
                <td>
<?php if ($rbac->granting->mayRevoke((int) $granter->getUserId(), $g)) { $algumRemovivel = true; ?>
                    <input type="checkbox" name="grant_ids[]" value="<?= (int) $g->id ?>" form="remover-selecionados" aria-label="Selecionar para remover">
<?php } ?>
                </td>
                <td><?= $h($nomePapel) ?> <span style="font-size: 12px;">(<?= $h($role?->code ?? $g->roleId) ?>)</span></td>
                <td><?= $h($node === null ? $g->scopeType . ':' . $g->scopeId : GrantableNodes::describe($node)) ?></td>
                <td><?= $g->validUntil === null ? 'sem fim' : $h(GrantRepository::format($g->validUntil)) ?></td>
                <td><?= $h($nomeDe($g->grantedBy)) ?></td>
                <td>
<?php if ($rbac->granting->mayRevoke((int) $granter->getUserId(), $g)) { ?>
                    <form action="admin_usuario.php?id=<?= $h($user->getUserId()) ?>&amp;act=revoke" method="POST" style="margin: 0;"
                          onsubmit="return confirm('Remover este papel?');">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="grant_id" value="<?= (int) $g->id ?>">
                        <input type="submit" value="Remover" style="color: #b00;">
                    </form>
<?php } ?>
                </td>
            </tr>
<?php } ?>
            </tbody>
<?php if ($algumRemovivel) { ?>
            <tfoot>
            <tr>
                <th colspan="6" style="height: 30px;">
                    <?php // The ticked boxes above belong to this form (their form="remover-selecionados"):
                          // a form cannot hold the rows' own "Remover" forms. ?>
                    <form id="remover-selecionados" action="admin_usuario.php?id=<?= $h($user->getUserId()) ?>&amp;act=revoke_selected" method="POST" style="margin: 0;"
                          onsubmit="return confirm('Remover os papéis marcados?');">
                        <?= Csrf::field() ?>
                        <input type="submit" id="remover-selecionados-botao" value="Remover selecionados" style="color: #b00;">
                    </form>
                </th>
            </tr>
            </tfoot>
<?php } ?>
        </table>
        </div>

<?php if ($dados || $erroRemoverDados !== null || $aviso === 'removidos') { ?>
        <div class="rolagem">
        <table id="dados" class="tablesorter" style="margin-bottom: 0;">
            <thead>
            <tr>
                <th colspan="6" class="sorter-false">Papéis dados por <?= $h($user->getUsername()) ?> (que você pode remover)</th>
            </tr>
            <tr>
                <th class="sorter-false"></th>
                <th>Quem tem</th>
                <th>Papel</th>
                <th>Onde</th>
                <th>Até</th>
                <th class="sorter-false"></th>
            </tr>
            </thead>
            <tbody>
<?php if ($erroRemoverDados !== null) { ?>
            <tr><td colspan="6" id="erro-dados" style="color: red; font-weight: bold;"><?= $h($erroRemoverDados) ?></td></tr>
<?php } elseif ($aviso === 'removidos') { ?>
            <tr><td colspan="6" id="ok-dados" style="color: green; font-weight: bold;"><?= (int) ($_GET['n'] ?? 0) ?> papel(is) removido(s).</td></tr>
<?php } ?>
<?php foreach ($dados as $g) {
        $role = $rbac->roles->byId($g->roleId);
        $node = $g->scope(); ?>
            <tr class="dado" data-grant="<?= (int) $g->id ?>">
                <td><input type="checkbox" name="grant_ids[]" value="<?= (int) $g->id ?>" form="remover-dados-selecionados" aria-label="Selecionar para remover"></td>
                <td><a href="admin_usuario.php?id=<?= (int) $g->userId ?>"><?= $h($nomeDe($g->userId)) ?></a></td>
                <td><?= $h($role?->name ?? '?') ?> <span style="font-size: 12px;">(<?= $h($role?->code ?? $g->roleId) ?>)</span></td>
                <td><?= $h($node === null ? $g->scopeType . ':' . $g->scopeId : GrantableNodes::describe($node)) ?></td>
                <td><?= $g->validUntil === null ? 'sem fim' : $h(GrantRepository::format($g->validUntil)) ?></td>
                <td>
                    <form action="admin_usuario.php?id=<?= $h($user->getUserId()) ?>&amp;act=revoke" method="POST" style="margin: 0;"
                          onsubmit="return confirm('Remover este papel?');">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="grant_id" value="<?= (int) $g->id ?>">
                        <input type="submit" value="Remover" style="color: #b00;">
                    </form>
                </td>
            </tr>
<?php } ?>
            </tbody>
<?php if ($dados) { ?>
            <tfoot>
            <tr>
                <th colspan="6" style="height: 30px;">
                    <form id="remover-dados-selecionados" action="admin_usuario.php?id=<?= $h($user->getUserId()) ?>&amp;act=revoke_given" method="POST" style="margin: 0; display: inline;"
                          onsubmit="return confirm('Remover os papéis marcados?');">
                        <?= Csrf::field() ?>
                        <input type="submit" id="remover-dados-selecionados-botao" value="Remover selecionados" style="color: #b00;">
                    </form>
                    &emsp;
                    <form action="admin_usuario.php?id=<?= $h($user->getUserId()) ?>&amp;act=revoke_given" method="POST" style="margin: 0; display: inline;"
                          onsubmit="return confirm('Remover todos os <?= count($dados) ?> papéis desta lista?');">
                        <?= Csrf::field() ?>
<?php foreach ($dados as $g) { ?>
                        <input type="hidden" name="grant_ids[]" value="<?= (int) $g->id ?>">
<?php } ?>
                        <input type="submit" id="remover-todos" value="Remover todos (<?= count($dados) ?>)" style="color: #b00;">
                    </form>
                </th>
            </tr>
            </tfoot>
<?php } ?>
        </table>
        </div>
<?php } ?>

        <?php // Laid out as the other admin forms (evento.php): a label cell and a control cell per field.
              // The action gives the role; "continuar", "+ outro lugar" and the like send the form
              // to $voltar instead, which only shows it again with the next step (no act: nothing given). ?>
        <form action="admin_usuario.php?id=<?= $h($user->getUserId()) ?>&amp;act=grant" method="POST" id="form-dar"
              data-lugares="admin_usuario.php?lugares=1">
            <?= Csrf::field() ?>
            <input type="hidden" name="papel_visto" value="<?= $h($montado['papel']?->code ?? '') ?>" />
            <table id="dar" class="tablesorter" style="margin-top: 0;">
                <thead>
                <tr>
                    <th colspan="2" class="sorter-false">Dar um papel</th>
                </tr>
                </thead>
                <tbody>
<?php if ($erroDar !== null) { ?>
                <tr>
                    <td colspan="2" id="erro" style="color: red; font-weight: bold;">Papel não dado: <?= $h($erroDar) ?>
<?php if ($recusados) { ?>
                        <ul id="recusados">
<?php foreach ($recusados as [$rotulo, $motivo]) { ?>
                            <li><?= $h($rotulo) ?>: <?= $h($motivo) ?></li>
<?php } ?>
                        </ul>
<?php } ?>
                    </td>
                </tr>
<?php } elseif ($aviso === 'dado') { ?>
                <tr>
                    <td colspan="2" id="ok" style="color: green; font-weight: bold;"><?= $dadosEm > 1 ? 'Papel dado em ' . $dadosEm . ' lugares.' : 'Papel dado.' ?>
<?php if ($cobertosAviso) { ?>
                        Não foi dado à parte em, porque o lugar marcado acima deles já os inclui:
                        <ul id="cobertos">
<?php foreach ($cobertosAviso as [$de, $por]) { ?>
                            <li><?= $h($de) ?> (incluído em <?= $h($por) ?>)</li>
<?php } ?>
                        </ul>
<?php } ?>
                    </td>
                </tr>
<?php } ?>
                <tr>
                    <td>Papel</td>
                    <td><select name="role" id="role" required>
                        <option value="">— escolher —</option>
<?php foreach ($papeis as $r) { ?>
                        <option value="<?= $h($r->code) ?>" data-profundidade="<?= $h(PlacePicker::depth($r)) ?>"<?= $r->code === $estado->roleCode ? ' selected' : '' ?>><?= $h($r->name) ?> (<?= $h(implode(', ', $r->allowedScopeTypeCodes())) ?>)</option>
<?php } ?>
                    </select>
                    <button type="submit" class="continuar" formaction="<?= $h($voltar) ?>" formnovalidate>continuar</button></td>
                </tr>
                <tr>
                    <td>Onde</td>
                    <td id="lugares" data-profundidade="<?= $h($montado['profundidade']) ?>">
                        <?php // Which of these shows depends on the role (data-profundidade, see the style above). ?>
                        <div class="so-sem-papel">Escolha o papel primeiro.</div>
                        <div class="so-plataforma">Plataforma (tudo)</div>
                        <div id="linhas">
<?php $removivel = count($montado['linhas']) > 1;
      foreach ($montado['linhas'] as $numero => $view) echo LugaresHtml::linha((string) $numero, $view, $voltar, $removivel), "\n"; ?>
                        </div>
<?php // Ticked places no row shows (a form from before BAJAAPP-116, or one sent back after a refusal
      // whose rows changed): kept ticked, so sending again sends them again.
      $mostrados = [];
      foreach ($montado['linhas'] as $view) {
          foreach ([$view['itens']['inteiro'], ...$view['itens']['provas'], ...$view['itens']['filas']] as $item) {
              if ($item !== null) $mostrados[$item['valor']] = true;
          }
      }
      $orfaos = array_values(array_filter($estado->nodes, fn($valor) => !isset($mostrados[$valor])));
      if ($orfaos) { ?>
                        <div id="outros-marcados">Também marcados:
<?php     foreach ($orfaos as $valor) {
              $parts = explode(':', $valor, 2);
              $node = count($parts) === 2 ? ScopeNode::fromStored($parts[0], $parts[1]) : null; ?>
                            <label><input type="checkbox" name="nodes[]" value="<?= $h($valor) ?>" checked /> <?= $h($node === null ? $valor : $rotuloDe($node)) ?></label>
<?php     } ?>
                        </div>
<?php } ?>
                        <div class="mais"><button type="submit" class="link" name="mais_linha" value="1" formaction="<?= $h($voltar) ?>" formnovalidate>+ outro lugar</button></div>
                        <template id="linha-modelo"><?= LugaresHtml::linha('__N__', $picker->rowView($montado['papel'], PickerState::emptyRow(), $estado), $voltar, true) ?></template>
                    </td>
                </tr>
                <tr>
                    <td>Até (opcional)</td>
                    <td><input type="date" name="valid_until" id="valid_until" value="<?= $h($estado->validUntil) ?>" />
                        <div id="fim-nota" class="fim-nota<?= $montado['fim']['erro'] ? ' fim-erro' : '' ?>"><?= $h($montado['fim']['texto']) ?></div></td>
                </tr>
                </tbody>
                <tfoot>
                <tr>
                    <th style="height: 30px;" colspan="2">
                        <div id="resumo" class="resumo"><?= $h($montado['resumo']) ?></div>
                        <input type="submit" value="Dar papel" />
                    </th>
                </tr>
                </tfoot>
            </table>
        </form>

<?php if ($codigosDeEquipe) { ?>
        <table class="tablesorter">
            <thead><tr><th>Acesso de equipe às filas (não é um papel)</th></tr></thead>
            <tbody>
            <tr><td style="text-align: left;">
<?php foreach ($codigosDeEquipe as $c) echo '<div>' . $h($c) . '</div>'; ?>
                <div style="font-size: 12px;">Gerenciado em <a href="admin_fila_acesso.php">Acesso em massa às filas</a>.</div>
            </td></tr>
            </tbody>
        </table>
<?php } ?>
    </div>

<?php // The step-by-step picker without reloading (BAJAAPP-116). Without it the form works the same, a step per "continuar". ?>
<script src="js/papel-lugares.js?v=<?= (int) @filemtime(__DIR__ . '/../default/js/papel-lugares.js') ?>"></script>

<?php
Template::printFooter();
