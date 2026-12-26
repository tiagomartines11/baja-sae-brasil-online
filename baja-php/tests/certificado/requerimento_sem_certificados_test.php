<?php
/**
 * No "missing certificate" report for an event with no certificates yet,
 * and the "Qual evento, e em que ano?" field only for "Outro"
 * (BAJAAPP-104, addenda 6 and 7).
 *
 * The situation (addendum 6): people open "Falta um certificado que eu
 * deveria ter" (`ausente`) for an event whose certificates have not been
 * issued yet. Every such report gets the answer "wait". So:
 *
 * - an event "has certificates" when it has at least one certificate row
 *   that is not voided (EventosComCertificados);
 * - for `ausente`, an event without any is marked in the dropdown, the form
 *   shows "Os certificados deste evento ainda não foram emitidos. Volte em
 *   alguns dias." and will not send, and the server refuses it with the same
 *   words, saving nothing and emailing nobody;
 * - the other two cases ("incorreto", "indevido") and an event typed by hand
 *   ("Outro") are not affected.
 *
 * Addendum 7: the free-text event field shows only once "Outro / não está
 * na lista" is chosen (people should read the list first), stays visible
 * without JavaScript, and the server only takes it with "Outro".
 *
 * The form's script is run by node against a pretend page
 * (js/script_requerimento.cjs), because there is no browser here.
 */

use Baja\Certificado\Requerimento\Caso;
use Baja\Certificado\Requerimento\EventosComCertificados;
use Baja\Certificado\Requerimento\Formulario;
use Baja\Certificado\Requerimento\Recepcao;
use Baja\Model\CertificadoRequerimentoQuery;
use Baja\Model\Evento;
use Baja\Model\EventoQuery;
use Baja\Model\Participante;
use Propel\Runtime\ActiveQuery\Criteria;

T::group('requerimento_sem_certificados');

// --- the server-side rules, without a database ----------------------------------------
//
// Formulario is handed the list of events without certificates; here it is
// made up, so these run anywhere.

$eventos = ['ZA01' => 'Evento com certificados', 'ZA02' => 'Evento ainda sem certificados'];
$semCertificados = ['ZA02'];
$ausente = [
    'caso'      => Caso::AUSENTE,
    'evento'    => 'ZA01',
    'nome'      => 'Fulano de Tal Silva',
    'documento' => synthetic_cpf('112233445'),
    'funcao'    => 'juiz',
    'email'     => 'fulano@example.org',
    'descricao' => 'Participei da etapa e o certificado nao aparece na busca.',
    'ciente'    => '1',
];

$f = new Formulario($ausente, $eventos, $semCertificados);
T::ok('ausente + an event with certificates goes through', $f->valido(), implode(' | ', $f->erros()));

$f = new Formulario(['evento' => 'ZA02'] + $ausente, $eventos, $semCertificados);
T::same('Os certificados deste evento ainda não foram emitidos. Volte em alguns dias.', $f->erro('evento'),
    'ausente + an event without certificates is refused on the event field, with exactly that message');
T::same(EventosComCertificados::MENSAGEM, $f->erro('evento'), 'the same text the form shows');

$f = new Formulario(['evento' => Formulario::EVENTO_OUTRO, 'evento_texto' => 'Etapa Sul, 2009'] + $ausente, $eventos, $semCertificados);
T::ok('an event typed by hand ("Outro") is not affected', $f->valido(), implode(' | ', $f->erros()));

// The other two cases start from an existing certificate; the event field is
// not theirs, whatever it holds.
foreach ([Caso::INCORRETO, Caso::INDEVIDO] as $caso) {
    $f = new Formulario(['caso' => $caso, 'evento' => 'ZA02'] + $ausente, $eventos, $semCertificados);
    T::same('', $f->erro('evento'), "{$caso} is not affected by an event without certificates");
}

// --- addendum 7 on the server: the free-text event only with "Outro" -----------------

$f = new Formulario(['evento' => Formulario::EVENTO_OUTRO, 'evento_texto' => ''] + $ausente, $eventos, $semCertificados);
T::ok('with "Outro", the free-text event is required', $f->erro('evento') !== '');

$f = new Formulario(['evento_texto' => 'qualquer coisa escrita aqui'] + $ausente, $eventos, $semCertificados);
T::ok('with an event from the list, the free text is not an error', $f->valido());
T::same(null, $f->eventoTexto(), 'and is ignored: nothing of it is stored');

$f = new Formulario(['evento_texto' => str_repeat('x', 500)] + $ausente, $eventos, $semCertificados);
T::same('', $f->erro('evento'), 'not even an over-long one, since it is not used');

if (!test_db_available()) {
    T::skip('event lookups, page and script tests', 'BAJA_TEST_DB is not 1');
    return;
}

// --- which events have certificates ---------------------------------------------------
//
// Three made-up events: one with a certificate, one whose only certificate
// was voided, one with none at all.

$codigos = ['ZQ1A' => 'com', 'ZQ1B' => 'so anuladas', 'ZQ1C' => 'sem nenhum'];
$prefixo = 'ZZFixtureSemCert';
$limpar = static function () use ($codigos, $prefixo): void {
    CertificadoRequerimentoQuery::create()->filterByNome($prefixo . '%', Criteria::LIKE)->delete();
    // Deleting an event deletes its certificate rows with it (ON DELETE CASCADE).
    EventoQuery::create()->filterByEventoId(array_keys($codigos), Criteria::IN)->delete();
    \Baja\Model\Map\CertificadoRequerimentoTableMap::clearInstancePool();
};
$limpar();

foreach ($codigos as $codigo => $descricao) {
    $evento = new Evento();
    $evento->setEventoId($codigo);
    // Every event belongs to a program (BAJAAPP-11); which one does not matter here.
    $evento->setProgramaId('BAJA');
    $evento->setTitulo('Evento de teste ' . $descricao . ' ' . $codigo);
    $evento->setNome('Evento de teste ' . $descricao);
    $evento->setAno(2099);
    $evento->save();
}

$certificado = static function (string $evento, bool $anulado) use ($prefixo): void {
    $p = new Participante();
    $p->setNome($prefixo . ' Fulana Testeson');
    $p->setFuncao('juiz');
    $p->setEventoId($evento);
    $p->setCpf(synthetic_cpf(sprintf('%09d', random_int(0, 999999999))));
    $p->setCriadoPor(test_user_id());
    if ($anulado) {
        $p->setAnuladoEm(new DateTimeImmutable());
        $p->setAnuladoPor(test_user_id());
        $p->setAnuladoMotivo('teste');
    }
    $p->save();
};
$certificado('ZQ1A', false);
$certificado('ZQ1B', true);

T::same(['ZQ1B', 'ZQ1C'], EventosComCertificados::semCertificados(array_keys($codigos)),
    'the events without certificates: the one whose certificates were all voided, and the one with none');
T::ok('an event with a certificate has certificates', EventosComCertificados::tem('ZQ1A'));
T::ok('an event with only voided certificates has none', !EventosComCertificados::tem('ZQ1B'));
T::ok('an event with no rows at all has none', !EventosComCertificados::tem('ZQ1C'));
T::same([], EventosComCertificados::semCertificados([]), 'asking about no events asks the database nothing');

// --- refused on the server: nothing stored, nothing emailed ----------------------------

$recibos = 0;
$alertas = 0;
$recepcao = new Recepcao(
    static fn (string $token, string $origem): bool => true,
    static function ($r) use (&$recibos): bool { $recibos++; return true; },
    static function ($r) use (&$alertas): bool { $alertas++; return true; }
);
$eventosDb = [];
foreach ($codigos as $codigo => $_) {
    $eventosDb[$codigo] = 'Evento ' . $codigo;
}
$semDb = EventosComCertificados::semCertificados(array_keys($eventosDb));
$postDb = static fn (string $evento, string $caso = Caso::AUSENTE): array => [
    'caso'      => $caso,
    'evento'    => $evento,
    'nome'      => $prefixo . ' Fulana Testeson',
    'documento' => synthetic_cpf(sprintf('%09d', random_int(0, 999999999))),
    'funcao'    => 'juiz',
    'email'     => 'zz-fixture-sem-cert-' . random_int(0, 999999) . '@example.org',
    'descricao' => 'Participei do evento e o certificado nao aparece na busca.',
    'ciente'    => '1',
];
$guardados = static function () use ($prefixo): int {
    \Baja\Model\Map\CertificadoRequerimentoTableMap::clearInstancePool();

    return CertificadoRequerimentoQuery::create()->filterByNome($prefixo . '%', Criteria::LIKE)->count();
};

foreach (['ZQ1C' => 'with no certificates', 'ZQ1B' => 'with only voided certificates'] as $codigo => $como) {
    $resposta = $recepcao->receber($postDb($codigo), '192.0.2.' . random_int(1, 254), $eventosDb, $semDb);
    T::same(EventosComCertificados::MENSAGEM, $resposta->formulario?->erro('evento'), "ausente + an event {$como} is refused");
    T::same(null, $resposta->protocolo, 'with no protocol');
}
T::same(0, $guardados(), 'nothing was stored');
T::same([0, 0], [$recibos, $alertas], 'and nobody was emailed, neither the person nor staff');

$aceita = $recepcao->receber($postDb('ZQ1A'), '192.0.2.' . random_int(1, 254), $eventosDb, $semDb);
T::ok('ausente + an event with certificates goes through', $aceita->protocolo !== null && $aceita->protocolo !== '');
T::same(1, $guardados(), 'and is stored');

// --- the form: the dropdown, the message, and the field for "Outro" ---------------------

$pagina = render_page('certificado/requerimento.php', ['caso' => 'ausente'])['html'];

T::ok('the dropdown marks an event without certificates',
    preg_match('#<option value="ZQ1C"\s+data-sem-certificados\s*>\s*Evento de teste sem nenhum ZQ1C \(certificados ainda não emitidos\)#', $pagina) === 1);
T::ok('and one with only voided certificates', preg_match('#<option value="ZQ1B"\s+data-sem-certificados#', $pagina) === 1);
T::ok('but not one with certificates: no mark, and its name as it is',
    preg_match('#<option value="ZQ1A"\s*>\s*Evento de teste com ZQ1A\s*</option>#', $pagina) === 1);
T::ok('the message is on the page, hidden until the script shows it',
    str_contains($pagina, '<p class="erro-msg" data-aviso-sem-certificados hidden>' . EventosComCertificados::MENSAGEM . '</p>'));
T::ok('without JavaScript the "Qual evento, e em que ano?" field is visible (no hidden attribute)',
    str_contains($pagina, '<div style="margin-top:10px" data-so-evento-outro>'));

// The page refused on the server, as somebody without JavaScript sees it.
$recusada = render_page('certificado/requerimento.php', [], $postDb('ZQ1C'), ['REMOTE_ADDR' => '192.0.2.' . random_int(1, 254)])['html'];
T::ok('a refused submission shows the message next to the event field',
    str_contains($recusada, '<p class="erro-msg">' . EventosComCertificados::MENSAGEM . '</p>'));
T::same(1, $guardados(), 'and stores nothing');

// --- the form's script, run by node ------------------------------------------------------

$node = trim((string) shell_exec('command -v node 2>/dev/null'));
if ($node === '') {
    T::skip('the form script', 'node is not installed here');
} else {
    // The page's own script, exactly as served.
    preg_match_all('#<script>(.*?)</script>#s', $pagina, $scripts);
    $doFormulario = '';
    foreach ($scripts[1] as $s) {
        if (str_contains($s, 'function sincronizar')) {
            $doFormulario = $s;
        }
    }
    T::ok('the page has the form script', $doFormulario !== '');

    $arquivo = tempnam(sys_get_temp_dir(), 'req-script-');
    file_put_contents($arquivo, $doFormulario);

    /** What the page looks like after a scenario, per js/script_requerimento.cjs. */
    $rodar = static function (array $cenario) use ($node, $arquivo): array {
        $saida = shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/js/script_requerimento.cjs')
            . ' ' . escapeshellarg($arquivo) . ' ' . escapeshellarg(json_encode($cenario)));

        return json_decode((string) $saida, true) ?? ['erro' => $saida];
    };

    // Addendum 7: "Selecione" (empty) keeps the field hidden; only "Outro" shows it.
    T::same(false, $rodar(['caso' => 'ausente', 'evento' => ''])['eventoOutroVisivel'] ?? null,
        'with "selecione" the free-text event field is hidden: read the list first');
    T::same(true, $rodar(['caso' => 'ausente', 'evento' => 'outro'])['eventoOutroVisivel'] ?? null,
        'with "Outro" it shows');
    T::same(false, $rodar(['caso' => 'ausente', 'evento' => 'ZQ1A'])['eventoOutroVisivel'] ?? null,
        'with an event from the list it stays hidden');
    T::same(true, $rodar(['caso' => 'ausente', 'evento' => '', 'mudarPara' => 'outro'])['eventoOutroVisivel'] ?? null,
        'and picking "Outro" afterwards shows it');

    // Addendum 6: an event without certificates, for ausente.
    $cedo = $rodar(['caso' => 'ausente', 'evento' => '', 'mudarPara' => 'ZQ1C']);
    T::same(true, $cedo['avisoVisivel'] ?? null, 'choosing an event without certificates shows the message');
    T::same(true, $cedo['botaoDesabilitado'] ?? null, 'and the report cannot be sent');

    $depois = $rodar(['caso' => 'ausente', 'evento' => 'ZQ1C', 'mudarPara' => 'ZQ1A']);
    T::same(false, $depois['avisoVisivel'] ?? null, 'switching to an event with certificates hides the message');
    T::same(false, $depois['botaoDesabilitado'] ?? null, 'and the report can be sent again');

    $outroCaso = $rodar(['caso' => 'incorreto', 'evento' => 'ZQ1C']);
    T::same(false, $outroCaso['botaoDesabilitado'] ?? null, 'the other cases are never blocked by it');
    T::same(false, $outroCaso['avisoVisivel'] ?? null, 'nor shown the message');

    unlink($arquivo);
}

$limpar();
