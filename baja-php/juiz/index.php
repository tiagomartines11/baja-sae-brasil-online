<?php
namespace Baja\Juiz;

use Baja\Evento\EventoDoPedido;
use Baja\Model\EventoQuery;
use Baja\Rbac\Authorization;
use Baja\Session;
use Baja\Site\Html;
use Baja\Url;

// Anyone holding any active grant in this event (on it, one of its provas
// or queues) or above it. What they then see depends on what they hold.
if (!Inicio::podeAbrir(Session::getCurrentUser(), Authorization::currentEventId())) {
    die(Authorization::REFUSAL);
}

Template::printHeader("Início");

echo '<div style="max-width: 400px; margin: 0 auto"><table class="tablesorter">
        <thead>
            <tr class="tablesorter-ignoreRow"> 
                <th class="sorter-false">
                    <span style="float:left; width:30%; ; text-align:left; line-height:40px">
					    <img src="img/baja_grande.png" class="logo">
                    </span>
                    <span style="float:right; height:30%; text-align:right">
                        <img src="img/sae.png" class="logo" width="200px">
                    </span>
                </th>
            </tr>	
            <tr class="tablesorter-ignoreRow" style="height: 40px;">
                <th class="sorter-false" style="line-height: 22px;">'.Html::e(EventoQuery::getCurrentEvent()->getNome()).'<br />Entrada de Dados</th>
            </tr>
        </thead>
        <tr></tr>
        ';

// Which links, and for whom: Baja\Juiz\Inicio, shared with the app's Início.
$gestao = '';
foreach (Inicio::itens(Session::getCurrentUser(), Authorization::currentEventId()) as $item) {
    // Relative, so the event in the address (/26SU/) stays.
    if ($item['grupo'] === Inicio::GESTAO) {
        $gestao .= '<a href="' . Html::e($item['pagina']) . '" style="color: white;">' . Html::e($item['nome']) . '</a>&emsp;&emsp;&middot;&emsp;&emsp;';
    } else {
        echo '<tr style="height: 40px"><td><a href="' . Html::e($item['pagina']) . '">' . Html::e($item['nome']) . '</a></td></tr>';
    }
}

echo '
<tfoot>
<tr>
    <th style="height: 20px; font-size: 100%;">
        '.$gestao.'
        <a href="login.php?act=logout" style="color: white;">Logout</a>
    </th>
</tr>
<tr>
    <th style="height: 20px; font-size: 100%;">
        <a href="'.Html::e(Url::subdomain('resultados', EventoDoPedido::caminho('index_juiz.php'))).'" style="color: white;">Resultados</a>
    </th>
</tr>
</tfoot>';
echo '</table></div>';

Template::printFooter();
