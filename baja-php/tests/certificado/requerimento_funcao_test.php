<?php
/**
 * "O que você fez no evento?" on a report of a missing certificate
 * (BAJAAPP-104, addendum 3).
 *
 * The situation: someone opens /requerimento to say "I should have a
 * certificate for this event and I don't" (the case called `ausente`).
 * There is no certificate to look at, so staff could not tell whether the
 * person was a judge, a volunteer or a team member — which is the first
 * thing they need to find the missing record. The other two kinds of report
 * ("incorreto", "indevido") start from an existing certificate, which
 * already says the role.
 *
 * These tests check that the question is asked (and required) only for a
 * missing certificate, that the answer is stored, that the staff page shows
 * it in the same words the certificates use, and that two "missing" reports
 * that differ only in the role are two reports, not one report sent twice.
 */

use Baja\Certificado\Funcao;
use Baja\Certificado\Requerimento\Caso;
use Baja\Certificado\Requerimento\Duplicata;
use Baja\Certificado\Requerimento\Formulario;
use Baja\Certificado\Requerimento\FuncaoInformada;
use Baja\Certificado\Requerimento\Gravador as RequerimentoGravador;
use Baja\Certificado\Requerimento\Registro;
use Baja\Model\CertificadoRequerimentoQuery;
use Baja\Model\EventoQuery;
use Baja\Model\Participante;
use Baja\Model\ParticipanteQuery;
use Propel\Runtime\ActiveQuery\Criteria;

T::group('requerimento_funcao');

// --- the list of answers ----------------------------------------------------------

// Same codes and labels as the certificates (the list behind
// Certificado::getFuncaoLabel()), so what the person picks reads like the
// certificate they are missing. Plus "Outra" for anything else.
T::same(Funcao::labels() + ['outra' => 'Outra'], FuncaoInformada::opcoes(),
    'the answers are the certificates\' roles, in their wording, plus "Outra"');
T::same('Juiz', FuncaoInformada::rotulo('juiz'), 'a stored answer reads as the certificates print it');
T::same('Outra (descrita pelo participante)', FuncaoInformada::rotulo('outra'), '"Outra" points staff at the description');
T::same('', FuncaoInformada::rotulo(null), 'no answer reads as nothing');

// --- required for a missing certificate, and only there -----------------------------

$eventos = ['26BR' => 'Baja SAE BRASIL Nacional 2026'];
$ausente = [
    'caso'      => Caso::AUSENTE,
    'evento'    => '26BR',
    'nome'      => 'Fulano de Tal Silva',
    'documento' => synthetic_cpf('123456780'),
    'funcao'    => 'juiz',
    'email'     => 'fulano@example.org',
    'descricao' => 'Participei da etapa e o certificado nao aparece na busca.',
    'ciente'    => '1',
];

$f = new Formulario($ausente, $eventos);
T::ok('a missing-certificate report with a role passes', $f->valido(), implode(' | ', $f->erros()));
T::same('juiz', $f->funcao(), 'and the role is what will be stored');

$semFuncao = $ausente;
unset($semFuncao['funcao']);
$f = new Formulario($semFuncao, $eventos);
T::ok('without the role it is refused', $f->erro('funcao') !== '');

$f = new Formulario(['funcao' => 'astronauta'] + $ausente, $eventos);
T::ok('an answer that is not on the list is refused (a browser can post anything)', $f->erro('funcao') !== '');

$f = new Formulario(['funcao' => 'outra'] + $ausente, $eventos);
T::same('', $f->erro('funcao'), '"Outra" is accepted');
T::same('outra', $f->funcao(), 'and stored as such');

$f = new Formulario(['funcao' => 'engenheiro'] + $ausente, $eventos);
T::same('', $f->erro('funcao'), 'a role no longer offered for new certificates is accepted: the missing one may be old');

// The other two cases start from a certificate, which already says the
// role. They are not asked, and anything posted for it is ignored.
foreach ([Caso::INCORRETO, Caso::INDEVIDO] as $caso) {
    $f = new Formulario(['caso' => $caso, 'funcao' => ''] + $ausente, $eventos);
    T::same('', $f->erro('funcao'), "{$caso}: the role is not required");
    $f = new Formulario(['caso' => $caso, 'funcao' => 'juiz'] + $ausente, $eventos);
    T::same(null, $f->funcao(), "{$caso}: and a posted one is not stored");
}

if (!test_db_available()) {
    T::skip('stored role, page and duplicate tests', 'BAJA_TEST_DB is not 1');
    return;
}

$evento = EventoQuery::create()->findOne();
if ($evento === null) {
    T::skip('stored role, page and duplicate tests', 'no events');
    return;
}
$ev = (string) $evento->getEventoId();

$prefixo = 'ZZFixtureReqFuncao';
$limpar = static function () use ($prefixo): void {
    CertificadoRequerimentoQuery::create()->filterByNome($prefixo . '%', Criteria::LIKE)->delete();
    ParticipanteQuery::create()->filterByNome($prefixo . '%', Criteria::LIKE)->delete();
    \Baja\Model\Map\CertificadoRequerimentoTableMap::clearInstancePool();
};
$limpar();

// A certificate, for the two cases that point at one, and so that the event
// has certificates (addendum 6 refuses a missing-certificate report for an
// event with none yet).
$certificado = new Participante();
$certificado->setNome($prefixo . ' Beltrana Testeson');
$certificado->setFuncao('comissario');
$certificado->setEventoId($ev);
$certificado->setCpf(synthetic_cpf('909090901'));
$certificado->setCriadoPor(test_user_id());
$certificado->save();

$eventosDb = [$ev => 'Evento de teste'];
$documento = synthetic_cpf(sprintf('%09d', random_int(0, 999999999)));
$postDb = [
    'caso'      => Caso::AUSENTE,
    'evento'    => $ev,
    'nome'      => $prefixo . ' Fulana Testeson',
    'documento' => $documento,
    'funcao'    => 'juiz',
    'email'     => 'zz-fixture-req-funcao@example.org',
    'descricao' => 'Participei do evento e o certificado nao aparece na busca.',
    'ciente'    => '1',
];

// --- stored ----------------------------------------------------------------------

$juiz = RequerimentoGravador::registrar(new Formulario($postDb, $eventosDb));
T::same(Registro::NOVO, $juiz->situacao, 'the report is saved');
T::same('juiz', $juiz->requerimento->getFuncao(), 'with the role the person chose');

// --- a different role is a different report --------------------------------------------
//
// Same person, same event, same email, but now as a volunteer (voluntário
// roles like "comissario"). Without the role in the duplicate check this
// would be "the same report sent twice" and, from the same email, would not
// be saved at all — losing a real request.

$comissario = RequerimentoGravador::registrar(new Formulario(['funcao' => 'comissario'] + $postDb, $eventosDb));
T::same(Registro::NOVO, $comissario->situacao, 'the same person missing a certificate in another role is a new report');
T::same(null, $comissario->requerimento->getDuplicadoDe(), 'not linked to the first one as a duplicate');

$deNovo = RequerimentoGravador::registrar(new Formulario($postDb, $eventosDb));
T::same(Registro::REPETIDO, $deNovo->situacao, 'the same role again is still recognised as a repeat');
T::same([], Duplicata::abertas(new Formulario(['funcao' => 'outra'] + $postDb, $eventosDb)),
    'and a third role finds no open report to repeat');

// --- the public form ---------------------------------------------------------------

$formAusente = render_page('certificado/requerimento.php', ['caso' => 'ausente'])['html'];
T::ok('the missing-certificate form asks "O que você fez no evento?"', str_contains($formAusente, 'O que você fez no evento?'));
T::ok('as a dropdown named funcao', str_contains($formAusente, '<select id="funcao" name="funcao"'));
foreach (FuncaoInformada::opcoes() as $codigo => $rotulo) {
    T::ok("offering {$rotulo}", str_contains($formAusente, 'value="' . $codigo . '"'));
}

$formIncorreto = render_page('certificado/requerimento.php', ['caso' => 'incorreto', 't' => (string) $certificado->getToken()])['html'];
T::ok('the form about an existing certificate does not ask it', !str_contains($formIncorreto, 'name="funcao"'));

// --- the staff page shows the role for every report, in the certificates' wording ----

$staff = test_certificados_user_id();
$paginaJuiz = render_juiz_page('juiz/certificados_requerimentos.php', $staff, ['id' => $juiz->protocolo()])['html'];
T::ok('a missing-certificate report shows the role the person chose', preg_match('#<dt>Participação</dt>\s*<dd>Juiz</dd>#', $paginaJuiz) === 1);

$incorreto = RequerimentoGravador::registrar(new Formulario([
    'caso'  => Caso::INCORRETO,
    'token' => (string) $certificado->getToken(),
    'funcao' => 'juiz',
] + $postDb, $eventosDb));
$paginaIncorreto = render_juiz_page('juiz/certificados_requerimentos.php', $staff, ['id' => $incorreto->protocolo()])['html'];
T::ok('an "incorreto" report shows the certificate\'s role, not anything posted',
    preg_match('#<dt>Participação</dt>\s*<dd>Comissário</dd>#', $paginaIncorreto) === 1);
T::same(null, $incorreto->requerimento->getFuncao(), 'and stores no role of its own');

$limpar();
