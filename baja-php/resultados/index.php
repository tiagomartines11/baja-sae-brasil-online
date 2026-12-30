<?php
use Baja\Model\EventoQuery;
use Baja\Model\ResultadoQuery;
use Baja\Results\EventStatus;
use Baja\Results\ResultsConfig;
use Baja\Session;
use Baja\Site\CachePolicy;
use Baja\Site\ResultsInTheApp;
use Baja\Site\Template;

// The old site's menu, for judges who have something to open in it: the event
// hides a result that they may see (prova.php). Any other judge goes to the app
// (docs/results-address.md). index_juiz.php, the judge area's "Resultados" link,
// is this page too.
//
// Without the forum session it is the public's old front page. nginx sends the
// public to the app, so nobody opens it; but a release changes the PHP some
// minutes before nginx, and visitors need a page meanwhile.
$evento = EventoQuery::getCurrentEvent();
CachePolicy::send($evento);

if (CachePolicy::hasSession()) {
    $opensSomething = false;
    $username = Session::getCurrentUserOrNull()?->getUsername();
    foreach (ResultadoQuery::create()->findByEventoId($evento->getEventoId()) as $resultado) {
        $config = ResultsConfig::fromColunas($resultado->getColunas());
        // $_DEV_MODE: src/bootstrap.php.
        if (ResultsInTheApp::oldPageShowsMore(EventStatus::of($evento), $config, $username, $_DEV_MODE)) {
            $opensSomething = true;
            break;
        }
    }
    if (!$opensSomething) {
        ResultsInTheApp::redirect(ResultsInTheApp::address($evento->getEventoId()));
    }
}

Template::printHeader("");
Template::printFooter();
