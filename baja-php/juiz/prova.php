<?php
namespace Baja\Juiz;

use Baja\Auth\Csrf;
use Baja\Configuracao\ConfigKind;
use Baja\Configuracao\FormulaRules;
use Baja\Model\EventoQuery;
use Baja\Model\LogQuery;
use Baja\Model\ProvaQuery;
use Baja\Model\Prova;
use Baja\Notas\Recalculations;
use Baja\Posicoes\EventGraph;
use Baja\Posicoes\PosicoesRules;
use Baja\Posicoes\Recalculation;
use Baja\Pessoa\Recusado;
use Baja\Repeat\InputGroups;
use Baja\Session;
use Baja\Site\Html;
use DateTimeZone;
use Baja\Rbac\Authorization;
use Baja\Rbac\NodeLifecycle;
use Baja\Rbac\Permission\Permission;

if (!isset($_REQUEST['id']) && !isset($_REQUEST['nova'])) { header("Location: admin_provas.php"); exit; }

$_page = @$_REQUEST['id'];

// Creating a prova (nova=true) adds it to the request's event: prova.configure
// on the EVENT, whatever else the request carries. An id sent along with it
// must not turn the check into one on that prova (BAJAAPP-115). Any other
// request works on the prova named by id: prova.configure on it.
$criandoProva = isset($_REQUEST['nova']) && $_REQUEST['nova'] == 'true';
$usuario = Authorization::require(Permission::PROVA_CONFIGURE, $criandoProva || !isset($_REQUEST['id']) ? Authorization::currentEvent() : Authorization::prova($_page));

// Every act changes something (even Refresh Pontos rewrites every team's
// points): no act runs without the form's token, which also refuses a GET
// link carrying one (Baja\Auth\Csrf).
if (isset($_REQUEST['act'])) Csrf::enforce();
EndedEvent::refuse(isset($_REQUEST['act']));

$currentEventId = EventoQuery::getCurrentEvent()->getEventoId();

$nova = false;

// Set when the submitted parameters are not valid JSON: nothing is saved and
// the form is shown again with the text as typed and this message.
$erroJson = null;
/** Why a delete was refused, shown on top of the form (BAJAAPP-119). */
$erroExclusao = null;
// The same for valid JSON whose repeated input groups are wrong (BAJAAPP-103,
// Baja\Repeat\InputGroups): one message per problem.
$errosConfig = [];

// Set when the parameters are valid JSON but their "posicoes" are not
// (unknown resultado, a cycle...; Baja\Posicoes\PosicoesRules): nothing is
// saved either, and the form is shown again the same way.
$erroPosicoes = [];

// Set when a formula cannot be read or a name is reserved
// (Baja\Configuracao\FormulaRules): not saved either, one message per problem.
$errosFormulas = [];

if (isset($_REQUEST['nova']) && $_REQUEST['nova']=='true') {
    $nova = true;

    if (@$_REQUEST['act'] == 'Salvar') {
        if (!isset($_POST['prova_id']) || !isset($_POST['nome']) || !isset($_POST['params']) || $_POST['prova_id'] == '' || $_POST['nome'] == '' || $_POST['params'] == '' || strlen($_POST['prova_id']) > 3) {
            header("Location: prova.php?nova=true"); exit;
        } else {
            $prova = ProvaQuery::create()->filterByEventoId($currentEventId)->findOneByProvaId($_POST['prova_id']);
            if ($prova) { header("Location: prova.php?id=".$_POST['prova_id']); exit; }

            $params = ConfigJson::decodificar($_POST['params']);
            if (!$params->valido()) {
                $erroJson = $params->erro;
            } else if ($errosConfig = InputGroups::errorsOfParams($params->valor)) {
                // Not saved; shown below.
            } else if ($errosFormulas = FormulaRules::newErrors(ConfigKind::Prova, $params->valor, null)) {
                // Not saved; shown below.
            } else if (($erroPosicoes = PosicoesRules::errorsForProva(EventGraph::load($currentEventId), $_POST['prova_id'], $params->valor)) !== []) {
                // Not saved: the errors are shown with the form below.
            } else {
                $prova = new Prova();
                $prova->setEventoId($currentEventId);
                $prova->setProvaId($_POST['prova_id']);
                $prova->setNome($_POST['nome']);
                $prova->setParams($params->valor);
                $prova->save();

                header("Location: admin_provas.php"); exit;
            }
        }
    }

} else {

    $prova = ProvaQuery::create()->filterByEventoId($currentEventId)->findOneByProvaId($_page);
    if (!$prova) { header("Location: admin_provas.php"); exit; }

    $backups = @json_decode($prova->getParamsBackup(), true);

    if (@$_REQUEST['act'] == 'Refresh Pontos') {
        $pronto = $prova->refreshVarsAndPontos();
        header("Location: prova.php?id=".$_page.($pronto ? '' : '&pontos=calculando')); exit;
    }

    $bkNomeados = [];

    if ($backups && count($backups) > 0) {
        foreach($backups as $key => $bk) {
            if (!in_array($key, ['-1','-2','-3','-4','-5'] )) {
                $bkNomeados[$key] = $bk;
            }
        }
    }

    if (@$_REQUEST['act'] == '❌') {
        if (isset($_POST['nomeado']) && $_POST['nomeado'] != '' && isset($bkNomeados[$_POST['nomeado']])) {
            unset($backups[$_POST['nomeado']]);
            $prova->setParamsBackup(json_encode($backups));
            $prova->save();
        }
        header("Location: prova.php?id=".$_page); exit;
    }

    if (@$_REQUEST['act'] == '💾') {
        $params = ConfigJson::decodificar($_POST['params'] ?? '');
        if (!$params->valido()) {
            $erroJson = $params->erro;
        } else {
            if (isset($_POST['params']) && $_POST['params'] != '' && isset($_POST['novoNomeadoNome']) && $_POST['novoNomeadoNome'] != '') {
                $backups[$_POST['novoNomeadoNome']] = $params->valor;
                $prova->setParamsBackup(json_encode($backups));
                $prova->save();
            }
            header("Location: prova.php?id=".$_page); exit;
        }
    }

    $bk1 = @$backups['-1'];
    $bk2 = @$backups['-2'];
    $bk3 = @$backups['-3'];
    $bk4 = @$backups['-4'];
    $bk5 = @$backups['-5'];

    if (@$_REQUEST['act'] == 'Atualizar') {
        $params = ConfigJson::decodificar($_POST['params'] ?? '');
        if (!$params->valido()) {
            $erroJson = $params->erro;
        } else if ($errosConfig = InputGroups::errorsOfParams($params->valor)) {
            // Not saved; shown below.
        } else if ($errosFormulas = FormulaRules::newErrors(ConfigKind::Prova, $params->valor, $prova->getParams())) {
            // Not saved; shown below.
        } else if (($erroPosicoes = PosicoesRules::errorsForProva(EventGraph::load($currentEventId), $prova->getProvaId(), $params->valor)) !== []) {
            // Not saved: the errors are shown with the form below.
        } else {
            if ($prova->getParams() != $params->valor) {
                $backups['-5'] = $bk4;
                $backups['-4'] = $bk3;
                $backups['-3'] = $bk2;
                $backups['-2'] = $bk1;
                $backups['-1'] = $prova->getParams();
                $prova->setParamsBackup(json_encode($backups));
            }
            $prova->setNome($_POST['nome']);
            $prova->setParams($params->valor);
            $prova->save();

            $pronto = true;
            if (isset($_POST['refresh']) && $_POST['refresh']=='1') {
                $pronto = $prova->refreshVarsAndPontos();
            }

            header("Location: prova.php?id=".$_page.($pronto ? '' : '&pontos=calculando')); exit;
        }
    }

    if (@$_REQUEST['act'] == 'Deletar Prova') {
        // Deleted with every grant on it revoked, and its audit rows, in one
        // transaction (BAJAAPP-115).
        try {
            NodeLifecycle::forRequest()->deleteProva((int) $usuario->getUserId(), (string) $currentEventId, (string) $prova->getProvaId(), fn() => $prova->delete());
            Recalculation::afterProvaDeleted($currentEventId, $_page);
            header("Location: admin_provas.php"); exit;
        } catch (Recusado $e) {
            // The volunteers use it (BAJAAPP-119): the page opens again and says why.
            $erroExclusao = $e->getMessage();
        }
    }
}

Template::printHeader("Detalhes de Prova", false);
echo EndedEvent::hideButtons();




?>

<div style="max-width: 1000px; margin: 0 auto; height:100vh;">
<?php if ($nova) { ?>
    <form action="prova.php?nova=true" method="POST">
        <?= Csrf::field() ?>
<?php } else { ?>
    <form action="prova.php?id=<?= Html::e(rawurlencode($prova->getProvaId())) ?>" method="POST">
        <?= Csrf::field() ?>
<?php } ?>
        <table id="myTable" class="tablesorter" style="margin-bottom: 0;">
            <thead>
                <tr style="height: 50px">
                    <th colspan="2" style="vertical-align: middle;" class="sorter-false">
                        <span style="float:left"><a href="admin_provas.php" style="color: white; font-size: 12px;">&nbsp;Voltar</a></span>
                        <span style="float:right"><a href="ajuda_prova.php" target="_blank" style="color: white; font-size: 12px;">Ajuda&nbsp;</a></span>
                        <span style="font-size: 28px;"><?= $nova?'Nova Prova':Html::e($prova->getNome()) ?></span> <br />
                    </th>
                </tr>
            </thead>
            <tbody>
                <?php if ($erroExclusao !== null) { ?>
                <tr>
                    <td colspan="2" id="exclusao-recusada" style="color: red; font-weight: bold;"><?= Html::e($erroExclusao) ?></td>
                </tr>
                <?php } ?>
                <?php if (!$nova && ($_GET['pontos'] ?? '') === 'calculando') { // The recalculation took longer than the page waits. ?>
                <tr>
                    <?php if (Recalculations::isOutdated($currentEventId, $prova->getProvaId())) { ?>
                    <td colspan="2" style="color: #a33c00; font-weight: bold;">As notas e a configuração estão salvas. Os pontos ainda estão sendo calculados e serão atualizados assim que o cálculo terminar, sem precisar clicar de novo. Para ver se já terminou, recarregue esta página.</td>
                    <?php } else { ?>
                    <td colspan="2" style="color: green; font-weight: bold;">O cálculo terminou: os pontos estão atualizados.</td>
                    <?php } ?>
                </tr>
                <?php } ?>
                <?php if ($erroJson !== null) { ?>
                <tr>
                    <td colspan="2" style="color: red; font-weight: bold;">Parâmetros não salvos: o JSON é inválido (<?= htmlspecialchars($erroJson) ?>). Corrija o texto abaixo e salve de novo.</td>
                </tr>
                <?php } ?>
                <?php if ($errosConfig) { ?>
                <tr>
                    <td colspan="2" style="color: red; font-weight: bold;">Parâmetros não salvos: há problemas nos grupos repetidos (<a href="ajuda_prova.php#grupos-repetidos" target="_blank">ajuda</a>). Corrija o texto abaixo e salve de novo.<ul>
                        <?php foreach ($errosConfig as $erro) { ?><li><?= Html::e($erro) ?></li><?php } ?>
                    </ul></td>
                </tr>
                <?php } ?>
                <?php if ($errosFormulas) { ?>
                <tr>
                    <td colspan="2" style="color: red; font-weight: bold;">Parâmetros não salvos: há problemas nas fórmulas. Corrija o texto abaixo e salve de novo.<ul>
                        <?php foreach ($errosFormulas as $erro) { ?><li><?= Html::e($erro) ?></li><?php } ?>
                    </ul></td>
                </tr>
                <?php } ?>
                <?php if ($erroPosicoes !== []) { ?>
                <tr>
                    <td colspan="2" style="color: red; font-weight: bold;">Parâmetros não salvos: erro em <code>posicoes</code> (veja a <a href="ajuda_prova.php#posicoes" target="_blank">ajuda</a>). Corrija o texto abaixo e salve de novo.<?php foreach ($erroPosicoes as $erro) { ?><br /><?= Html::e($erro) ?><?php } ?></td>
                </tr>
                <?php } ?>
                <tr>
                    <td>Evento</td>
                    <td><input style="width:700px;" type="text" name="evento_id" disabled value="<?= Html::field($currentEventId) ?>"/></td>
                </tr>
                <tr>
                    <td>ID Prova</td>
                    <td><input style="width:700px;" type="text" name="prova_id" maxlength="3" <?= $nova?'':'disabled' ?> value="<?= $nova?'':Html::field($prova->getProvaId()) ?>" /></td>
                </tr>
                <tr>
                    <td>Nome Prova</td>
                    <td><input style="width:700px;" type="text" name="nome" value="<?= $nova?'':Html::field($prova->getNome()) ?>" /></td>
                </tr>
                <tr>
                    <td rowspan="2">Parâmetros<br /><a href="ajuda_prova.php" target="_blank" style="font-size: 12px;">❓ Ajuda</a></td>
                    <td>
                        <?php if (!$nova) { ?>
                        <button type="button" class="bkBotao bkSelected" id="bkAtual" onclick="restoreAtual()">Código Atual</button><br/><br/>
                        
                        <strong>Backups Últimas Alterações:</strong>
                        <button type="button" class="bkBotao" id="bk-1" onclick="loadNumbered('-1')" <?= (!$bk1)?'disabled':'' ?>>-1</button>
                        <button type="button" class="bkBotao" id="bk-2" onclick="loadNumbered('-2')" <?= (!$bk2)?'disabled':'' ?>>-2</button>
                        <button type="button" class="bkBotao" id="bk-3" onclick="loadNumbered('-3')" <?= (!$bk3)?'disabled':'' ?>>-3</button>
                        <button type="button" class="bkBotao" id="bk-4" onclick="loadNumbered('-4')" <?= (!$bk4)?'disabled':'' ?>>-4</button>
                        <button type="button" class="bkBotao" id="bk-5" onclick="loadNumbered('-5')" <?= (!$bk5)?'disabled':'' ?>>-5</button><br/><br/>
                        
                        <strong>Backups Nomeados:</strong>
                        <select name="nomeado" id="nomeado" onchange="loadNamed()">
                            <option disabled selected value> -- selecione -- </option>
                            <?php
                                foreach($bkNomeados as $k=>$bk) {
                            ?>
                                <option value="<?= Html::field($k) ?>"><?= Html::e($k) ?></option>
                            <?php
                                }
                            ?>
                        </select>                        
                        <input type="submit" name="act" value="❌"/>
                        &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
                        <strong>Salvar Backup com Nome:</strong>
                        <input type="text" name="novoNomeadoNome" id="novoNomeadoNome" oninput="checkNovoNomeado()"/>
                        <input type="submit" name="act" value="💾" id="salvaNovoNomeado" disabled/>
                        <?php } ?>
                    </td>
                </tr>                
                <tr>
                    <td><textarea style="width:700px;min-height:600px;" name="params" id="params" <?= $nova?'':'oninput="resetStyles();"' ?>><?php
                        if ($erroJson !== null || $errosConfig || $errosFormulas || $erroPosicoes !== []) {
                            // Give back exactly what was typed, so the fix is one edit away
                            echo htmlspecialchars($_POST['params'] ?? '');
                        } else {
                            $params = $nova ? null : $prova->getParams();
                            echo $params === null ? '' : Html::field(json_encode($params, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                        }
                    ?></textarea></td>
                </tr>                
                <?php if (!$nova) { ?>
                <tr>
                    <td>Totais</td>
                    <td><textarea style="width:700px;min-height:200px;" disabled><?= Html::field(json_encode($prova->getTotals(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></textarea></td>
                </tr>
                <?php } ?>
            </tbody>
            <tfoot>
                <?php if (!$nova) { ?>
                <tr>
                    <td colspan="2"><input type="checkbox" checked name="refresh" value="1">Refresh Pontos ao salvar</input></td>
                </tr>                
                <tr>
                    <th style="height: 30px;" colspan="2"><input type="submit" name="act" value="Atualizar" />&nbsp;&nbsp;<input type="submit" name="act" value="Refresh Pontos" /></th>
                </tr>
                <tr >
                    <th style="height: 100px;" colspan="2">
                        <input id="deleteBtn" type="button" value="Deletar Prova" onclick="confirmDelete();"/>
                        <div id="deleteConfirmBtn" style="display:none">
                            <strong>Tem certeza que deseja apagar a prova? Essa operação não pode ser desfeita.</strong><br/><br/>
                            <input type="submit" name="act" value="Deletar Prova" style="background:red;color:white;"/>&nbsp;&nbsp;&nbsp;&nbsp;<input type="button" value="Cancelar" onclick="cancelDelete();"/>
                            </div>
                    </th>
                </tr>
                <?php } else { ?>
                <tr>
                    <th style="height: 30px;" colspan="2"><input type="submit" name="act" value="Salvar" />
                </tr>
                <?php } 

                    if (!$nova && isset($prova->getParams()->type) && $prova->getParams()->type == "tournament") {
                    
                ?>
                
                <tr>
                    <th style="height: 30px;" colspan="2"><a style="color:white;" href="torneio.php?id=<?= Html::e(rawurlencode($prova->getProvaId())) ?>" target="_blank">Administrar Chaveamento</a></th>
                </tr>
                <?php } ?>
            </tfoot>
        </table>
    </form>

    

    <script type="text/javascript">
        // Html::js, not plain json_encode: a name or value holding a closing script tag
        // would end this block. The backups were printed as stored, raw.
        const atual = <?= $nova?'[]':Html::js($prova->getParams()) ?>;
        const backs = <?= (!$nova && $prova->getParamsBackup())?Html::js(json_decode($prova->getParamsBackup()) ?? new \stdClass()):'{}' ?>;

        const paramsEl = document.getElementById("params");
        const selectEl = document.getElementById("nomeado");

        const novoNomeadoNome = document.getElementById("novoNomeadoNome");
        const novoNomeadoBtn = document.getElementById("salvaNovoNomeado");

        function resetStyles() {
            let els = document.querySelectorAll(".bkBotao")
            
            els.forEach((e) => {
                e.classList.remove('bkSelected');
            })
            
            selectEl.classList.remove('bkSelected');

        }
        
        function loadNumbered(i) {
            if (backs[i]) {
                resetStyles()
                paramsEl.value = JSON.stringify(backs[i], null, 2);           
                document.getElementById('bk'+i).classList.add('bkSelected');                
            }
        }

        function loadNamed() {
            try {
                if (backs[selectEl.value]) {
                    resetStyles()
                    paramsEl.value = JSON.stringify(backs[selectEl.value], null, 2);
                    selectEl.classList.add('bkSelected');
                }                
            } catch (e) {

            }            
        }

        function restoreAtual() {
            resetStyles()
            paramsEl.value = JSON.stringify(atual, null, 2);
            document.getElementById("bkAtual").classList.add('bkSelected');
        }

        function checkNovoNomeado() {
            if (novoNomeadoNome.value != '' && !backs[novoNomeadoNome.value]) {
                novoNomeadoBtn.disabled = false;
            } else {
                novoNomeadoBtn.disabled = true;
            }
        }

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