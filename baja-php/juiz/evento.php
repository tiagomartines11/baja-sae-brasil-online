<?php
namespace Baja\Juiz;

use Baja\Auth\Csrf;
use Baja\Equipes\TopProgram;
use Baja\Evento\EventCode;
use Baja\Evento\EventDeletion;
use Baja\Evento\EventEnding;
use Baja\Evento\NotATestEvent;
use Baja\Evento\TestMark;
use Baja\Model\EventoQuery;
use Baja\Model\Evento;
use Baja\Model\ProgramaQuery;
use Baja\Pessoa\Recusado;
use Baja\Programa\ProgramaResolver;
use Baja\Programa\SitePrograma;
use Baja\Rbac\Authorization;
use Baja\Rbac\NodeLifecycle;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ReparentEffect;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Juiz\DatasEvento;
use Baja\ResultsArchive\Queue;
use Baja\Session;
use Baja\Site\Html;
use Baja\Site\MenuLink;
use DateTimeZone;

if (!isset($_REQUEST['id']) && !isset($_REQUEST['novo'])) { header("Location: admin_eventos.php"); exit; }

$_page = @$_REQUEST['id'];

// Editing an event: evento.manage on it. Creating one: evento.manage on its
// program, checked on save below; the empty form only asks that the user
// manage events somewhere.
if (isset($_REQUEST['id'])) {
    Authorization::require(Permission::EVENTO_MANAGE, ScopeNode::evento((string) $_REQUEST['id']));
} elseif (!Authorization::canAnywhere(Session::getCurrentUser(), Permission::EVENTO_MANAGE)) {
    die(Authorization::REFUSAL);
}

// Every act saves or deletes: refused without the form's token, before anything else.
if (isset($_REQUEST['act'])) Csrf::enforce();

    $currentEventId = EventoQuery::getCurrentEvent()->getEventoId();

$novo = false;

// Set when the submitted menu is not valid JSON: nothing is saved and the
// form is shown again with the text as typed and this message.
$erroJson = null;
// The menu's links that lead to no web page: nothing is saved either.
$erroLinks = [];
/** Why a delete was refused, shown on top of the form (BAJAAPP-119). */
$erroExclusao = null;

// Set when the event can't change program because of its cars' permanent teams.
$erroEquipes = null;

// Every event belongs to a program (BAJAAPP-11), chosen on this form and
// never worked out from the event code. A save without a known, active
// program saves nothing and shows the form again with this set.
$erroPrograma = false;
$programaEscolhido = isset($_POST['programa_id']) && is_string($_POST['programa_id'])
    ? ProgramaQuery::create()->findPk($_POST['programa_id'])
    : null;

// Putting an event in a program (a new one, or moving one) needs
// evento.manage on that program: creating events is what it means there.
$podeUsarPrograma = fn($programa, $atual = null) => $programa !== null
    && ($programa->getProgramaId() === $atual
        || Authorization::currentUserCan(Permission::EVENTO_MANAGE, ScopeNode::programa((string) $programa->getProgramaId())));

// Who is doing it, for the audit rows (Baja\Rbac\NodeLifecycle, BAJAAPP-115).
$autorId = (int) Session::getCurrentUser()->getUserId();

// A program's default event ("Evento padrão site?", em_andamento) is the one
// its site shows at every address without an event in it. There is one per
// program at the top of the tree (the regional events count as Baja's), and
// it changes what the whole site opens with. So it needs authority on the
// platform itself, not on one event or program:
// programa.manage on the platform, the permission that already decides
// how programs sit (evento.manage cannot be held on the platform node; it
// applies to programs and events). Anyone else's tick is ignored, and the
// form says why (BAJAAPP-115).
$podeMudarPadrao = Authorization::currentUserCan(Permission::PROGRAMA_MANAGE, ScopeNode::platform());
$pediuPadrao = isset($_POST['em_andamento']) && $_POST['em_andamento'] == '1';

// Set when a save moves the event to another program and the person has
// not confirmed yet (BAJAAPP-115): what the move does, one line per place
// that gains or loses access to the event. Nothing is saved until the form
// comes back with confirmar_programa naming the same program.
$confirmarMudanca = null;

// Set when the code typed for a new event is not one (EventCode): no address
// would open that event. Nothing is saved.
$erroCodigo = false;

// Set when an event that ended was not saved, or one could not be ended
// (BAJAAPP-160): the reason. Nothing is saved.
$erroFim = null;

// "Evento de teste": chosen here for a new event, and never changed after.
$pediuTeste = ($_POST['teste'] ?? null) === '1';

// The event's first and last day (BAJAAPP-12). Optional, but a date that is
// not a real day, or a last day before the first, saves nothing and shows
// the form again with this message.
$datas = DatasEvento::doFormulario($_POST['data_inicio'] ?? null, $_POST['data_fim'] ?? null);
$erroDatas = null;

if (isset($_REQUEST['novo']) && $_REQUEST['novo']=='true') {
    $novo = true;

    if (@$_REQUEST['act'] == 'Salvar') {
        if (!isset($_POST['evento_id']) || $_POST['evento_id'] == '') {
            header("Location: evento.php?novo=true"); exit;
        } else {
            $evento = EventoQuery::create()->findOneByEventoId($_POST['evento_id']);
            if ($evento) { header("Location: evento.php?id=".$_POST['evento_id']); exit; }

            $evento = new Evento();
            
            $evento->setEventoId($_POST['evento_id']);
            $evento->setTeste($pediuTeste);
            $evento->setTitulo($_POST['titulo']);
            $evento->setNome($_POST['nome']);
            $evento->setTipo($_POST['programa']);
            $evento->setAno($_POST['ano']);
            $evento->setCargaHoraria($_POST['carga_horaria'] ?: null);

            if (isset($_POST['ativo']) && $_POST['ativo']=='1') {
                $evento->setAtivo(true);
            } else {
                $evento->setAtivo(false);
            }

            if (isset($_POST['finalizado']) && $_POST['finalizado']=='1') {
                $evento->setFinalizado(true);
            } else {
                $evento->setFinalizado(false);
            }

            if (isset($_POST['spoilers']) && $_POST['spoilers']=='1') {
                $evento->setSpoilers(true);
            } else {
                $evento->setSpoilers(false);
            }

            if (isset($_POST['certificado']) && $_POST['certificado']=='1') {
                $evento->setTemCertificado(true);
            } else {
                $evento->setTemCertificado(false);
            }

            $evento->setData($_POST['data']);
            $evento->setLocal($_POST['local']);

            $evento->setPresidente($_POST['presidente']);
            $evento->setMandatoPresidente($_POST['mandato']);

            $menu = ConfigJson::decodificar($_POST['menu'] ?? '');
            if (!EventCode::isValid((string) $_POST['evento_id'])) {
                $erroCodigo = true;
            } elseif (!$menu->valido()) {
                $erroJson = $menu->erro;
            } elseif (($erroLinks = MenuLink::notAllowedIn($menu->valor)) !== []) {
                // Said on the form, nothing is saved.
            } elseif ($programaEscolhido === null || !$programaEscolhido->getAtivo()) {
                $erroPrograma = true;
            } elseif (!$podeUsarPrograma($programaEscolhido)) {
                die(Authorization::REFUSAL);
            } elseif (!$datas->valido()) {
                $erroDatas = $datas->erro;
            } else {
                $evento->setMenu($menu->valor);
                $evento->setProgramaId($programaEscolhido->getProgramaId());
                $evento->setDataInicio($datas->inicio);
                $evento->setDataFim($datas->fim);

                $evento->setEmAndamento(false);

                // A new event created already finalizado asks for an
                // archive like any other (BAJAAPP-67). The event is saved
                // even when the archive queue cannot be written; then the
                // event's own page opens, to show why.
                // Saved with its 'evento.create' audit row, in one transaction.
                $arquivoOk = NodeLifecycle::forRequest()->createEvento($autorId, (string) $evento->getEventoId(), (string) $programaEscolhido->getProgramaId(),
                    fn() => Queue::saveEvento($evento, false, Session::getCurrentUser()->getUsername()));
                if (!$arquivoOk) {
                    header("Location: evento.php?id=" . urlencode($evento->getEventoId()) . "&arquivo=falhou"); exit;
                }

                header("Location: admin_eventos.php"); exit;
            }
        }
    }

} else {

    $evento = EventoQuery::create()->findOneByEventoId($_REQUEST['id']);
    if (!$evento) { header("Location: admin_eventos.php"); exit; }

    // As stored, before the form changes it: marking finalizado is what
    // asks for the event's results to be archived (BAJAAPP-67).
    $eraFinalizado = (bool)$evento->getFinalizado();
    // The same for the default event: the form shows what is stored.
    $eraPadrao = (bool)$evento->getEmAndamento();
    // The mark is the program's, not the event's: a default event that moves
    // to another program leaves it behind, or the new one would have two.
    // Between Baja and its regions nothing changes: they share one.
    $programas = ProgramaResolver::forApp()->tree();
    $deixaDeSerPadrao = static fn($novoPrograma): bool => $eraPadrao
        && !($pediuPadrao && $podeMudarPadrao)
        && $programas->topOf((string) $novoPrograma->getProgramaId()) !== $programas->topOf((string) $evento->getProgramaId());

    // The form was opened before the event ended, or was opened again, by
    // somebody else: it does not have the fields it should, or has too many.
    $mudouNoMeio = isset($_POST['era_finalizado']) && ($_POST['era_finalizado'] === '1') !== $eraFinalizado;

    if (@$_REQUEST['act'] == 'Atualizar' && $mudouNoMeio) {
        $erroFim = $eraFinalizado
            ? 'O evento foi finalizado enquanto esta página estava aberta. Confira e salve de novo.'
            : 'O evento foi reaberto enquanto esta página estava aberta. Confira e salve de novo.';
    } elseif (@$_REQUEST['act'] == 'Atualizar' && $eraFinalizado) {
        // It ended: only what Baja\Model\Evento leaves open is read from the
        // form. The rest is not even set, or it would count as changed.
        $reabrir = ($_POST['finalizado'] ?? null) !== '1';
        $motivo = is_string($_POST['motivo_reabrir'] ?? null) ? trim($_POST['motivo_reabrir']) : '';
        $evento->setAtivo(($_POST['ativo'] ?? null) === '1');
        $evento->setTemCertificado(($_POST['certificado'] ?? null) === '1');
        // A page opened before this field stayed open does not send it.
        $evento->setPresidente($_POST['presidente'] ?? $evento->getPresidente());
        $evento->setMandatoPresidente($_POST['mandato'] ?? null);
        $evento->setCargaHoraria(($_POST['carga_horaria'] ?? null) ?: null);
        if ($pediuPadrao && $podeMudarPadrao && !$evento->isTeste()) {
            $evento->setEmAndamento(true);
        }
        $evento->setFinalizado(!$reabrir);
        if ($reabrir && $motivo === '') {
            $erroFim = 'Para reabrir o evento, escreva por quê.';
        } elseif (mb_strlen($motivo) > EventEnding::LONGEST_REASON) {
            $erroFim = 'O motivo para reabrir pode ter até ' . EventEnding::LONGEST_REASON . ' letras.';
        } else {
            $autor = (string) Session::getCurrentUser()->getUsername();
            $salvar = fn() => Queue::saveEvento($evento, true, $autor);
            $arquivoOk = $reabrir ? EventEnding::reopen((string) $evento->getEventoId(), $autor, $motivo, $salvar) : $salvar();
            if ($evento->getEmAndamento() && !$eraPadrao) {
                SitePrograma::desmarcarOutros((string) $evento->getEventoId());
            }
            $recusouPadrao = $pediuPadrao && !$evento->getEmAndamento();
            header("Location: evento.php?id=".$_page . ($arquivoOk ? '' : '&arquivo=falhou') . ($recusouPadrao ? '&padrao=recusado' : '')); exit;
        }
    } elseif (@$_REQUEST['act'] == 'Atualizar') {
        $evento->setTitulo($_POST['titulo']);
        $evento->setNome($_POST['nome']);
        $evento->setTipo($_POST['programa']);
        $evento->setAno($_POST['ano']);
        $evento->setCargaHoraria($_POST['carga_horaria'] ?: null);

        if (isset($_POST['ativo']) && $_POST['ativo']=='1') {
            $evento->setAtivo(true);
        } else {
            $evento->setAtivo(false);
        }

        // Only with authority on the platform (see $podeMudarPadrao above).
        if (!$evento->getEmAndamento() && $podeMudarPadrao && !$evento->isTeste()) {
            $evento->setEmAndamento($pediuPadrao);
        }

        if (isset($_POST['finalizado']) && $_POST['finalizado']=='1') {
            $evento->setFinalizado(true);
        } else {
            $evento->setFinalizado(false);
        }

        if (isset($_POST['spoilers']) && $_POST['spoilers']=='1') {
            $evento->setSpoilers(true);
        } else {
            $evento->setSpoilers(false);
        }

        if (isset($_POST['certificado']) && $_POST['certificado']=='1') {
            $evento->setTemCertificado(true);
        } else {
            $evento->setTemCertificado(false);
        }

        $evento->setData($_POST['data']);
        $evento->setLocal($_POST['local']);

        $evento->setPresidente($_POST['presidente']);
        $evento->setMandatoPresidente($_POST['mandato']);

        // On an invalid menu nothing is saved. The fields above stay set on the
        // unsaved $evento, so the form below shows what was typed in them too.
        $menu = ConfigJson::decodificar($_POST['menu'] ?? '');
        if (!$menu->valido()) {
            $erroJson = $menu->erro;
        } elseif (($erroLinks = MenuLink::notAllowedIn($menu->valor)) !== []) {
            // Said on the form, nothing is saved.
        } elseif ($programaEscolhido === null
            || (!$programaEscolhido->getAtivo() && $programaEscolhido->getProgramaId() !== $evento->getProgramaId())) {
            // An inactive program is only accepted when it is the one the
            // event already has, as the select below offers.
            $erroPrograma = true;
        } elseif (!$podeUsarPrograma($programaEscolhido, $evento->getProgramaId())) {
            die(Authorization::REFUSAL);
        } elseif ($programaEscolhido->getProgramaId() !== $evento->getProgramaId()
            && !Authorization::currentUserCan(Permission::EVENTO_MANAGE, ScopeNode::programa((string) $evento->getProgramaId()))) {
            // Moving the event out of its program also needs evento.manage
            // on the program it leaves (or above it): otherwise a manager of
            // the event alone could take it out of reach of the program's
            // own managers (BAJAAPP-115).
            die(Authorization::REFUSAL);
        } elseif (($erroEquipes = TopProgram::problemOfMovingEvent((string) $evento->getEventoId(), (string) $programaEscolhido->getProgramaId())) !== null) {
            // Its cars are linked to permanent teams of the program it would
            // leave (BAJAAPP-13): said on the form, nothing is saved.
        } elseif (!$datas->valido()) {
            $erroDatas = $datas->erro;
        } elseif ($programaEscolhido->getProgramaId() !== $evento->getProgramaId()
            && ($_POST['confirmar_programa'] ?? null) !== $programaEscolhido->getProgramaId()) {
            // A move changes who may act in the event: say what it does, and
            // save only once confirmed (as admin_programas.php does).
            $confirmarMudanca = MudancaDeLugar::linhas(
                ReparentEffect::ofProgramChange(Authorization::services(), (string) $evento->getProgramaId(), (string) $programaEscolhido->getProgramaId()),
                'o evento ' . $evento->getEventoId()
            );
            if ($deixaDeSerPadrao($programaEscolhido)) {
                $confirmarMudanca[] = 'O evento ' . $evento->getEventoId() . ' deixa de ser o evento padrão do site: cada programa tem o seu.';
            }
        } else {
            $programaAntes = (string) $evento->getProgramaId();
            if ($deixaDeSerPadrao($programaEscolhido)) {
                $evento->setEmAndamento(false);
            }
            $evento->setMenu($menu->valor);
            $evento->setProgramaId($programaEscolhido->getProgramaId());
            $evento->setDataInicio($datas->inicio);
            $evento->setDataFim($datas->fim);

            // Saves, then records or cancels the archive request a
            // finalizado change asks for. The event is saved even when that
            // second step fails; the page then says so (below).
            $salvar = fn() => Queue::saveEvento($evento, $eraFinalizado, Session::getCurrentUser()->getUsername());
            $salvarTudo = fn() => $programaAntes === (string) $evento->getProgramaId()
                ? $salvar()
                // A move: saved with its 'evento.move' audit row, in one transaction.
                : NodeLifecycle::forRequest()->moveEvento($autorId, (string) $evento->getEventoId(), $programaAntes, (string) $evento->getProgramaId(), $salvar);
            try {
                $arquivoOk = $evento->getFinalizado() ? EventEnding::end((string) $evento->getEventoId(), $salvarTudo) : $salvarTudo();
            } catch (\Throwable $e) {
                $erroFim = EventEnding::refusal($e) ?? throw $e;
            }

            if ($erroFim === null) {
                if ($evento->getEmAndamento() && $pediuPadrao && $podeMudarPadrao) {
                    SitePrograma::desmarcarOutros((string) $evento->getEventoId());
                }

                // A tick on "Evento padrão site?" that was ignored is said on the page.
                $recusouPadrao = $pediuPadrao && !$evento->getEmAndamento();
                header("Location: evento.php?id=".$_page . ($arquivoOk ? '' : '&arquivo=falhou') . ($recusouPadrao ? '&padrao=recusado' : '')); exit;
            }
        }
    }

    if (@$_REQUEST['act'] == 'Deletar Evento') {
        // A test event only. Deleted with every grant on it and below revoked, and its audit
        // rows, in one transaction (BAJAAPP-115).
        try {
            EventDeletion::ofTest($evento, $autorId);
            header("Location: admin_eventos.php"); exit;
        } catch (Recusado|NotATestEvent $e) {
            // The volunteers use it (BAJAAPP-119), or it is a real event
            // (BAJAAPP-160): the page opens again and says why.
            $erroExclusao = $e->getMessage();
        }
    }
}

// Fields of an event that ended: shown, not sent.
$travado = !$novo && $eraFinalizado ? 'disabled' : '';

Template::printHeader("Detalhes do Evento", false, false);
// The event of the form, which may not be the one of the address.
if (!$novo && $evento->getEventoId() !== $currentEventId) echo TestMark::band($evento);


?>
<div style="max-width: 1000px; margin: 0 auto; height:100vh;">
<?php if ($novo) { ?>
    <form action="evento.php?novo=true" method="POST">
        <?= Csrf::field() ?>
<?php } else { ?>
    <form action="evento.php?id=<?= Html::e(rawurlencode($evento->getEventoId())) ?>" method="POST">
        <?= Csrf::field() ?>
        <input type="hidden" name="era_finalizado" value="<?= $eraFinalizado ? '1' : '0' ?>" />
<?php } ?>    
        <table id="myTable" class="tablesorter" style="margin-bottom: 0;">
            <thead>
                <tr style="height: 50px">
                    <th colspan="2" style="vertical-align: middle;" class="sorter-false">
                        <span style="float:left"><a href="admin_eventos.php" style="color: white; font-size: 12px;">&nbsp;Voltar</a></span>
                        <span style="font-size: 28px;"><?= $novo?'Novo Evento':Html::e($evento->getNome()); ?></span> <br />
                    </th>
                </tr>
            </thead>
            <tbody>
                <?php if ($erroExclusao !== null) { ?>
                <tr>
                    <td colspan="2" id="exclusao-recusada" style="color: red; font-weight: bold;"><?= Html::e($erroExclusao) ?></td>
                </tr>
                <?php } ?>
                <?php if (@$_GET['arquivo'] === 'falhou') { ?>
                <tr>
                    <td colspan="2" style="color: #a60; font-weight: bold;">Evento salvo, mas o arquivamento dos resultados não foi registrado (erro no servidor, já anotado no log). Avise a equipe técnica. Depois que for corrigido, desmarque e marque "Finalizado?" de novo para pedir o arquivamento.</td>
                </tr>
                <?php } ?>
                <?php if ($erroFim !== null) { ?>
                <tr>
                    <td colspan="2" id="fim-recusado" style="color: red; font-weight: bold;">Nada foi salvo. <?= Html::e($erroFim) ?></td>
                </tr>
                <?php } ?>
                <?php if (!$novo && $eraFinalizado) { ?>
                <tr>
                    <td colspan="2" id="evento-terminado">Este evento terminou: notas, equipes, configurações e os campos apagados abaixo não mudam mais. Para mudar, desmarque "Finalizado?" e diga por quê.</td>
                </tr>
                <?php } ?>
                <?php if ($erroCodigo) { ?>
                <tr>
                    <td colspan="2" id="codigo-invalido" style="color: red; font-weight: bold;">Evento não salvo: o ID precisa ter os dois dígitos do ano e mais duas letras maiúsculas ou dígitos (ex: 26BR).</td>
                </tr>
                <?php } ?>
                <?php if ($erroJson !== null) { ?>
                <tr>
                    <td colspan="2" style="color: red; font-weight: bold;">Evento não salvo: o JSON do menu é inválido (<?= htmlspecialchars($erroJson) ?>). Corrija o texto do menu e salve de novo.</td>
                </tr>
                <?php } ?>
                <?php if ($erroLinks !== []) { ?>
                <tr>
                    <td colspan="2" id="links-invalidos" style="color: red; font-weight: bold;">Evento não salvo: no menu, um link deve começar com https:// ou http://, ou ser um endereço do próprio site (ex: mapa.php). Corrija: <?= Html::e(implode(', ', $erroLinks)) ?>.</td>
                </tr>
                <?php } ?>
                <?php if ($erroPrograma) { ?>
                <tr>
                    <td colspan="2" style="color: red; font-weight: bold;">Evento não salvo: escolha o programa do evento e salve de novo.</td>
                </tr>
                <?php } ?>
                <?php if ($erroEquipes !== null) { ?>
                <tr>
                    <td colspan="2" id="equipes-ligadas" style="color: red; font-weight: bold;">Evento não salvo: <?= Html::e($erroEquipes) ?>.</td>
                </tr>
                <?php } ?>
                <?php if ($erroDatas !== null) { ?>
                <tr>
                    <td colspan="2" style="color: red; font-weight: bold;">Evento não salvo: <?= Html::e($erroDatas) ?>. Corrija as datas e salve de novo.</td>
                </tr>
                <?php } ?>
                <?php if ($confirmarMudanca !== null) { ?>
                <tr>
                    <td colspan="2" id="confirmar-programa" style="color: #a60; font-weight: bold; text-align: left;">
                        Evento ainda não salvo. Mudar o evento de programa muda quem tem acesso a ele:
                        <ul>
                        <?php foreach ($confirmarMudanca as $linha) { ?>
                            <li><?= Html::e($linha) ?></li>
                        <?php } ?>
                        </ul>
                        Confira e clique em "Atualizar" de novo para confirmar.
                        <input type="hidden" name="confirmar_programa" value="<?= Html::e($programaEscolhido->getProgramaId()) ?>" />
                    </td>
                </tr>
                <?php } ?>
                <?php if (@$_GET['padrao'] === 'recusado') { ?>
                <tr>
                    <td colspan="2" id="padrao-recusado" style="color: #a60; font-weight: bold;">Evento salvo, mas não como evento padrão do site: <?= !$novo && $evento->isTeste() ? 'um evento de teste não pode ser o padrão' : 'só quem administra a plataforma pode mudar o evento padrão de um programa' ?>.</td>
                </tr>
                <?php } ?>
                <tr>
                    <td>ID Evento</td>
                    <td><input style="width:700px;" type="text" name="evento_id" <?= $novo?'':'disabled' ?> value="<?= $novo?'':Html::field($evento->getEventoId()) ?>"/></td>
                </tr>
                <tr>
                    <td>Título</td>
                    <td><input style="width:700px;" type="text" name="titulo" <?= $travado ?> value="<?= $novo?'':Html::field($evento->getTitulo()) ?>" /></td>
                </tr>
                <tr>
                    <td>Nome</td>
                    <td><input style="width:700px;" type="text" name="nome" <?= $travado ?> value="<?= $novo?'':Html::field($evento->getNome()) ?>" /></td>
                </tr>
                <tr>
                    <td>Programa</td>
                    <td><select name="programa_id" required <?= $travado ?>>
                        <?php
                        // Active programs, plus this event's own if it was made inactive
                        // since: an old event keeps its program.
                        $programaAtual = $novo ? null : $evento->getProgramaId();
                        // While a move waits for its confirmation, the program chosen stays chosen.
                        $programaMarcado = $confirmarMudanca !== null ? $programaEscolhido->getProgramaId() : $programaAtual;
                        if ($novo) { ?>
                        <option value="">(escolha)</option>
                        <?php }
                        foreach (ProgramaQuery::create()->orderByOrdem()->find() as $programa) {
                            if (!$programa->getAtivo() && $programa->getProgramaId() !== $programaAtual) continue; ?>
                        <option value="<?= Html::e($programa->getProgramaId()) ?>" <?= $programa->getProgramaId() === $programaMarcado ? 'selected' : '' ?>><?= Html::e($programa->getNome()) ?></option>
                        <?php } ?>
                    </select></td>
                </tr>
                <tr>
                    <td>Tipo</td>
                    <td><input style="width:700px;" type="text" name="programa" <?= $travado ?> value="<?= $novo?'':Html::field($evento->getTipo()) ?>" /></td>
                </tr>
                <tr>
                    <td>Ano</td>
                    <td><input style="width:700px;" type="number" name="ano" <?= $travado ?> value="<?= $novo?'':Html::field($evento->getAno()) ?>" /></td>
                </tr>
                <tr>
                    <td>Menu<br /><a href="ajuda_menu.php" target="_blank" style="font-size: 12px;">❓ Ajuda</a></td>
                    <td><textarea style="width:700px;min-height:600px;" name="menu" id="menu" <?= $travado ?> <?= $novo?'':'oninput="resetStyles();"' ?>><?php
                        if ($erroJson !== null || $erroLinks !== [] || $confirmarMudanca !== null) {
                            // Give back exactly what was typed, so the fix (or the
                            // confirmation of a move) is one click away
                            echo htmlspecialchars($_POST['menu'] ?? '');
                        } else {
                            $menu = $novo ? null : $evento->getMenu();
                            echo $menu === null ? '' : Html::field(json_encode($menu, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                        }
                    ?></textarea></td>
                </tr>
                <tr>
                    <td>Ativo?</td>
                    <td><input type="checkbox" name="ativo" value="1" <?= $novo?'':($evento->isAtivo()?'checked':'') ?> /></td>
                </tr>
                <tr>
                    <td>Evento de teste?</td>
                    <?php if ($novo) { ?>
                    <td><input type="checkbox" name="teste" value="1" <?= $pediuTeste ? 'checked' : '' ?> />
                        <span style="font-size: 12px; margin-left: 8px;">Para experimentar. Não aparece para o público, não envia notificações e pode ser apagado depois. Não dá para mudar depois de criar.</span></td>
                    <?php } else { ?>
                    <td><input type="checkbox" id="evento-de-teste" disabled <?= $evento->isTeste() ? 'checked' : '' ?> />
                        <span style="font-size: 12px; margin-left: 8px;">Só dá para escolher ao criar o evento.</span></td>
                    <?php } ?>
                </tr>
                <tr>
                    <td>Evento padrão site?</td>
                    <td><input type="checkbox" name="em_andamento" value="1" <?= $novo?'disabled':($eraPadrao?'checked disabled':($podeMudarPadrao && !$evento->isTeste()?(($confirmarMudanca !== null || $erroFim !== null) && $pediuPadrao ? 'checked' : ''):'disabled')) ?> />
                        <?php if (!$novo && $evento->isTeste()) { ?>
                        <span style="font-size: 12px; margin-left: 8px;">Um evento de teste não pode ser o padrão.</span>
                        <?php } elseif (!$novo && !$eraPadrao && !$podeMudarPadrao) { ?>
                        <span style="font-size: 12px; margin-left: 8px;">Só quem administra a plataforma pode mudar o evento padrão do site: é o que o site do programa abre quando o endereço não diz o evento.</span>
                        <?php } ?></td>
                </tr>
                <tr>
                    <td>Finalizado?</td>
                    <td><input type="checkbox" name="finalizado" value="1" <?= $novo?'':($evento->getFinalizado()?'checked':'') ?> />
                        <?php
                        // Where the archive of the published results stands (BAJAAPP-67).
                        // Only the display is forgiving: before the migration has run
                        // there is no table, and the page must still open.
                        try {
                            $arquivamento = $novo ? null : Queue::forApp()->latestFor((string)$evento->getEventoId());
                        } catch (\Throwable $e) {
                            $arquivamento = null;
                        }
                        if ($arquivamento !== null) {
                            $quando = static fn($ms) => $ms === null ? '' : (new \DateTime('@' . intdiv((int)$ms, 1000)))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i');
                            if ($arquivamento['estado'] === Queue::PENDENTE) {
                                $texto = 'Arquivamento dos resultados pendente desde ' . $quando($arquivamento['pedido_em_ms']) . '; é feito no backup da noite.';
                                if ((int)$arquivamento['tentativas'] > 0) {
                                    $texto .= ' Falhou ' . (int)$arquivamento['tentativas'] . 'x: ' . $arquivamento['ultimo_erro'];
                                }
                            } elseif ($arquivamento['estado'] === Queue::ARQUIVADO) {
                                $texto = 'Resultados arquivados em ' . $quando($arquivamento['concluido_em_ms']) . ' (' . $arquivamento['pasta'] . ').';
                            } else {
                                $texto = 'Último pedido de arquivamento cancelado: ' . $arquivamento['ultimo_erro'] . '.';
                            }
                            echo '<span style="font-size: 12px; margin-left: 8px;">' . htmlspecialchars($texto) . '</span>';
                        }
                        $reabertura = $novo ? null : EventEnding::lastReopening((string) $evento->getEventoId());
                        if ($reabertura !== null) { ?>
                        <div id="ultima-reabertura" style="font-size: 12px;">Reaberto em <?= Html::e((new \DateTime($reabertura['at']))->format('d/m/Y H:i')) ?> por <?= Html::e($reabertura['username']) ?>: <?= Html::e($reabertura['reason']) ?></div>
                        <?php }
                        if (!$novo && $eraFinalizado) { ?>
                        <div id="reabrir" <?= $evento->getFinalizado() ? 'hidden' : '' ?>>
                            <label for="motivo_reabrir">Por que reabrir?</label><br />
                            <textarea style="width:700px;" rows="3" name="motivo_reabrir" id="motivo_reabrir" maxlength="<?= EventEnding::LONGEST_REASON ?>"><?= Html::field(is_string($_POST['motivo_reabrir'] ?? null) ? $_POST['motivo_reabrir'] : '') ?></textarea>
                        </div>
                        <script>
                            document.querySelector('[name=finalizado]').addEventListener('change', function () {
                                document.getElementById('reabrir').hidden = this.checked;
                                document.getElementById('motivo_reabrir').required = !this.checked;
                            });
                        </script>
                        <?php } ?>
                    </td>
                </tr>
                <tr>
                    <td>Spoilers?</td>
                    <td><input type="checkbox" name="spoilers" value="1" <?= $travado ?> <?= $novo?'':($evento->getSpoilers()?'checked':'') ?> /></td>
                </tr>
                <tr>
                    <td>Tem certificado?</td>
                    <td><input type="checkbox" name="certificado" value="1" <?= $novo?'':($evento->getTemCertificado()?'checked':'') ?> /></td>
                </tr>
                <tr>
                    <td>Data Evento</td>
                    <td><input style="width:700px;" type="text" name="data" <?= $travado ?> value="<?= $novo?'':Html::field($evento->getData()) ?>" /></td>
                </tr>
                <?php
                // After a refused save, the dates as typed; otherwise as stored.
                $dataDoCampo = static fn(string $campo, ?string $salva): string
                    => $erroDatas !== null || $confirmarMudanca !== null ? (is_string($_POST[$campo] ?? null) ? $_POST[$campo] : '') : (string)$salva;
                ?>
                <tr>
                    <td>Primeiro dia</td>
                    <td><input type="date" name="data_inicio" <?= $travado ?> value="<?= Html::field($dataDoCampo('data_inicio', $novo ? null : $evento->getDataInicio('Y-m-d'))) ?>" /></td>
                </tr>
                <tr>
                    <td>Último dia</td>
                    <td><input type="date" name="data_fim" <?= $travado ?> value="<?= Html::field($dataDoCampo('data_fim', $novo ? null : $evento->getDataFim('Y-m-d'))) ?>" />
                        <span style="font-size: 12px; margin-left: 8px;">Os papéis dados no evento (juízes, filas...) terminam alguns dias depois deste dia. Sem ele, cada papel precisa de uma data de fim.</span></td>
                </tr>
                <tr>
                    <td>Local Evento</td>
                    <td><input style="width:700px;" type="text" name="local" <?= $travado ?> value="<?= $novo?'':Html::field($evento->getLocal()) ?>" /></td>
                </tr>
                <tr>
                    <td>Presidente SAE</td>
                    <td><input style="width:700px;" type="text" name="presidente" value="<?= $novo?'':Html::field($evento->getPresidente()) ?>" /></td>
                </tr>
                <tr>
                    <td>Mandato Presidente</td>
                    <td><input style="width:700px;" type="text" name="mandato" value="<?= $novo?'':Html::field($evento->getMandatoPresidente()) ?>" /></td>
                </tr>
                <tr>
                    <td>Carga Horária</td>
                    <td><input style="width:700px;" type="number" name="carga_horaria" value="<?= $novo?'':Html::field($evento->getCargaHoraria() ?: '') ?>" min="1" max="9999"/></td>
                </tr>                
            </tbody>
            <tfoot>
                <?php if (!$novo) { ?>
                <tr>
                    <th style="height: 30px;" colspan="2"><input type="submit" name="act" value="Atualizar" />
                </tr>
                <?php if ($evento->isTeste()) { ?>
                <tr >
                    <th style="height: 100px;" colspan="2">
                        <input id="deleteBtn" type="button" value="Deletar Evento" onclick="confirmDelete();"/>
                        <div id="deleteConfirmBtn" style="display:none">
                            <strong>Tem certeza que deseja apagar o evento? Essa operação não pode ser desfeita e apaga tudo o que está nele (equipes, provas, notas, contagem de voltas, resultados).</strong><br/><br/>
                            <input type="submit" name="act" value="Deletar Evento" style="background:red;color:white;"/>&nbsp;&nbsp;&nbsp;&nbsp;<input type="button" value="Cancelar" onclick="cancelDelete();"/>
                        </div>
                    </th>
                </tr>
                <?php } ?>
                <?php } else { ?>
                <tr>
                    <th style="height: 30px;" colspan="2"><input type="submit" name="act" value="Salvar" />
                </tr>
                <?php } ?>
            </tfoot>
        </table>
    </form>

    <script type="text/javascript">
        function confirmDelete(){
            document.getElementById("deleteBtn").style.display='none';
            document.getElementById("deleteConfirmBtn").style.display='';
        }

        function cancelDelete(){
            document.getElementById("deleteBtn").style.display='';
            document.getElementById("deleteConfirmBtn").style.display='none';
        }
    </script>
    
</div>


<?php
Template::printFooter();