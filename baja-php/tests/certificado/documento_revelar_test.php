<?php
/**
 * Seeing a full document number on the staff pages, and fixing a name
 * straight from a report (BAJAAPP-104, addendum 4 and its clarification).
 *
 * Two problems these tests hold fixed:
 *
 * 1. The staff pages printed a document number twice and let the screen
 *    width pick: full on a desktop, masked on a phone, with no way to see the
 *    full number on a phone at all. Now it is masked by default on every
 *    screen, and "mostrar" (a <details> element, so it works without
 *    JavaScript) reveals it, with a copy button for browsers that run
 *    JavaScript.
 *
 * 2. "Corrigir um nome" on a report opened an empty page, so staff had to
 *    copy the document over by hand. Now the link carries the report's
 *    protocol — never the CPF, because a URL ends up in logs, the browser
 *    history and Referer headers — and the name page reads the document from
 *    the report on the server.
 *
 * CPFs come from synthetic_cpf() (lib.php): never a real one.
 */

use Baja\Certificado\Documento;
use Baja\Certificado\Insercao\DocumentoMascarado;
use Baja\Certificado\Requerimento\Caso;
use Baja\Certificado\Token;
use Baja\Model\CertificadoRequerimento;
use Baja\Model\CertificadoRequerimentoQuery;
use Baja\Model\EventoQuery;
use Baja\Model\Participante;
use Baja\Model\ParticipanteQuery;
use Propel\Runtime\ActiveQuery\Criteria;

T::group('documento_revelar');

/**
 * The HTML with every <details>…</details> block taken out: what a reader
 * sees before tapping anything. The full number must not be in it.
 */
$foraDosDetalhes = static fn (string $html): string => (string) preg_replace('#<details\b.*?</details>#s', '', $html);

// --- the component on its own -----------------------------------------------------

$cpf  = synthetic_cpf('246813579');
$html = DocumentoMascarado::html($cpf);

T::ok('the number is in a <details> element, which opens with a tap and needs no JavaScript',
    str_starts_with($html, '<details class="doc">'));
T::ok('closed by default (no "open" attribute)', !str_contains($html, '<details class="doc" open'));
T::ok('what shows before the tap is the masked number', str_contains($html, '<summary><span class="doc-mascarado">' . Documento::mascarar($cpf) . '</span>'));
T::ok('next to the word "mostrar"', str_contains($html, '<span class="doc-mostrar">mostrar</span>'));
T::ok('the full number is inside, for when it is opened', str_contains($html, '<span class="doc-completo">' . $cpf . '</span>'));
T::ok('the copy button starts hidden, so with JavaScript off it never shows up doing nothing',
    str_contains($html, 'class="doc-copiar" data-copiar="' . $cpf . '" hidden>copiar</button>'));
T::same('', $foraDosDetalhes($html), 'nothing of it is outside the <details>');
T::same('<span class="doc">123</span>', DocumentoMascarado::html('123'), 'a value too short to mask is shown as it is');

if (!test_db_available()) {
    T::skip('page tests', 'BAJA_TEST_DB is not 1');
    return;
}

$evento = EventoQuery::create()->findOne();
if ($evento === null) {
    T::skip('page tests', 'no events');
    return;
}
$ev = (string) $evento->getEventoId();

$prefixo = 'ZZFixtureRevelar';
$limpar = static function () use ($prefixo): void {
    ParticipanteQuery::create()->filterByNome($prefixo . '%', Criteria::LIKE)->delete();
    CertificadoRequerimentoQuery::create()->filterByNome($prefixo . '%', Criteria::LIKE)->delete();
    \Baja\Model\Map\CertificadoRequerimentoTableMap::clearInstancePool();
};
$limpar();

$staff = test_certificados_user_id();

// A certificate with the CPF, in a batch so lote.php can show it.
$lote = Token::generate();
$certificado = new Participante();
$certificado->setNome($prefixo . ' Joao Testeson Silva');
$certificado->setFuncao('juiz');
$certificado->setEventoId($ev);
$certificado->setCpf($cpf);
$certificado->setLoteId($lote);
$certificado->setCriadoPor(test_user_id());
$certificado->save();

/** A report about that certificate's name, saying the right one is "João". */
$requerimento = static function (string $status) use ($prefixo, $cpf, $certificado): CertificadoRequerimento {
    $r = new CertificadoRequerimento();
    $r->setRequerimentoId(Token::generate());
    $r->setCaso(Caso::INCORRETO);
    $r->setToken((string) $certificado->getToken());
    $r->setDocumento($cpf);
    $r->setNome($prefixo . ' João Testeson Silva');
    $r->setEmail('zz-fixture-revelar@example.org');
    $r->setDescricao('Meu nome está sem acento no certificado.');
    $r->setCriadoEm(new DateTimeImmutable());
    $r->setStatus($status);
    $r->save();

    return $r;
};
$aberto = $requerimento('aberto');

// --- every page with a document number shows it masked, revealable -----------------

$paginaRequerimento = render_juiz_page('juiz/certificados_requerimentos.php', $staff, ['id' => (string) $aberto->getRequerimentoId()])['html'];
$paginaLote         = render_juiz_page('juiz/lote.php', $staff, ['id' => $lote])['html'];
$tokenBusca = csrf_da_pagina(render_juiz_page('juiz/certificados_busca.php', $staff)['html']);
$paginaBusca = render_juiz_page('juiz/certificados_busca.php', $staff, [], [
    '_csrf' => $tokenBusca, 'documento' => $cpf, 'nome' => '',
])['html'];

// The stylesheet (the same on every staff page): no rule that depends on the
// screen width touches the document any more, so a narrow screen and a wide
// one behave the same — masked, and one tap from the full number.
preg_match('#<style>(.*?)</style>#s', $paginaLote, $estilo);
preg_match_all('#@media[^{]*\{((?:[^{}]*\{[^}]*\})*)[^}]*\}#', $estilo[1] ?? '', $medias);
T::ok('the page has a stylesheet with screen-width rules to check', ($estilo[1] ?? '') !== '' && $medias[0] !== []);
T::ok('no screen-width rule mentions the document classes', !preg_match('/\.doc|doc-/', implode("\n", $medias[1])));
T::ok('the old "pick by width" classes are gone', !str_contains($estilo[1] ?? '', 'doc-longo') && !str_contains($estilo[1] ?? '', 'doc-curto'));

// The search page also has the number in its search box, because that is
// what the operator typed to search; that one is theirs, and not checked.
$paginaBuscaSemCampo = str_replace('name="documento" value="' . $cpf . '"', 'name="documento" value=""', $paginaBusca);

foreach (['certificados_requerimentos.php' => $paginaRequerimento, 'lote.php' => $paginaLote, 'certificados_busca.php' => $paginaBuscaSemCampo] as $pagina => $conteudo) {
    T::ok("{$pagina}: the document is masked, with \"mostrar\"", str_contains($conteudo, DocumentoMascarado::html($cpf)));
    T::ok("{$pagina}: the full number is nowhere outside the reveal", !str_contains($foraDosDetalhes($conteudo), $cpf));
    T::ok("{$pagina}: the copy script is on the page", str_contains($conteudo, "querySelectorAll('.doc-copiar')"));
}

// --- "Corrigir um nome" carries the protocol, not the document -----------------------

T::ok('the link on the report goes to the name page with the protocol',
    str_contains($paginaRequerimento, 'certificados_nome.php?requerimento=' . urlencode((string) $aberto->getRequerimentoId())));
preg_match_all('/href="([^"]*)"/', $paginaRequerimento, $links);
$comDocumento = array_filter($links[1], static fn (string $l): bool => str_contains($l, $cpf) || str_contains(urldecode($l), $cpf));
T::same([], array_values($comDocumento), 'and no link on the page has the CPF in it');

// --- the name page fills the document from the report ---------------------------------

$paginaNome = render_juiz_page('juiz/certificados_nome.php', $staff, ['requerimento' => (string) $aberto->getRequerimentoId()]);
T::same(200, $paginaNome['status'], 'the name page opens');
T::ok('with the document from the report already filled in',
    str_contains($paginaNome['html'], 'id="documento" name="documento" required maxlength="32"
                   value="' . $cpf . '"'));
T::ok('and the certificates under it listed', str_contains($paginaNome['html'], $prefixo . ' Joao Testeson Silva'));
T::ok('the name the person typed in the report is suggested as the new name',
    str_contains($paginaNome['html'], 'value="' . $prefixo . ' João Testeson Silva"'));
T::ok('marked as a suggestion', str_contains($paginaNome['html'], 'Sugerido: o nome escrito no requerimento'));
T::ok('and nothing has been applied: there is no "Aplicar" button before "Conferir"',
    !str_contains($paginaNome['html'], 'value="aplicar"'));
T::same($prefixo . ' Joao Testeson Silva', ParticipanteQuery::create()->findPk((string) $certificado->getToken())->getNome(),
    'the stored name is untouched');

// --- a protocol that should not fill anything ------------------------------------------

$inventado = render_juiz_page('juiz/certificados_nome.php', $staff, ['requerimento' => Token::generate()])['html'];
T::ok('an unknown protocol shows a short notice', str_contains($inventado, 'Esse requerimento não foi encontrado, ou já foi encerrado.'));
T::ok('and fills nothing in', !str_contains($inventado, $cpf));

$fechado = $requerimento('resolvido');
$paginaFechado = render_juiz_page('juiz/certificados_nome.php', $staff, ['requerimento' => (string) $fechado->getRequerimentoId()])['html'];
T::ok('a closed report shows the notice too', str_contains($paginaFechado, 'Esse requerimento não foi encontrado, ou já foi encerrado.'));
T::ok('and fills nothing in', !str_contains($paginaFechado, $cpf));

// A user without the `certificados` permission — somebody who cannot see
// reports at all — posting a real protocol is turned away before anything is
// looked up, as on the report page itself.
$semPermissao = render_juiz_page('juiz/certificados_nome.php', test_user_id(), ['requerimento' => (string) $aberto->getRequerimentoId()]);
T::same(403, $semPermissao['status'], 'a user who cannot see reports is refused');
T::ok('and is shown no document', !str_contains($semPermissao['html'], $cpf));

$limpar();
