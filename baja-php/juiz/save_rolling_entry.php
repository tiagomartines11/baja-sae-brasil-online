<?php
namespace Baja\Juiz;

use Baja\Auth\Csrf;
use Baja\Model\EventoQuery;
use Baja\Model\ProvaQuery;
use Baja\Notas\Recalculations;
use Baja\Notas\ScoreSaver;
use Baja\Session;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;

if (!isset($_REQUEST['p'])) { header("Location: index.php"); exit; }

$_page = $_REQUEST['p'];
$_team = is_string($_REQUEST['team'] ?? null) ? $_REQUEST['team'] : '';

Authorization::require(Permission::PROVA_ENTER_SCORES, Authorization::prova($_page));
// Before anything is saved: a request without the form's token (another
// site submitting it with the judge's session) changes nothing.
Csrf::enforce();

$currentEventId = EventoQuery::getCurrentEvent()->getEventoId();

$prova = ProvaQuery::create()->filterByEventoId($currentEventId)->findOneByProvaId($_page);
if (!$prova) { header("Location: index.php"); exit; }

if (!array_key_exists("submit", $_POST)) { header("Location: index.php"); exit; }

$recusa = (new ScoreSaver($prova, (string) Session::getCurrentUser()->getUsername()))->addEntry($_team, $_POST);
if ($recusa->wasRefused()) {
    // Nothing was stored. The form is shown again with the reason and with
    // everything the judge typed.
    http_response_code($recusa->httpStatus());
    require __DIR__ . '/rolling_entry.php';
    exit();
}

if ($_POST['submit'] == 'Salvar e Avançar')
    SaveAnswer::goTo("rolling_entry.php?p=$_page");
else
    SaveAnswer::goTo("dashboard.php?p=$_page");

// The judge has the answer from here on (see save_entry.php).
Recalculations::afterAnswer((string) $currentEventId, (string) $prova->getProvaId());
