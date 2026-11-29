<?php
/**
 * Participants never read the word "equipe" for the staff who handle
 * certificates (BAJAAPP-104, addendum 5).
 *
 * Why the word is banned: at Baja SAE BRASIL events "equipe" means a
 * competing team — the students who build and race a car. A participant who
 * reads "a equipe vai analisar o seu pedido" may well think their own team,
 * or another team, is going to read it. The texts name the organisation
 * instead: "a SAE BRASIL", "a área da SAE BRASIL responsável por
 * certificados".
 *
 * How to tell a participant text from a staff one: a participant text is
 * anything a person who is not staff can see — the public pages under
 * certificado/ (here the status page, /acompanhar) and the emails sent to
 * the address typed into /requerimento (the confirmation and the closing
 * email). Staff-only texts are the pages under juiz/ and the alert email to
 * staff; those may keep the word, and so may names in the code such as
 * alertarEquipe(), which nobody outside reads.
 *
 * The test renders every one of those participant texts in every state it
 * can be in and looks for "equipe" in any capitalisation.
 */

use Baja\Certificado\Requerimento\Aviso;
use Baja\Certificado\Requerimento\Caso;
use Baja\Certificado\Token;
use Baja\Model\CertificadoRequerimento;
use Baja\Model\CertificadoRequerimentoQuery;
use Propel\Runtime\ActiveQuery\Criteria;

T::group('sem_equipe');

/** True when a text has "equipe" in it, in any capitalisation ("Equipe", "EQUIPE"). */
$temEquipe = static fn (string $texto): bool => mb_stripos($texto, 'equipe', 0, 'UTF-8') !== false;

// Make sure the check itself works before trusting it.
T::ok('the check finds the word in any capitalisation', $temEquipe('Resposta da EQUIPE') && $temEquipe('a Equipe'));
T::ok('and does not fire on a text without it', !$temEquipe('Resposta da SAE BRASIL'));

/** A report in memory, as the emails would be built from it. Not saved. */
$emMemoria = static function (string $status, ?string $resposta): CertificadoRequerimento {
    $r = new CertificadoRequerimento();
    $r->setRequerimentoId(Token::generate());
    $r->setCaso(Caso::AUSENTE);
    $r->setEventoTexto('Evento de teste, 2009');
    $r->setDocumento(synthetic_cpf('135792468'));
    $r->setNome('Fulana de Tal Testeson');
    $r->setEmail('fulana@example.org');
    $r->setDescricao('O meu certificado nao aparece na busca.');
    $r->setCriadoEm(new DateTime('2026-11-20 10:00:00'));
    $r->setStatus($status);
    $r->setResposta($resposta);

    return $r;
};

// --- the two emails a participant receives ------------------------------------------

T::ok('the confirmation email does not say "equipe"', !$temEquipe(Aviso::textoDoRecibo($emMemoria('aberto', null))));
foreach (['resolvido', 'recusado'] as $status) {
    $texto = Aviso::textoDaResposta($emMemoria($status, 'Corrigimos o certificado.'));
    T::ok("the closing email ({$status}) does not say \"equipe\"", !$temEquipe($texto));
    T::ok("and it heads the reply \"Resposta da SAE BRASIL:\" ({$status})", str_contains($texto, 'Resposta da SAE BRASIL:'));
}

// --- the status page, in every state a report can be in --------------------------------

if (!test_db_available()) {
    T::skip('the status page in every state', 'BAJA_TEST_DB is not 1');
    return;
}

$prefixo = 'ZZFixtureSemEquipe';
$limpar  = static function () use ($prefixo): void {
    CertificadoRequerimentoQuery::create()->filterByNome($prefixo . '%', Criteria::LIKE)->delete();
};
$limpar();

$estados = [
    'aberto'                    => ['status' => 'aberto',     'resposta' => null],
    'em análise'                => ['status' => 'em_analise', 'resposta' => null],
    'resolvido, com resposta'   => ['status' => 'resolvido',  'resposta' => 'Corrigimos o certificado.'],
    'recusado, com resposta'    => ['status' => 'recusado',   'resposta' => 'O certificado está correto.'],
    'resolvido antes das respostas existirem' => ['status' => 'resolvido', 'resposta' => null],
];

foreach ($estados as $rotulo => $estado) {
    $r = $emMemoria($estado['status'], $estado['resposta']);
    $r->setNome($prefixo . ' Fulana Testeson');
    if ($estado['status'] === 'resolvido' || $estado['status'] === 'recusado') {
        $r->setResolvidoEm(new DateTime('2026-11-21 10:00:00'));
    }
    $r->save();

    $html = render_page('certificado/acompanhar.php', ['p' => (string) $r->getRequerimentoId()])['html'];
    T::ok("the status page ({$rotulo}) renders", str_contains($html, (string) $r->getRequerimentoId()));
    T::ok("the status page ({$rotulo}) does not say \"equipe\"", !$temEquipe($html));
}

// The page with no protocol, or one that does not exist, is participant
// text too.
T::ok('the status page with no protocol does not say "equipe"', !$temEquipe(render_page('certificado/acompanhar.php')['html']));
T::ok('the status page for an unknown protocol does not say "equipe"',
    !$temEquipe(render_page('certificado/acompanhar.php', ['p' => Token::generate()])['html']));

// The form itself, which carries the privacy notice the brief reworded.
foreach (['', 'ausente'] as $caso) {
    T::ok("the /requerimento form (caso='{$caso}') does not say \"equipe\"",
        !$temEquipe(render_page('certificado/requerimento.php', $caso === '' ? [] : ['caso' => $caso])['html']));
}

$limpar();
