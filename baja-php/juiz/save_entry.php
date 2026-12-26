<?php
namespace Baja\Juiz;

use Baja\Auth\Csrf;
use Baja\Contagem\Review\ManualScoreFields;
use Baja\Model\EquipeQuery;
use Baja\Model\EventoQuery;
use Baja\Model\ProvaQuery;
use Baja\Notas\Recalculations;
use Baja\Notas\ScoreSaver;
use Baja\Session;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;

if (!isset($_REQUEST['p'])) { header("Location: index.php"); exit; }

$_page = $_REQUEST['p'];
$_team = $_REQUEST['t'];

Authorization::require(Permission::PROVA_ENTER_SCORES, Authorization::prova($_page));
// Before anything is read for saving: a request without the form's token
// (another site submitting it with the judge's session) changes nothing.
Csrf::enforce();

$currentEventId = EventoQuery::getCurrentEvent()->getEventoId();
$equipe = EquipeQuery::create()->filterByEventoId($currentEventId)->findOneByEquipeId($_team);
if (!$equipe) { header("Location: dashboard.php?p=$_page"); exit; }

$prova = ProvaQuery::create()->filterByEventoId($currentEventId)->findOneByProvaId($_page);
if (!$prova) { header("Location: index.php"); exit; }
// A form left open from before: saving it would replace the car's list of entries.
if ($prova->isRolling()) { header("Location: rolling_entry.php?p=$_page"); exit; }

if (!array_key_exists("submit", $_POST) && !array_key_exists("delete", $_POST)) { header("Location: dashboard.php?p=$_page"); exit; }

// On a laps prova ANY request that carries "delete" takes the path that
// keeps the row, also one that carries "submit" as well: the row holds the
// lap count, which is not this page's to delete.
$wantsDelete = ManualScoreFields::isLapsProva($prova)
    ? array_key_exists('delete', $_POST)
    : ($_POST['delete'] ?? '') == 'Deletar Nota';

// The rules of a save are in Baja\Notas\ScoreSaver. A form that was open
// before versions existed sends none, and saves without the check.
$saver = new ScoreSaver($prova, (string) Session::getCurrentUser()->getUsername());
$openedVersion = ScoreSaver::openedVersion($_POST);
$recusa = $wantsDelete
    ? $saver->clear((int) $equipe->getEquipeId(), $_POST, $openedVersion)
    : $saver->save((int) $equipe->getEquipeId(), $_POST, $openedVersion);

if ($recusa->wasRefused()) {
    // Nothing was stored. The form is shown again with the reason and with
    // everything the judge typed.
    http_response_code($recusa->httpStatus());
    require __DIR__ . '/entry.php';
    exit();
}

// The Salvar of a repetition's block (BAJAAPP-103) sends that block's
// anchor: the judge comes back to the same page, at the same block.
$block = EntryBlocks::savedBlock($_POST);
if ($wantsDelete)
    SaveAnswer::goTo("dashboard.php?p=$_page");
else if ($block !== null)
    SaveAnswer::goTo('entry.php?p=' . rawurlencode((string)$_page) . '&t=' . rawurlencode((string)$_team) . '#' . $block);
else if (($_POST['submit'] ?? '') == 'Salvar e Avançar')
    SaveAnswer::goTo("entry.php?p=$_page&t=".($_team+1));
else
    SaveAnswer::goTo("dashboard.php?p=$_page");

// The judge has the answer from here on: the points are worked out with
// nobody waiting, once for everybody who saved meanwhile.
Recalculations::afterAnswer((string) $currentEventId, (string) $prova->getProvaId());
