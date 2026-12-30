<?php
namespace Baja\Juiz;

use Baja\Auth\Csrf;
use Baja\Model\EquipeQuery;
use Baja\Model\EventoQuery;
use Baja\Model\ProvaQuery;
use Baja\Notas\SaveOutcome;
use Baja\Session;
use Baja\Site\Html;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;

if (!isset($_REQUEST['p'])) { header("Location: index.php"); exit; }

$_page = $_REQUEST['p'];

Authorization::require(Permission::PROVA_ENTER_SCORES, Authorization::prova($_page));

$currentEventId = EventoQuery::getCurrentEvent()->getEventoId();
$equipes = EquipeQuery::create()->filterByEventoId($currentEventId)->filterByPresente(true)->find();

$prova = ProvaQuery::create()->filterByEventoId($currentEventId)->findOneByProvaId($_page);

Template::printHeader($prova->getNome(), false);
echo EndedEvent::hideButtons();

echo '
<table class="tablesorter-blue" style="margin: 0 auto; width: 250px; border: solid 2px black; border-collapse: collapse">
    <thead>
    <tr>
        <th colspan="2" style="border: solid 2px black; padding-bottom: 20px;" class="sorter-false">
        <span style="font-size: 28px; line-height: 34px;">'.Html::e($prova->getNome()).'</span> <br />
        </th>
        </tr>
        <form action="save_rolling_entry.php?p='.Html::e(rawurlencode((string)$_page)).'" method="POST" data-salvar-nota="lista">
        '.Csrf::field().'
    </thead>';

// Set by save_rolling_entry.php when it refused to save what this form sent.
$recusa ??= null;
$fields = $prova->getParamsInputs();
echo RefusedSave::banner($recusa, $fields);
$typedTeam = $recusa !== null ? EntryValidator::typedValue($_POST, 'team') : null;

echo '
    <tr>
    <td><label for="team">Equipe</label></td>
    <td><select style="width: 100%; font: 20px/20px \'Trebuchet MS\', Arial , Sans-serif; border: 0; margin: 0; padding: 0" name="team"><option value="" />';

foreach ($equipes as $e) {
    echo '<option value="'.Html::field($e->getEquipeId()).'"'.((string)$e->getEquipeId() === $typedTeam ? ' selected' : '').'>'.Html::e($e->getEquipeId()).'</option>';
}
echo '</select></td></tr>';

foreach ($fields as $k=>$field) {
    // Nothing was saved: show what the judge typed.
    $value = $recusa !== null ? EntryValidator::typedValue($_POST, $field->getCode()) : null;
    echo '<tr '.(($field->getPass() == 1 && (isset($fields[$k+1]) && $fields[$k+1]->getPass() == 2)) ? 'style="border-bottom: solid 2px black;' : '').' ">'. $field->printSelf($value) . '</tr>';
}

?>
    <tfoot>
    <tr style="border: solid 2px black; height: 60px">
        <th colspan="2">
            <input type="submit" name="submit" id="submit1" value="Salvar" disabled /><span class="cria-no-evento">&nbsp;&nbsp;&nbsp;OU&nbsp;&nbsp;&nbsp;</span> <input type="submit" name="submit" id="submit2" value="Salvar e Avançar" disabled /></th>
    </tr>
    <tr>
        <th colspan="2">
            <a href="index.php" style="color: white; font-size: 12px;">&nbsp;Voltar</a></th>
    </tr>
    </tfoot>
    </form>
    </table>
    <script type="text/javascript">
        (function( $ ){
            $.fn.computeDisable = function() {
                this.each(function(i) {
                    var t = $(this);
                    t.prop('disabled', !!(t.prop('xor-disabled') || t.prop('group-disabled') || t.prop('filter-disabled')))
                });
                return this;
            };
        })( jQuery );

        $('[data-xor="A"],[data-xor="B"]').on('input',function(e){
            var xorFields = $('[data-xor="' + $(this).attr('data-xor') + '"]');
            var notFilled = xorFields.filter(function () {
                return $(this).val() == "";
            });
            notFilled.prop('xor-disabled', notFilled.length != xorFields.length).computeDisable();
        }).trigger('input');

        $('[data-filter]').on('input',function(e){
            var filterFields = $(this).attr('data-filter').split(",");
            var completed = $.isNumeric($(this).val()) ? parseInt($(this).val()) : -1;
            for (var f = 0; f < filterFields.length; f++) {
                for (var i = 1; i <= 3; i++) {
                    $("input#"+filterFields[f]+i+"").prop('filter-disabled', i > completed).computeDisable();
                }
            }
        }).trigger('input');

        $('[data-group=1],[data-group=2]').on('input',function(e){
            var group = $(this).attr('data-group');
            var emptyGroup = $('[data-group='+group+']').filter(function() { return $(this).val() == "" && $(this).prop('disabled') == false; });
            $("#submit1,#submit2").prop('disabled', emptyGroup.length > 0)
            if (group == 1) $('[data-group=2]').prop('group-disabled', emptyGroup.length > 0).computeDisable();
        }).trigger('input');

        $("#submit1,#submit2").prop('disabled', <?= $recusa !== null && $recusa->status !== SaveOutcome::INVALID ? 'false' : 'true' ?>)
    </script>

    <?php
// Keeps what was typed when no good answer comes back.
echo SaveAnswer::script();
Template::printFooter();