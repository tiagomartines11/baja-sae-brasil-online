<?php
namespace Baja\Juiz;

use Baja\Auth\Csrf;
use Baja\Configuracao\ConfigKind;
use Baja\Configuracao\FormulaRules;
use Baja\Repeat\RepeatedColumns;
use Baja\Model\EventoQuery;
use Baja\Model\LogQuery;
use Baja\Model\ResultadoQuery;
use Baja\Model\Resultado;
use Baja\Posicoes\EventGraph;
use Baja\Posicoes\PosicoesRules;
use Baja\Posicoes\Recalculation;
use Baja\Session;
use Baja\Site\Html;
use DateTimeZone;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;

if (!isset($_REQUEST['id']) && !isset($_REQUEST['novo'])) { header("Location: admin_resultados.php"); exit; }

$_page = @$_REQUEST['id'];

Authorization::require(Permission::RESULTADO_EDIT, Authorization::currentEvent());

// Every act changes something: no act runs without the form's token, which
// also refuses a GET link carrying one (Baja\Auth\Csrf).
if (isset($_REQUEST['act'])) Csrf::enforce();
EndedEvent::refuse(isset($_REQUEST['act']));

$currentEventId = EventoQuery::getCurrentEvent()->getEventoId();

$novo = false;

// Set when the submitted columns are not valid JSON: nothing is saved and
// the form is shown again with the text as typed and this message.
$erroJson = null;
// The same for valid JSON whose repeated columns are wrong (BAJAAPP-103,
// Baja\Repeat\RepeatedColumns): one message per problem.
$errosConfig = [];

// Set when saving would break a prova's "posicoes" (a cycle, or a resultado
// that provas take positions from losing its "pos"; Baja\Posicoes\PosicoesRules):
// nothing is saved either, and the form is shown again the same way.
$erroPosicoes = [];

// Set when a formula cannot be read or a name is reserved
// (Baja\Configuracao\FormulaRules): not saved either, one message per problem.
$errosFormulas = [];

if (isset($_REQUEST['novo']) && $_REQUEST['novo']=='true') {
    $novo = true;

    if (@$_REQUEST['act'] == 'Salvar') {
        if (!isset($_POST['resultado_id']) || !isset($_POST['nome']) || !isset($_POST['inputs']) || !isset($_POST['colunas']) || $_POST['resultado_id'] == '' || $_POST['nome'] == '' || $_POST['inputs'] == '' || $_POST['colunas'] == '') {
            header("Location: resultado.php?novo=true"); exit;
        } else {
            $resultado = ResultadoQuery::create()->filterByEventoId($currentEventId)->findOneByResultadoId($_POST['resultado_id']);
            if ($resultado) { header("Location: resultado.php?id=".$_POST['resultado_id']); exit; }

            $colunas = ConfigJson::decodificar($_POST['colunas']);
            $inputs = explode(",",str_replace(" ","",$_POST['inputs'] ?? ''));
            if (!$colunas->valido()) {
                $erroJson = $colunas->erro;
            } else if ($errosConfig = RepeatedColumns::errors($colunas->valor)) {
                // Not saved; shown below.
            } else if ($errosFormulas = FormulaRules::newErrors(ConfigKind::Resultado, $colunas->valor, null)) {
                // Not saved; shown below.
            } else if (($erroPosicoes = PosicoesRules::errorsForResultado(EventGraph::load($currentEventId), $_POST['resultado_id'], $inputs, $colunas->valor)) !== []) {
                // Not saved: the errors are shown with the form below.
            } else {
                $resultado = new Resultado();
                $resultado->setEventoId($currentEventId);
                $resultado->setResultadoId($_POST['resultado_id']);
                $resultado->setNome($_POST['nome']);
                $resultado->setInputs($inputs);
                $resultado->setColunas($colunas->valor);
                $resultado->save();
                Recalculation::afterResultadoChanged($currentEventId, $_POST['resultado_id']);

                header("Location: admin_resultados.php"); exit;
            }
        }
    }

} else {

    $resultado = ResultadoQuery::create()->filterByEventoId($currentEventId)->findOneByResultadoId($_page);
    if (!$resultado) { header("Location: admin_resultados.php"); exit; }

    $backups = @json_decode($resultado->getColunasBackup(), true);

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
            $resultado->setColunasBackup(json_encode($backups));
            $resultado->save();
        }
        header("Location: resultado.php?id=".$_page); exit;
    }

    if (@$_REQUEST['act'] == '💾') {
        $colunas = ConfigJson::decodificar($_POST['colunas'] ?? '');
        if (!$colunas->valido()) {
            $erroJson = $colunas->erro;
        } else {
            if (isset($_POST['colunas']) && $_POST['colunas'] != '' && isset($_POST['novoNomeadoNome']) && $_POST['novoNomeadoNome'] != '') {
                $backups[$_POST['novoNomeadoNome']] = $colunas->valor;
                $resultado->setColunasBackup(json_encode($backups));
                $resultado->save();
            }
            header("Location: resultado.php?id=".$_page); exit;
        }
    }

    $bk1 = @$backups['-1'];
    $bk2 = @$backups['-2'];
    $bk3 = @$backups['-3'];
    $bk4 = @$backups['-4'];
    $bk5 = @$backups['-5'];

    if (@$_REQUEST['act'] == 'Atualizar') {
        $colunas = ConfigJson::decodificar($_POST['colunas'] ?? '');
        $inputs = explode(",",str_replace(" ","",$_POST['inputs'] ?? ''));
        if (!$colunas->valido()) {
            $erroJson = $colunas->erro;
        } else if ($errosConfig = RepeatedColumns::errors($colunas->valor)) {
            // Not saved; shown below.
        } else if ($errosFormulas = FormulaRules::newErrors(ConfigKind::Resultado, $colunas->valor, $resultado->getColunas())) {
            // Not saved; shown below.
        } else if (($erroPosicoes = PosicoesRules::errorsForResultado(EventGraph::load($currentEventId), $resultado->getResultadoId(), $inputs, $colunas->valor)) !== []) {
            // Not saved: the errors are shown with the form below.
        } else {
            if ($resultado->getColunas() != $colunas->valor) {
                $backups['-5'] = $bk4;
                $backups['-4'] = $bk3;
                $backups['-3'] = $bk2;
                $backups['-2'] = $bk1;
                $backups['-1'] = $resultado->getColunas();
                $resultado->setColunasBackup(json_encode($backups));
            }
            $resultado->setNome($_POST['nome']);
            $resultado->setInputs($inputs);
            $resultado->setColunas($colunas->valor);
            $resultado->save();
            // Provas that take a position from it: its ranking may have changed.
            Recalculation::afterResultadoChanged($currentEventId, $resultado->getResultadoId());

            header("Location: resultado.php?id=".$_page); exit;
        }
    }

    if (@$_REQUEST['act'] == 'Deletar Resultado') {
        $resultado->delete();
        Recalculation::afterResultadoChanged($currentEventId, $_page);
        header("Location: admin_resultados.php"); exit;
    }
}

Template::printHeader("Detalhes de Resultado", false);
echo EndedEvent::hideButtons();



?>
<div style="max-width: 1000px; margin: 0 auto; height:100vh;">
<?php if ($novo) { ?>
    <form action="resultado.php?novo=true" method="POST">
        <?= Csrf::field() ?>
<?php } else { ?>
    <form action="resultado.php?id=<?= Html::e(rawurlencode($resultado->getResultadoId())) ?>" method="POST">
        <?= Csrf::field() ?>
<?php } ?>    
        <table id="myTable" class="tablesorter" style="margin-bottom: 0;">
            <thead>
                <tr style="height: 50px">
                    <th colspan="2" style="vertical-align: middle;" class="sorter-false">
                        <span style="float:left"><a href="admin_resultados.php" style="color: white; font-size: 12px;">&nbsp;Voltar</a></span>
                        <span style="float:right"><a href="ajuda_resultado.php" target="_blank" style="color: white; font-size: 12px;">Ajuda&nbsp;</a></span>
                        <span style="font-size: 28px;"><?= $novo?'Novo Resultado':Html::e($resultado->getNome()); ?></span> <br />
                    </th>
                </tr>
            </thead>
            <tbody>
                <?php if ($erroJson !== null) { ?>
                <tr>
                    <td colspan="2" style="color: red; font-weight: bold;">Colunas não salvas: o JSON é inválido (<?= htmlspecialchars($erroJson) ?>). Corrija o texto abaixo e salve de novo.</td>
                </tr>
                <?php } ?>
                <?php if ($errosConfig) { ?>
                <tr>
                    <td colspan="2" style="color: red; font-weight: bold;">Colunas não salvas: há problemas nas colunas repetidas (<a href="ajuda_resultado.php#colunas-repetidas" target="_blank">ajuda</a>). Corrija o texto abaixo e salve de novo.<ul>
                        <?php foreach ($errosConfig as $erro) { ?><li><?= Html::e($erro) ?></li><?php } ?>
                    </ul></td>
                </tr>
                <?php } ?>
                <?php if ($errosFormulas) { ?>
                <tr>
                    <td colspan="2" style="color: red; font-weight: bold;">Colunas não salvas: há problemas nas fórmulas. Corrija o texto abaixo e salve de novo.<ul>
                        <?php foreach ($errosFormulas as $erro) { ?><li><?= Html::e($erro) ?></li><?php } ?>
                    </ul></td>
                </tr>
                <?php } ?>
                <?php if ($erroPosicoes !== []) { ?>
                <tr>
                    <td colspan="2" style="color: red; font-weight: bold;">Resultado não salvo: provas usam a posição dele em <code>posicoes</code> (veja a <a href="ajuda_prova.php#posicoes" target="_blank">ajuda</a>). Corrija e salve de novo.<?php foreach ($erroPosicoes as $erro) { ?><br /><?= Html::e($erro) ?><?php } ?></td>
                </tr>
                <?php } ?>
                <tr>
                    <td>Evento</td>
                    <td><input style="width:700px;" type="text" name="evento_id" disabled value="<?= Html::field($currentEventId) ?>"/></td>
                </tr>
                <tr>
                    <td>ID Resultado</td>
                    <td><input style="width:700px;" type="text" name="resultado_id" <?= $novo?'':'disabled' ?> value="<?= $novo?'':Html::field($resultado->getResultadoId()) ?>" /></td>
                </tr>
                <tr>
                    <td>Título Resultado</td>
                    <td><input style="width:700px;" type="text" name="nome" value="<?= $novo?'':Html::field($resultado->getNome()) ?>" /></td>
                </tr>
                <tr>
                    <td>Inputs<br /><a href="ajuda_resultado.php#inputs" target="_blank" style="font-size: 12px;">❓ Ajuda</a></td>
                    <td><input style="width:700px;" type="text" name="inputs" value="<?= $erroPosicoes !== [] ? Html::field($_POST['inputs'] ?? '') : ($novo?'':Html::field(implode(", ",$resultado->getInputs()))) ?>" /></td>
                </tr>
                <tr>
                    <td rowspan="2">Colunas<br /><a href="ajuda_resultado.php#colunas" target="_blank" style="font-size: 12px;">❓ Ajuda</a></td>
                    <td>
                        <?php if (!$novo) { ?>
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
                <td><textarea style="width:700px;min-height:600px;" name="colunas" id="colunas" <?= $novo?'':'oninput="resetStyles();"' ?>><?php
                    if ($erroJson !== null || $errosConfig || $errosFormulas || $erroPosicoes !== []) {
                        // Give back exactly what was typed, so the fix is one edit away
                        echo htmlspecialchars($_POST['colunas'] ?? '');
                    } else {
                        $colunas = $novo ? null : $resultado->getColunas();
                        echo $colunas === null ? '' : Html::field(json_encode($colunas, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    }
                ?></textarea></td>
                </tr>
            </tbody>
            <tfoot>
                <?php if (!$novo) { ?>
                <tr>
                    <th style="height: 30px;" colspan="2"><input type="submit" name="act" value="Atualizar" />
                </tr>
                <tr >
                    <th style="height: 100px;" colspan="2">
                        <input id="deleteBtn" type="button" value="Deletar Resultado" onclick="confirmDelete();"/>
                        <div id="deleteConfirmBtn" style="display:none">
                            <strong>Tem certeza que deseja apagar o resultado? Essa operação não pode ser desfeita.</strong><br/><br/>
                            <input type="submit" name="act" value="Deletar Resultado" style="background:red;color:white;"/>&nbsp;&nbsp;&nbsp;&nbsp;<input type="button" value="Cancelar" onclick="cancelDelete();"/>
                        </div>
                    </th>
                </tr>
                <?php } else { ?>
                <tr>
                    <th style="height: 30px;" colspan="2"><input type="submit" name="act" value="Salvar" />
                </tr>
                <?php } ?>
            </tfoot>
        </table>
    </form>

    <script type="text/javascript">
        // Html::js, not plain json_encode: a header or name holding a closing script tag
        // would end this block. The backups were printed as stored, raw.
        const atual = <?= $novo?'[]':Html::js($resultado->getColunas()) ?>;
        const backs = <?= (!$novo && $resultado->getColunasBackup())?Html::js(json_decode($resultado->getColunasBackup()) ?? new \stdClass()):'{}' ?>;

        const colunasEl = document.getElementById("colunas");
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
                colunasEl.value = JSON.stringify(backs[i], null, 2);           
                document.getElementById('bk'+i).classList.add('bkSelected');                
            }
        }

        function loadNamed() {
            try {
                if (backs[selectEl.value]) {
                    resetStyles()
                    colunasEl.value = JSON.stringify(backs[selectEl.value], null, 2);
                    selectEl.classList.add('bkSelected');
                }                
            } catch (e) {

            }            
        }

        function restoreAtual() {
            resetStyles()
            colunasEl.value = JSON.stringify(atual, null, 2);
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