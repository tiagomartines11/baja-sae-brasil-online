<?php
namespace Baja\Juiz;

use Baja\Contagem\Access\ContagemAccess;
use Baja\Contagem\Review\Pagina;
use Baja\Contagem\Review\TrackChange;
use Baja\Evento\EventLock;

// Review screen. This file is only the shell: everything on it is drawn by
// the modules in /js/contagem/revisao*.js from what contagem_estado.php answers.

$prova = Pagina::provaOrRedirect();
ContagemAccess::requireController($prova);

$h = [Pagina::class, 'h'];
$simulationIsOn = Pagina::simulationBanner($prova) !== '';
$eventHasEnded = EventLock::isLocked((string) $prova->getEventoId());
$presetIsApplied = Pagina::testPresetBanner($prova) !== '';

// /js/ is cached for 30 days. The entry module gets a version in its URL,
// but the modules it imports are named inside the files, so the import map
// below points each of them at a versioned URL too.
$moduleDirectory = dirname(__DIR__) . '/default/js/contagem';
$importMap = [];
foreach (glob($moduleDirectory . '/revisao*.js') ?: [] as $moduleFile) {
    $url = '/js/contagem/' . basename($moduleFile);
    $importMap[$url] = $url . '?v=' . filemtime($moduleFile);
}
$entryModule = $importMap['/js/contagem/revisao.js'] ?? '/js/contagem/revisao.js';
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="google" content="notranslate">
    <link rel="icon" href="img/baja.png" type="image/png">
    <title>Revisão - <?= $h($prova->getNome()) ?></title>
    <?= \Baja\Auth\ForumResume::keepAliveTag() ?>
    <?= Pagina::stylesheetTag() ?>
    <script type="importmap"><?= json_encode(['imports' => (object) $importMap], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
</head>
<body class="revisao"
      data-prova="<?= $h($prova->getProvaId()) ?>"
      data-csrf="<?= $h(Pagina::csrfToken($prova)) ?>"
      data-usuario="<?= $h(Pagina::username()) ?>">
<?= \Baja\Evento\TestMark::band() ?>

<?php // Phone only. One line of fixed height; a tap opens #situacao, which has everything that does not fit in it. ?>
<button type="button" class="revisao-tira" id="tira" aria-expanded="false" aria-controls="situacao">
    <span class="tira-texto" id="tira-texto"></span>
    <span class="tira-info" id="tira-info" aria-hidden="true">ⓘ</span>
    <span class="so-leitor">Situação da corrida, avisos e outras páginas</span>
</button>

<?php // On a computer this wrapper has no box of its own (display: contents): the page is laid out as if it were not here. ?>
<div class="revisao-situacao" id="situacao">
<?= Pagina::navigation($prova, 'Revisão') ?>

<?php // While the event is over; kept in step with the server, as an event may be reopened. ?>
<p class="contagem-aviso<?= $eventHasEnded ? '' : ' oculto' ?>" id="faixa-evento-terminado" role="status"><?= $h(Pagina::ENDED_EVENT_NOTICE) ?></p>
<?php // Permanent while the prova accepts simulated entries; the script keeps it in step with the setting. ?>
<p class="contagem-simulacao<?= $simulationIsOn ? '' : ' oculto' ?>" id="faixa-simulacao" role="alert">
    <strong>SIMULAÇÃO</strong> Esta prova aceita passagens simuladas. Desligue "Permitir simulação" em Fontes e configurações antes da corrida de verdade.
</p>
<?php // Permanent while the test preset is applied; kept in step with the server like the one above. ?>
<p class="contagem-simulacao contagem-predefinicao<?= $presetIsApplied ? '' : ' oculto' ?>" id="faixa-predefinicao" role="alert">
    <strong>PREDEFINIÇÃO DE TESTE APLICADA</strong> Os tempos da contagem estão ajustados para um ensaio e NÃO são os da corrida de verdade.
    Antes da corrida, use "Restaurar valores salvos" em Fontes e configurações.
</p>
<header class="revisao-barra" id="barra-estado" aria-live="polite"></header>
<?php // Publishing off or points that look wrong, in full; the bar has the short red pill. ?>
<div class="revisao-aviso oculto" id="aviso-pontuacao" role="alert"></div>
<?php // Filled by the script when the recalculation had to correct a published count. ?>
<div class="revisao-aviso oculto" id="aviso-reconciliacao" role="alert"></div>
<?php // Filled by the script when an ended event's published values differ from the count. ?>
<div class="revisao-aviso oculto" id="aviso-diferencas" role="alert"></div>
<?php // Shown by the script when nearly all the cars became late together. The answers are plain forms to race control,
      // which shows the best laps that would change before a track change is stored, and comes back here. ?>
<div class="revisao-aviso aviso-pista oculto" id="aviso-pista" role="alert">
    <strong id="aviso-pista-texto"></strong>
    <span class="respostas-pista" id="aviso-pista-respostas"><?= TrackChange::answerForms(
        'contagem_controle.php?p=' . rawurlencode($prova->getProvaId()), Pagina::csrfField($prova), TrackChange::PAGINA_REVISAO, null
    ) ?></span>
</div>
<div class="revisao-aviso oculto" id="aviso-conexao" role="alert"></div>
<div class="revisao-aviso oculto" id="aviso-mensagem" role="status"></div>
</div>

<?php // Phone only: the most important of the notices above, in a line that is always there, so that none of them pushes the page down. ?>
<div class="revisao-recado" id="recado" role="status"></div>

<nav class="revisao-abas" id="abas">
    <button type="button" data-aba="fila" class="ativa">Alertas <span id="contagem-aba"></span></button>
    <button type="button" data-aba="alerta">Detalhe</button>
    <button type="button" data-aba="tabela">Carros</button>
    <?php // Race control is a page of its own; it is not repeated here. ?>
    <a href="contagem_controle.php?p=<?= $h(rawurlencode($prova->getProvaId())) ?>">Corrida</a>
</nav>

<main class="revisao-zonas" data-aba-ativa="fila">
    <?php // Always on screen, on every tab: it follows the race, and a flag or a car scrolls it to what was picked. ?>
    <section class="revisao-zona zona-linha" data-zona="linha" aria-labelledby="linha-titulo">
        <div class="linha-cabecalho">
            <h2 id="linha-titulo">Linha do tempo</h2>
            <span class="linha-situacao" id="linha-situacao"></span>
            <span class="linha-aviso" id="linha-aviso" role="status"></span>
            <button type="button" class="linha-botao" id="linha-so-carro" aria-pressed="true" hidden>Só o carro</button>
            <button type="button" class="linha-botao" id="linha-agora" aria-pressed="true">Agora</button>
        </div>
        <div class="linha-corpo">
            <div class="raias linha-raias" id="linha-raias"></div>
            <div class="linha-extras" id="linha-extras"></div>
        </div>
        <?php // Sample chips drawn by revisao-legenda.js with the lanes' own classes; each one's explanation is its tooltip (or a tap). ?>
        <details class="linha-legenda" id="linha-legenda">
            <summary title="Clique em um registro da linha do tempo para agir sobre ele">Legenda</summary>
            <div class="legenda-itens" id="legenda-itens"></div>
            <p class="legenda-explicacao" id="legenda-explicacao" role="status" hidden></p>
        </details>
    </section>

    <section class="revisao-zona zona-fila" data-zona="fila">
        <h2>Alertas <span id="contagem-alertas"></span></h2>
        <?php // Phone only, as every .linha-parada: the list waits for a tap here before it changes (revisao-parada.js). ?>
        <div class="linha-parada" id="fila-parada"></div>
        <ul class="fila" id="fila-abertos"></ul>
        <details id="resolvidos">
            <summary>Resolvidos automaticamente <span id="contagem-resolvidos"></span></summary>
            <ul class="fila" id="fila-resolvidos"></ul>
        </details>
    </section>

    <section class="revisao-zona zona-alerta" data-zona="alerta">
        <div id="painel-detalhe">
            <p class="vazio">Escolha um alerta na fila, um carro na tabela ou um registro na linha do tempo.</p>
        </div>
    </section>

    <section class="revisao-zona zona-tabela" data-zona="tabela">
        <h2>Carros</h2>
        <div class="linha-parada" id="carros-parados"></div>
        <div class="rolagem"><table class="carros" id="tabela-carros"></table></div>

        <h2>Fontes</h2>
        <div id="estatisticas-fontes"></div>

        <h2>Histórico de decisões <span class="historico-resumo" id="historico-resumo" aria-live="polite"></span></h2>
        <?php // In the markup, not drawn by the script: the screen is redrawn every second and the filters must not flicker or lose what is typed. ?>
        <form class="historico-filtros" id="historico-filtros" role="search" aria-label="Filtrar o histórico de decisões">
            <label>Carro <input type="number" name="carro" min="0" step="1" inputmode="numeric" class="campo-carro" list="carros-validos"></label>
            <label>Contador <select name="fonte"><option value="">todos</option></select></label>
            <label>Quem <select name="quem"><option value="">todos</option></select></label>
            <label>Tipo <select name="tipo"><option value="">todos</option></select></label>
            <label class="so-em-vigor"><input type="checkbox" name="soEmVigor"> Só em vigor</label>
            <button type="button" name="limpar" disabled>Limpar filtros</button>
        </form>
        <div class="linha-parada" id="historico-parado"></div>
        <div class="rolagem historico-rolagem"><table class="historico" id="tabela-historico"></table></div>
        <div id="historico-aviso"></div>
    </section>
</main>

<?php // Phone only: the decision buttons of the open flag, always in the same place, and a line that says what they are about. ?>
<footer class="revisao-rodape" id="rodape-detalhe">
    <div class="rodape-linha" id="rodape-linha" role="status"></div>
    <div id="barra-decisao"></div>
</footer>
<?php // Phone only: what the mouse reads in a tooltip, after a tap (revisao-dica.js). ?>
<div class="dica-toque" id="dica" role="status" hidden></div>

<noscript><p class="contagem-erro">A tela de revisão precisa de JavaScript.</p></noscript>
<script type="module" src="<?= $h($entryModule) ?>"></script>
</body>
</html>
