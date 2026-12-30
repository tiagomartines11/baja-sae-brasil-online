<?php
namespace Baja\Juiz;

use Baja\Auth\Csrf;
use Baja\Model\EquipeQuery;
use Baja\Model\EventoQuery;
use Baja\Model\InputQuery;
use Baja\Model\ProvaQuery;
use Baja\Model\TournamentQuery;
use Baja\Session;
use Baja\Site\Html;
use Baja\Torneio\Confronto;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;

if (!isset($_REQUEST['p'])) { header("Location: index.php"); exit; }

$_page = $_REQUEST['p'];
Authorization::require(Permission::PROVA_ENTER_SCORES, Authorization::prova($_page));

// Both change the bracket. They used to be plain links, so an <img src> on
// any page a judge opened could pick a winner: now they are POST forms with
// the token, and a request without it changes nothing (Baja\Auth\Csrf).
if (isset($_REQUEST['reset']) || isset($_REQUEST['setwinner'])) Csrf::enforce();
$currentEventId = EventoQuery::getCurrentEvent()->getEventoId();

function checkBlocked($match, $currentEventId, $_page) {
    $matches = TournamentQuery::create()->filterByEventoId($currentEventId)->filterByProvaId($_page)->find();
    $blocked = false;

    foreach($matches as $m) {
        $dados = json_decode($m->getDados() ?? '');
        if (
            (isset($dados->old1) && ($dados->old1=='win'.$match || $dados->old1=='los'.$match ))
            ||
            (isset($dados->old2) && ($dados->old2=='win'.$match || $dados->old2=='los'.$match ))) {
            if ($m->getWinner()>0) {
                $blocked = true;
            }
        }
    }

    return $blocked;
}

if (isset($_REQUEST['reset'])) {

    // The match and those that depend on it, or nothing.
    $saving = EndedEvent::begin();

    $match = TournamentQuery::create()->filterByEventoId($currentEventId)->filterByProvaId($_page)->filterByMatchId($_REQUEST['reset'])->findOne();

    $match->setWinner(null);

    $match_dados = json_decode($match->getDados() ?? '');

    if (isset($match_dados->bestof)){
        $match_dados->win1=0;
        $match_dados->win2=0;
    }

    $match->setDados(json_encode($match_dados));
    $match->save();

    $matches = TournamentQuery::create()->filterByEventoId($currentEventId)->filterByProvaId($_page)->find();

    foreach($matches as $m){
        $dados = json_decode($m->getDados() ?? '');
        if (is_object($dados)){

            if (isset($dados->old1) && ($dados->old1 == 'win'.$_REQUEST['reset'] || $dados->old1 == 'los'.$_REQUEST['reset'])) {
                $m->setEquipe1Id($dados->old1);
                $m->save();
            }

            if (isset($dados->old2) && ($dados->old2 == 'win'.$_REQUEST['reset'] || $dados->old2 == 'los'.$_REQUEST['reset'])) {
                $m->setEquipe2Id($dados->old2);
                $m->save();
            }
        }
    }
    $saving->commit();

    header("Location: tournament_entry.php?p=".$_page.(isset($_REQUEST['round'])?'&round='.$_REQUEST['round']:'')); exit;
}

if (isset($_REQUEST['setwinner']) && isset($_REQUEST['match'])) {

    $saving = EndedEvent::begin();

    $match = TournamentQuery::create()->filterByEventoId($currentEventId)->filterByProvaId($_page)->filterByMatchId((int)$_REQUEST['match'])->findOne();

    $match_dados = json_decode($match->getDados() ?? '');

    $victory = false;
    $winner = null;
    $loser = null;

    // Counts a race of a "best of N" in $match_dados. The loser goes to the
    // "los<match>" slots (the match for third place).
    $decidido = Confronto::registrarVitoria((string)$match->getEquipe1Id(), (string)$match->getEquipe2Id(), is_object($match_dados) ? $match_dados : null, (string)$_REQUEST['setwinner']);
    if ($decidido !== null) {
        [$winner, $loser] = $decidido;
        $victory = true;
    }

    if ($victory) {
    
        $match->setWinner($winner);

        $dependent_matches = [];

        $dependent_matches1 = TournamentQuery::create()->filterByEventoId($currentEventId)->filterByProvaId($_page)->filterByEquipe1Id(['win'.$_REQUEST['match'],'los'.$_REQUEST['match']])->find();

        $dependent_matches2 = TournamentQuery::create()->filterByEventoId($currentEventId)->filterByProvaId($_page)->filterByEquipe2Id(['win'.$_REQUEST['match'],'los'.$_REQUEST['match']])->find();

        function updateDependents($dependent_matches, $winner, $loser) {
            foreach($dependent_matches as $dm) {
                $dados = json_decode($dm->getDados() ?? '');
                // A single race's dados is NULL. PHP 7 made an object of it
                // on the first write below; PHP 8 throws, and the result was
                // lost (BAJAAPP-37).
                if (!is_object($dados)) $dados = new \stdClass();

                if ($dm->getEquipe1Id()=='win'.$_REQUEST['match']) {
                    $dados->old1=$dm->getEquipe1Id();
                    $dm->setEquipe1Id($winner);
                } elseif ($dm->getEquipe2Id()=='win'.$_REQUEST['match']) {
                    $dados->old2=$dm->getEquipe2Id();
                    $dm->setEquipe2Id($winner);
                } elseif ($dm->getEquipe1Id()=='los'.$_REQUEST['match']) {
                    $dados->old1=$dm->getEquipe1Id();
                    $dm->setEquipe1Id($loser);
                } elseif ($dm->getEquipe2Id()=='los'.$_REQUEST['match']) {
                    $dados->old2=$dm->getEquipe2Id();
                    $dm->setEquipe2Id($loser);
                }

                $dm->setDados(json_encode($dados));
                $dm->save();
            }
        }

        if (sizeof($dependent_matches1) > 0) {
            updateDependents($dependent_matches1, $winner, $loser);
        }
        
        if (sizeof($dependent_matches2) > 0) {
            updateDependents($dependent_matches2, $winner, $loser);
        }
    
    }

    $match->setDados(json_encode($match_dados));
    $match->save();
    $saving->commit();

    header("Location: tournament_entry.php?p=".$_page.(isset($_REQUEST['round'])?'&round='.$_REQUEST['round']:'')); exit;
}




$currentEventId = EventoQuery::getCurrentEvent()->getEventoId();

$prova = ProvaQuery::create()->filterByEventoId($currentEventId)->findOneByProvaId($_page);



Template::printHeader($prova->getNome(), true);
echo EndedEvent::hideButtons();

$rounds = [-1=>"Disputa 3° lugar", 0=>"Final", 1=>"Semifinais", 2=>"Quartas de final", 3=>"Oitavas de Final",4=>"16 avos de Final",5=>"32 avos de Final",6=>"64 avos de Final"];


if (TournamentQuery::create()->filterByEventoId($currentEventId)->filterByProvaId($_page)->count()>0) {

$max_round = TournamentQuery::create()->filterByEventoId($currentEventId)->filterByProvaId($_page)->orderByRound('desc')->findOne()->getRound();
$min_round = TournamentQuery::create()->filterByEventoId($currentEventId)->filterByProvaId($_page)->orderByRound('asc')->findOne()->getRound();



if (isset($_REQUEST['round'])) {
    $current_round = (int)$_REQUEST['round'];
} else {
    $first_null_winner = TournamentQuery::create()->filterByEventoId($currentEventId)->filterByProvaId($_page)->filterByWinner(null)->orderByRound('desc')->findOne();
    if ($first_null_winner) {
        $current_round = $first_null_winner->getRound();
    } else {
        $current_round = 0;
    } 

}



$matches = TournamentQuery::create()->filterByEventoId($currentEventId)->filterByProvaId($_page)->filterByRound($current_round)->find();

// Where the reset and winner forms post: back to this round.
$acao = Html::e('tournament_entry.php?p=' . rawurlencode($_page) . '&round=' . $current_round);



?>

<table class="tablesorter-blue" style="margin: 0 auto; max-width:500px; table-layout:fixed;border: solid 2px black; border-collapse: collapse">
    <thead>
        <tr>
            <th colspan="4" style="border: solid 2px black; padding-bottom: 20px;" class="sorter-false">
                <span style="font-size: 28px; line-height: 34px;"><?= Html::e($prova->getNome()) ?></span> <br />
            </th>
        </tr>
        <tr>
            <th class="sorter-false"><?php if ($current_round+1<=$max_round){ ?><span style="font-size: 40px;"><a href="tournament_entry.php?p=<?= Html::e(rawurlencode($_page)) ?>&amp;round=<?= $current_round+1 ?>">⬅️</a></span><?php } ?></th>
            <th colspan="2" class="sorter-false"><?= $rounds[$current_round] ?></th>
            <th class="sorter-false"><?php if ($current_round-1>=$min_round){ ?><span style="font-size: 40px;"><a href="tournament_entry.php?p=<?= Html::e(rawurlencode($_page)) ?>&amp;round=<?= $current_round-1 ?>">➡️</a></span><?php } ?></th>
        </tr>
    </thead>
    <tbody>

<?php

foreach($matches as $m) {

?>
    <tr><td colspan="4"><b>Embate: <?= Html::e($m->getMatchId()) ?></b></td></tr>
    <tr>
        <td colspan="2"><span style="font-size:40px;<?= $m->getWinner()===(int)$m->getEquipe1Id()?'font-weight:bold;color:green;':'' ?>"><?= Html::e($m->getEquipe1Id()) ?></span><br/><span style="font-size:15px;"><?= (int)$m->getEquipe1Id()>0?Html::e(EquipeQuery::create()->filterByEventoId($currentEventId)->filterByEquipeId((int)$m->getEquipe1Id())->findOne()->getEquipeCurto()):'-' ?></span></td>
        <td colspan="2"><span style="font-size:40px;<?= $m->getWinner()===(int)$m->getEquipe2Id()?'font-weight:bold;color:green;':'' ?>"><?= Html::e($m->getEquipe2Id()) ?></span><br/><span style="font-size:15px;<?= $m->getWinner()==(int)$m->getEquipe2Id()?'text-weight:bold;color:green;':'' ?>"><?= (int)$m->getEquipe2Id()>0?Html::e(EquipeQuery::create()->filterByEventoId($currentEventId)->filterByEquipeId((int)$m->getEquipe2Id())->findOne()->getEquipeCurto()):'-' ?></span></td>
    </tr>    
<?php
    if ((int)$m->getEquipe1Id()>0 && (int)$m->getEquipe2Id()>0) { 
    
        if ($m->getWinner()>0) {
            if(checkBlocked($m->getMatchId(), $currentEventId, $_page)===false) {
?>
            <tr><td colspan="4"><form method="POST" action="<?= $acao ?>" style="margin: 0"><?= Csrf::field() ?><input type="hidden" name="reset" value="<?= Html::field($m->getMatchId()) ?>"><button type="submit" style="background: none; border: 0; padding: 0; color: blue; text-decoration: underline; cursor: pointer; font: inherit;">Cancelar Resultado</button></form></td></tr>
            
<?php        
            }
        } else {
            $qtd = 1;
            $dados = json_decode($m->getDados() ?? '');
            if (isset($dados->bestof)) {
                $qtd = $dados->bestof;
            }
            if ($qtd>1){
?>
                <tr><td colspan="4">Melhor de <b><?= Html::e($qtd) ?></b><br/>
                <span style="font-size:35px;"><?= Html::e($dados->win1) ?>&nbsp;&nbsp;&nbsp;&nbsp;X&nbsp;&nbsp;&nbsp;&nbsp;<?= Html::e($dados->win2) ?></td></tr>
<?php

            }            
?>        
                <tr>
                    <?php foreach ([$m->getEquipe1Id(), $m->getEquipe2Id()] as $vencedor) { ?>
                    <td colspan="2"><form method="POST" action="<?= $acao ?>" style="margin: 0"><?= Csrf::field() ?><input type="hidden" name="match" value="<?= Html::field($m->getMatchId()) ?>"><input type="hidden" name="setwinner" value="<?= Html::field($vencedor) ?>"><button type="submit" style="background: none; border: 0; padding: 0; cursor: pointer; font-size:50px;">✅</button></form></td>
                    <?php } ?>
                </tr>
<?php
            
        }

    }
?>
    <tr><td colspan="4" style="background-color:black !important"></td></tr>
<?php

}
    
?>
    <!--tr><td colspan="2">-----------------------------------</td><td colspan="2">-----------------------------------</td></tr-->
</tbody>
    
<?php
Template::printFooter();
}