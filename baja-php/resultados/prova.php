<?php
use Baja\Model\ProvaQuery;
use Baja\Site\CachePolicy;
use Baja\Site\ResultsInTheApp;
use Baja\Site\Template;
use Baja\Model\EventoQuery;
use Baja\Model\ResultadoQuery;
use Baja\Results\EventStatus;
use Baja\Results\ResultsBuilder;
use Baja\Results\ResultsConfig;
use Baja\Results\ViewerContext;
use Baja\Session;

// The old results page. Results are in the app now (docs/results-address.md);
// this page is left for what the app does not show. It runs one of two ways:
//
//   - with the forum session, for a browser with the judges' staff cookie. A
//     user in the resultado's "authorized_users" (or a developer) sees past
//     the spoilers, while they apply. Anybody else goes to the app. Never
//     cached;
//   - without it (SKIP_AUTH=1): the public view. Nobody opens it any more,
//     because nginx sends the public to the app. The results snapshots run it
//     to compare every published table (docs/results-snapshots.md).
$id = $_REQUEST['id'] ?? null;
$id = is_string($id) ? $id : null;
$eventoId = EventoQuery::getCurrentEvent()->getEventoId();
CachePolicy::send(EventoQuery::getCurrentEvent());

$resultado = ResultadoQuery::create()->findPk($id);
$config = $resultado ? ResultsConfig::fromColunas($resultado->getColunas()) : null;
if (!$resultado || $config->type == "tournament") {
    ResultsInTheApp::redirect(ResultsInTheApp::address($eventoId, $id));
}
$colunas = $config->columns;

$eventStatus = EventStatus::of($resultado->getEvento());
$viewer = ViewerContext::publicView($eventStatus);
if (CachePolicy::hasSession()) {
    // The name of their row here, not the forum's name (ViewerContext).
    // $_DEV_MODE comes from src/bootstrap.php.
    $username = Session::getCurrentUserOrNull()?->getUsername();
    if (!ResultsInTheApp::oldPageShowsMore($eventStatus, $config, $username, $_DEV_MODE)) {
        ResultsInTheApp::redirect(ResultsInTheApp::address($eventoId, $id));
    }
    // The page below is about the event in the address.
    if ($resultado->getEventoId() !== $eventoId) {
        ResultsInTheApp::redirect('/' . $resultado->getEventoId() . '/prova.php?id=' . rawurlencode($resultado->getResultadoId()));
    }
    $viewer = ViewerContext::authorized($eventStatus, $username, $_DEV_MODE);
}
$rows = ResultsBuilder::buildFor($resultado, $config, $viewer)->pageOrder();

Template::printHeader($resultado->getNome());
?>
<script id="js">
	$(function(){
		$("table").tablesorter({
			theme : 'blue',
			widgets: [ 'zebra', 'stickyHeaders'　]
        });
	});
    $.tablesorter.addParser({
        id: 'duasmaior',
        is: function(s, table, cell, $cell) {
            return false;
        },
        format: function(s, table, cell, cellIndex) {
            if (s.length === 0) return "";
            var split = s.split(" ");
            if (split.length === 1) return parseFloat(s);
            // Every line of the cell (a repeated column has up to 20, BAJAAPP-103); empty counts as 0.
            var best = null;
            for (var i = 0; i < split.length; i++) {
                var v = parseFloat(split[i]);
                if (isNaN(v)) v = 0;
                if (best === null || v > best) best = v;
            }
            return best;
        },
        // set type, either numeric or text
        type: 'numeric'
    });
    $.tablesorter.addParser({
        id: 'duasmenor',
        is: function(s, table, cell, $cell) {
            return false;
        },
        format: function(s, table, cell, cellIndex) {
            if (s.length === 0) return "";
            var split = s.split(" ");
            if (split.length === 1) return parseFloat(s);
            // Every line of the cell (a repeated column has up to 20, BAJAAPP-103); empty counts as 999.
            var best = null;
            for (var i = 0; i < split.length; i++) {
                var v = parseFloat(split[i]);
                if (isNaN(v)) v = 999;
                if (best === null || v < best) best = v;
            }
            return best;
        },
        // set type, either numeric or text
        type: 'numeric'
    });
</script>

<?php
if (count($rows) && count($colunas)) {
?>
    <table id="myTable" class="tablesorter">
        <thead>
        <tr>
            <?php foreach ($colunas as $col) {
                Template::printColumnHeader($col->header, $col->size, $col->sort, $col->hidden);
            } ?>
        </tr>
        </thead>
        <tbody>

        <?php
        foreach ($rows as $row) {
            Template::printResultRow($colunas, $row);
        }
        //}else{
        //	echo "</tr>\n</thead><tbody>";
        //	if($pg == "aviso")echo "<tr><td><img src='img/".(_ETAPA == 'NAC' ? 'aviso.gif' : '2017se.jpg')."' height=500px></td></tr>";
        //	if($prova && !$prova->getStatus())echo "<tr><td><img src='img/aviso2.gif' height=500px></td></tr>";
        //}

        ?>
        </tbody>
        <tfoot>
        <th colspan="<?= count($colunas) ?>" style="line-height: 24px;">
            <?php
            // A resultado built from a single prova shows that prova's status.
            // Its Inputs may name a prova that does not exist in this event
            // (deleted, or mistyped): then show no status rather than calling
            // getStatus() on null, which is a fatal error.
            $prova = count($resultado->getInputs()) == 1
                ? ProvaQuery::create()->filterByEventoId(EventoQuery::getCurrentEvent()->getEventoId())->findOneByProvaId($resultado->getInputs()[0])
                : null;
            if ($prova !== null) {
                if ($prova->getStatus() == "Parcial") {
                    if ($prova->getTempo())
                        echo "Tempo de Prova: " . (new DateTime())->setTimestamp($prova->getTempo())->diff(new DateTime())->format("%H:%I") . "<br />";
                    else
                        echo "Prova Em Andamento<br />";
                } else if ($prova->getStatus() == "Final") {
                    echo "Prova Finalizada<br />";
                }
                // Older provas (05NE to 17SU) were saved before this column was
                // filled in, so modificado can be NULL: skip the line rather than
                // calling setTimezone() on null, which is a fatal error.
                $ultimaAtualizacao = $prova->getModificado();
                if ($ultimaAtualizacao !== null) {
                    echo "Última Atualização: " . $ultimaAtualizacao->setTimezone(new DateTimeZone("Etc/GMT+3"))->format('Y-m-d H:i:s');
                }
                if (!EventoQuery::getCurrentEvent()->getFinalizado()) echo "<br /><span style='color: yellow'>Sujeito a Alterações sem Prévio Aviso</span>";
            }
            ?>
        </th>
        </tfoot>
    </table>

<?php
} else {
?>
    <div>
        <img src="img/aviso2_18.gif" style="min-width: 520px; max-width: 800px; width: 100%"/>
    </div>
<?php
}
Template::printFooter();
?>