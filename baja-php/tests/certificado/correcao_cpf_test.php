<?php
/**
 * "Corrigir CPF" on the batch review screen (BAJAAPP-104).
 *
 * The situation these tests simulate: somebody pastes a spreadsheet of
 * certificates into juiz/certificados_lote.php, and one person's CPF was
 * typed wrong. The same person usually has several rows (one certificate per
 * role), all typed the same wrong way. Before this feature the only way out
 * was to fix the spreadsheet and paste the whole thing again. Now the
 * operator types the right CPF once, and every row with the same wrong
 * document AND the same name is fixed.
 *
 * Two rules these tests hold the feature to:
 *
 * 1. A CPF that fails its check digits is still never stored. The correction
 *    replaces it with digits that pass; it does not store the wrong ones.
 * 2. Rows with the same wrong document under a DIFFERENT name are left alone,
 *    because two people can share a typo.
 *
 * Every CPF here is made up by synthetic_cpf() (see lib.php): the repository
 * is public and must never contain a real one.
 */

use Baja\Certificado\Insercao\ClassificacaoDocumento;
use Baja\Certificado\Insercao\CorrecaoCpf;
use Baja\Certificado\Insercao\CorrecoesCpf;
use Baja\Certificado\Insercao\Exportacao;
use Baja\Certificado\Insercao\Gravador;
use Baja\Certificado\Insercao\Linha;
use Baja\Certificado\Insercao\Mapeamento;
use Baja\Certificado\Insercao\Planilha;
use Baja\Certificado\Insercao\Problema;
use Baja\Certificado\Insercao\Revisao;
use Baja\Certificado\Insercao\Validador;
use Baja\Model\CertificadoLoteCorrecaoQuery;
use Baja\Model\EventoQuery;
use Baja\Model\Participante;
use Baja\Model\ParticipanteQuery;
use Propel\Runtime\ActiveQuery\Criteria;

T::group('correcao_cpf');

/**
 * A CPF with its last digit changed, so that it fails the check digits the
 * way a real typo does. Every "wrong CPF" in this file is made this way.
 */
$comErro = static function (string $cpf): string {
    $ultimo = (int) substr($cpf, -1);

    return substr($cpf, 0, 10) . (string) (($ultimo + 1) % 10);
};

// --- which documents get the option, without a database ------------------------
//
// These need no database: they only look at the pasted value and at which
// column the operator said it came from.

$cpfCerto  = synthetic_cpf('147258369');
$cpfErrado = $comErro($cpfCerto);

T::ok('a CPF failing its check digits can be corrected',
    CorrecaoCpf::corrigivel($cpfErrado, ClassificacaoDocumento::COLUNA_QUALQUER));
T::ok('so can one with too many digits to be a CPF',
    CorrecaoCpf::corrigivel($cpfErrado . '7', ClassificacaoDocumento::COLUNA_QUALQUER));
T::ok('so can what Excel makes of a CPF in a number column (1.23457E+10)',
    CorrecaoCpf::corrigivel('1.23457E+10', ClassificacaoDocumento::COLUNA_QUALQUER));
T::ok('so can a letter in the CPF column (an O typed for a 0)',
    CorrecaoCpf::corrigivel('123.456.789-O1', ClassificacaoDocumento::COLUNA_CPF));

// The ones that are NOT a mistyped CPF, and so are not offered the option.
T::ok('a CPF that is already right is not offered a correction',
    !CorrecaoCpf::corrigivel($cpfCerto, ClassificacaoDocumento::COLUNA_QUALQUER));
T::ok('nor is a passport (it has letters, in a mixed column)',
    !CorrecaoCpf::corrigivel('AB123456', ClassificacaoDocumento::COLUNA_QUALQUER));
T::ok('nor anything in the passport column: the operator said it is not a CPF',
    !CorrecaoCpf::corrigivel($cpfErrado, ClassificacaoDocumento::COLUNA_ESTRANGEIRA));
T::ok('nor an empty document: nothing was typed, so nothing was mistyped',
    !CorrecaoCpf::corrigivel('', ClassificacaoDocumento::COLUNA_QUALQUER));
T::ok('nor a row with both CPF and passport filled',
    !CorrecaoCpf::corrigivel($cpfErrado, ClassificacaoDocumento::COLUNA_AMBAS));

// What the operator types is checked with the same rules as every CPF in a
// batch: dots and dashes are fine, the check digits decide.
T::same($cpfCerto, CorrecaoCpf::cpfValido(
    substr($cpfCerto, 0, 3) . '.' . substr($cpfCerto, 3, 3) . '.' . substr($cpfCerto, 6, 3) . '-' . substr($cpfCerto, 9)
), 'a correction typed with dots and a dash is accepted, as eleven digits');
T::same(null, CorrecaoCpf::cpfValido($cpfErrado), 'a correction that fails the check digits is not a CPF');
T::same(null, CorrecaoCpf::cpfValido('abc'), 'nor is one with letters');
T::same(null, CorrecaoCpf::cpfValido(''), 'nor an empty one');

// "Same person" means the same pasted document and the same name, where the
// name comparison ignores accents, capitals and extra spaces — the same
// folding the batch already uses for event and role names.
T::same(
    CorrecaoCpf::chave($cpfErrado, 'Ana Beatriz Souza'),
    CorrecaoCpf::chave($cpfErrado, '  ANA   beatriz  SOUZÁ '),
    'the same name in other capitals, accents and spacing is the same person'
);
T::notSame(
    CorrecaoCpf::chave($cpfErrado, 'Ana Beatriz Souza'),
    CorrecaoCpf::chave($cpfErrado, 'Bruno Carlos Souza'),
    'another name is not'
);

// --- everything below writes to the database ------------------------------------

if (!test_db_available()) {
    T::skip('CPF correction tests that need a database', 'BAJA_TEST_DB is not 1');
    return;
}

$eventos = EventoQuery::create()->orderByEventoId()->limit(2)->find();
if (count($eventos) < 2) {
    T::skip('CPF correction tests that need a database', 'need at least two events');
    return;
}
$ev  = $eventos[0]->getEventoId();
$ev2 = $eventos[1]->getEventoId();

$prefix  = 'ZZFixtureCorrecao';
$lotesCriados = [];
$cleanup = static function () use ($prefix, &$lotesCriados): void {
    foreach ($lotesCriados as $lote) {
        CertificadoLoteCorrecaoQuery::create()->filterByLoteId($lote)->delete();
    }
    ParticipanteQuery::create()->filterByNome($prefix . '%', Criteria::LIKE)->delete();
};
$cleanup();

$validador = new Validador();
$gravador  = new Gravador(test_user_id());
$mapa      = new Mapeamento([0 => 'evento', 1 => 'nome', 2 => 'funcao', 3 => 'documento']);

/** The codes of every problem on a row, to check which ones it has. */
$codigos = static fn (Linha $linha): array => array_map(static fn (Problema $p) => $p->codigo, $linha->problemas());

// The sample sheet. Ana has three certificates, all with the same mistyped
// CPF, and her name is written three slightly different ways (accents,
// capitals, a double space): she is still one person. Bruno has the SAME
// mistyped CPF — two people can share a typo, or one copied the other's row
// — so he must not be "corrected" into Ana's number. Carla is fine.
$anaCerto  = synthetic_cpf('271828182');
$anaErrado = $comErro($anaCerto);
$celulas = [
    [$ev,  $prefix . ' Ana Beatriz Testeson',   'competidor', $anaErrado],               // row 1
    [$ev,  $prefix . ' ANA BEATRIZ  TESTESON',  'juiz',       $anaErrado],               // row 2
    [$ev,  $prefix . ' Bruno Carlos Testeson',  'competidor', $anaErrado],               // row 3
    [$ev2, $prefix . ' Aná Beatriz Testeson',   'competidor', $anaErrado],               // row 4
    [$ev,  $prefix . ' Carla Duarte Testeson',  'competidor', synthetic_cpf('314159265')], // row 5
];
$brutas = array_map(static fn (array $c): array => $mapa->aplicar($c), $celulas);

// --- before correcting: the screen knows the groups -----------------------------

$semCorrecao = CorrecoesCpf::doFormulario($brutas, []);

T::ok('row 1 is offered "Corrigir CPF"', $semCorrecao->podeCorrigir(1));
T::same(1, $semCorrecao->grupo(1)['ancora'], 'and is where the field is (the first row of its group)');
T::same([1, 2, 4], $semCorrecao->grupo(1)['linhas'],
    'the screen can say beforehand which rows it will change: Ana\'s three, however her name is written');
T::same([3], $semCorrecao->grupo(1)['outroNome'],
    'and which row with the same document it will leave alone: Bruno\'s');
T::same(1, $semCorrecao->grupo(2)['ancora'], 'row 2 points at row 1 rather than having a field of its own');
T::same(3, $semCorrecao->grupo(3)['ancora'], 'Bruno is a group of his own, with his own field');
T::ok('Carla, whose CPF is fine, is not offered a correction', !$semCorrecao->podeCorrigir(5));

// --- a correction typed on one row fixes all of that person's rows --------------
//
// What used to go wrong: there was no way to do this here at all. Every one
// of rows 1, 2 and 4 would say "foreign document?" and the sheet had to be
// fixed and pasted again.

$correcoes = CorrecoesCpf::doFormulario($brutas, [1 => $anaCerto]);
$linhas    = $validador->validar($brutas, [], $correcoes);

foreach ([0, 1, 3] as $i) {
    T::same($anaCerto, $linhas[$i]->cpf, "row {$linhas[$i]->numero} now holds the corrected CPF");
    T::ok("row {$linhas[$i]->numero} no longer asks whether it is a foreign document",
        !in_array(Problema::DOCUMENTO_AMBIGUO, $codigos($linhas[$i]), true));
    T::same($anaErrado, $linhas[$i]->correcaoCpf?->original, "row {$linhas[$i]->numero} remembers what was pasted");
}

T::same(null, $linhas[2]->cpf, 'Bruno\'s row, same wrong document but another name, is left alone');
T::ok('and still asks its question', in_array(Problema::DOCUMENTO_AMBIGUO, $codigos($linhas[2]), true));
T::same(null, $linhas[2]->correcaoCpf, 'with no correction attached');
T::same(1, count($correcoes->todas()), 'one correction in all');
T::same([3], $correcoes->todas()[1]->outroNome, 'which knows it left row 3 alone, so the screen can list it');

// --- a correction that fails the check digits is refused and changes nothing -----

$recusada = CorrecoesCpf::doFormulario($brutas, [1 => $comErro($anaCerto)]);
$linhasRecusada = $validador->validar($brutas, [], $recusada);

T::same([], $recusada->todas(), 'a correction failing the check digits is not accepted');
T::ok('the operator is told why, next to the field', str_contains((string) $recusada->recusa(1), 'não é um CPF válido'));
T::same($comErro($anaCerto), $recusada->digitada(1), 'and the field shows back what they typed, so they can fix it');
foreach ($linhasRecusada as $linha) {
    T::same(null, $linha->correcaoCpf, "row {$linha->numero} is unchanged");
}
T::ok('row 1 still asks its original question', in_array(Problema::DOCUMENTO_AMBIGUO, $codigos($linhasRecusada[0]), true));
T::same(null, $linhasRecusada[0]->cpf, 'and still has no CPF: the wrong digits are never stored');

// --- fields the page never rendered are ignored ----------------------------------
//
// The form posts row numbers. A browser can post any number it likes, so a
// correction typed against row 2 (which has no field: it points at row 1)
// must do nothing, and a hidden "already accepted" value that fails the
// check digits must not sneak past the rule above.

$forjada = CorrecoesCpf::doFormulario($brutas, [2 => $anaCerto, 5 => $anaCerto, 99 => $anaCerto]);
T::same([], $forjada->todas(), 'a correction posted for a row that is not the first of its group, or not correctable, does nothing');

$ocultaRuim = CorrecoesCpf::doFormulario($brutas, [], [1 => $anaErrado]);
T::same([], $ocultaRuim->todas(), 'a hidden field carrying a CPF that fails the check digits does nothing');

// --- "É documento estrangeiro" still works as before -----------------------------
//
// The correction is an alternative to that answer, not a replacement for it.
// Bruno really might have a passport recorded as digits.

$estrangeiro = $validador->validar(
    $brutas,
    [3 => [Problema::DOCUMENTO_AMBIGUO => Problema::LER_COMO_ESTRANGEIRO]],
    $correcoes
);
T::same(null, $estrangeiro[2]->cpf, 'answering "foreign document" still keeps it out of the CPF column');
T::same($anaErrado, $estrangeiro[2]->documentoEstrangeiro, 'and records it as a foreign document, as typed');
T::ok('which answers the warning', $estrangeiro[2]->podeGravar());
T::same($anaCerto, $estrangeiro[0]->cpf, 'while Ana\'s rows keep their correction');

// --- a correction that surfaces new warnings -------------------------------------
//
// The corrected rows are validated from scratch with the right CPF. So if
// that CPF is already on file under a somewhat different name, the screen
// must now ask about the name — exactly as it would have if the sheet had
// been right from the start.

$jaRegistrada = new Participante();
$jaRegistrada->setNome($prefix . ' Ana Beatriz Testeson Silva');
$jaRegistrada->setFuncao('voluntario');
$jaRegistrada->setCpf($anaCerto);
$jaRegistrada->setEventoId($ev2);
$jaRegistrada->setCriadoPor(test_user_id());
$jaRegistrada->save();

$comExistente = $validador->validar($brutas, [], $correcoes);
T::same(1, count($comExistente[0]->existentes()),
    'after the correction, row 1 finds the participant already on file under that CPF');
T::ok('and asks about the name, which is written differently there',
    in_array(Problema::NOME_DIVERGENTE_LEVE, $codigos($comExistente[0]), true));
T::ok('a warning nobody has answered blocks the row, like any other', !$comExistente[0]->podeGravar());

// Before the correction, nothing linked these rows to her at all.
$antes = $validador->validar($brutas);
T::same([], $antes[0]->existentes(), 'without the correction the participant on file was not found');

// --- the correction survives a re-post --------------------------------------------
//
// After the first pass the field disappears (the row is fixed) and the
// correction travels as a hidden field instead. A second pass with only the
// hidden field must give the same result.

$segundaPassada = CorrecoesCpf::doFormulario($brutas, [], [1 => $anaCerto]);
T::same([1, 2, 4], $segundaPassada->todas()[1]->linhas ?? null, 'the hidden field brings the same correction back');
$linhasSegunda = $validador->validar($brutas, [], $segundaPassada);
T::same($anaCerto, $linhasSegunda[1]->cpf, 'and the rows are corrected again');

// "desfazer" (undo) drops it.
$desfeita = CorrecoesCpf::doFormulario($brutas, [], [1 => $anaCerto], [1 => '1']);
T::same([], $desfeita->todas(), 'ticking "desfazer" removes the correction');

// --- a partial commit: what goes in, what is recorded, what comes back out -------

// Rows 1, 2 and 4 now ask about the name (the participant on file). Answer
// rows 1 and 2, leave row 4 unanswered, and leave Bruno's question open too.
// A partial commit then writes rows 1, 2 and 5 and leaves 3 and 4 behind.
$respostas = [
    1 => [Problema::NOME_DIVERGENTE_LEVE => Problema::MANTER_AMBOS],
    2 => [Problema::NOME_DIVERGENTE_LEVE => Problema::MANTER_AMBOS],
];
$revisao = new Revisao($validador->validar($brutas, $respostas, $segundaPassada));

T::same([1, 2, 5], array_map(static fn (Linha $l) => $l->numero, $revisao->prontas()), 'rows 1, 2 and 5 are ready');
T::same([3, 4], array_map(static fn (Linha $l) => $l->numero, $revisao->naoProntas()), 'rows 3 and 4 are not');

$resultado = $gravador->gravar($revisao->prontas());
$lotesCriados[] = $resultado->loteId;
T::same(3, $resultado->criadas, 'the partial commit creates the three ready rows');
T::same(1, $resultado->cpfsCorrigidos, 'and reports one CPF correction');

// The certificates hold the corrected CPF.
$gravadas = Gravador::linhasDoLote($resultado->loteId);
$cpfsGravados = array_map(static fn (Participante $p) => (string) $p->getCpf(), $gravadas);
T::same(2, count(array_keys($cpfsGravados, $anaCerto, true)), 'Ana\'s two committed certificates hold the corrected CPF');

// And nothing anywhere stores the mistyped digits as a CPF — or as anything
// else, in the certificates table.
T::same(0, ParticipanteQuery::create()->filterByCpf($anaErrado)->count(), 'no certificate holds the mistyped CPF');
T::same(0, ParticipanteQuery::create()->filterByDocumentoEstrangeiro($anaErrado)->count(),
    'nor holds it as a foreign document');

// The correction is recorded with the batch: what was pasted, what replaced
// it, which rows of the sheet, who and when. Row 4 was not part of this
// commit, so it is not in this batch's record.
$registros = Gravador::correcoesDoLote($resultado->loteId);
T::same(1, count($registros), 'one correction is recorded on the batch');
T::same($anaErrado, $registros[0]->getDocumentoOriginal(), 'with the value as pasted');
T::same($anaCerto, $registros[0]->getCpfCorrigido(), 'the corrected CPF');
T::same('1,2', $registros[0]->getLinhas(), 'the rows of this batch it applied to');
T::same(test_user_id(), (int) $registros[0]->getCriadoPor(), 'who');
T::ok('and when', $registros[0]->getCriadoEm() !== null);

// The rows left behind come back out as a sheet. Row 4's correction must be
// in it — the whole point is that a correction is never lost — so its CPF
// column holds the corrected number, not the pasted one.
$tsv = Exportacao::tsv($revisao->naoProntas());
T::ok('the "não prontas" sheet carries the corrected CPF', str_contains($tsv, $anaCerto));
$linhasDoTsv = explode("\n", trim($tsv));
T::ok('Bruno\'s row, never corrected, still carries what was pasted', str_contains($linhasDoTsv[0], $anaErrado));
T::ok('Ana\'s row does not', !str_contains($linhasDoTsv[1], $anaErrado));

// Pasted back in, row 4 is a plain valid CPF now, with no question about it.
$mapaExport = new Mapeamento(Exportacao::mapeamento());
$voltaram = $validador->validar(array_map(
    static fn (array $c): array => $mapaExport->aplicar($c),
    Planilha::analisar($tsv)->linhas
));
T::same($anaCerto, $voltaram[1]->cpf, 'pasted back, Ana\'s leftover row has the corrected CPF');
T::ok('and is not asked about her document again', !in_array(Problema::DOCUMENTO_AMBIGUO, $codigos($voltaram[1]), true));

// --- the batch page shows the correction -----------------------------------------

$pagina = render_juiz_page('juiz/lote.php', test_certificados_user_id(), ['id' => $resultado->loteId]);
T::same(200, $pagina['status'], 'lote.php renders');
T::ok('and has a section for the corrected CPFs', str_contains($pagina['html'], 'CPFs corrigidos na conferência'));
T::ok('with the sheet rows', str_contains($pagina['html'], '1, 2'));
T::ok('and who corrected them', str_contains($pagina['html'], 'ZZFixtureUser'));

// --- a CPF Excel turned into 1.23457E+10 can be corrected too --------------------
//
// That one is an error, not a warning: the digits are gone. The operator is
// the only one who can bring them back, and now they can, here.

$notacao = [$mapa->aplicar([$ev, $prefix . ' Diego Esteves Testeson', 'juiz', '2.71828E+10'])];
$antesNotacao = $validador->validar($notacao);
T::ok('the Excel shape is an error', $antesNotacao[0]->temErro());
$diegoCpf = synthetic_cpf('161803398');
$depoisNotacao = $validador->validar($notacao, [], CorrecoesCpf::doFormulario($notacao, [1 => $diegoCpf]));
T::ok('corrected, the row has no error left', !$depoisNotacao[0]->temErro());
T::same($diegoCpf, $depoisNotacao[0]->cpf, 'and holds the CPF that was typed');

// --- the review page itself, as a browser would use it ------------------------------
//
// The same sample sheet, pasted into juiz/certificados_lote.php. The page is
// one form posted again and again (paste, map the columns, review); these
// posts are what a browser would send.

$usuarioDaPagina = test_certificados_user_id();
$token = csrf_da_pagina(render_juiz_page('juiz/certificados_lote.php', $usuarioDaPagina)['html']);
T::ok('the paste page has a CSRF token to send back', $token !== '');

$colado = implode("\n", array_map(static fn (array $c): string => implode("\t", $c), $celulas)) . "\n";
$formulario = [
    '_csrf'   => $token,
    'colado'  => $colado,
    'colunas' => [0 => 'evento', 1 => 'nome', 2 => 'funcao', 3 => 'documento'],
    'etapa'   => 'revisar',
];

$revisar = render_juiz_page('juiz/certificados_lote.php', $usuarioDaPagina, [], $formulario);
T::same(200, $revisar['status'], 'the review page renders');
T::ok('row 1 has a "Corrigir CPF" field', str_contains($revisar['html'], 'name="corrigir_cpf[1]"'));
T::ok('which says how many rows it will change before changing anything',
    str_contains($revisar['html'], 'Aplicar a 3 linhas com o mesmo documento e nome'));
T::ok('and names the row it will leave alone',
    str_contains($revisar['html'], 'linha 3 (' . $prefix . ' Bruno Carlos Testeson)'));
T::ok('row 2 has no field of its own: it points at row 1', !str_contains($revisar['html'], 'name="corrigir_cpf[2]"'));
T::ok('Bruno has his own field', str_contains($revisar['html'], 'name="corrigir_cpf[3]"'));

// Typing Ana's CPF and pressing the button.
$corrigido = render_juiz_page('juiz/certificados_lote.php', $usuarioDaPagina, [], $formulario + [
    'corrigir_cpf' => [1 => $anaCerto],
]);
T::ok('after the correction the page lists it', str_contains($corrigido['html'], 'CPFs corrigidos nesta conferência'));
T::ok('and carries it forward as a hidden field, so the next post keeps it',
    str_contains($corrigido['html'], 'name="correcoes[1]" value="' . $anaCerto . '"'));
T::ok('Ana\'s field is gone', !str_contains($corrigido['html'], 'name="corrigir_cpf[1]"'));
T::ok('Bruno\'s is still there', str_contains($corrigido['html'], 'name="corrigir_cpf[3]"'));
T::ok('and no longer warns about Ana\'s rows, which do not share his document any more',
    !str_contains($corrigido['html'], 'linha 1 (' . $prefix . ' Ana Beatriz Testeson)'));

// A correction that fails the check digits: refused, said so, nothing changes.
$recusadaNaPagina = render_juiz_page('juiz/certificados_lote.php', $usuarioDaPagina, [], $formulario + [
    'corrigir_cpf' => [1 => $comErro($anaCerto)],
]);
T::ok('a wrong correction is refused with a message', str_contains($recusadaNaPagina['html'], 'não é um CPF válido'));
T::ok('and nothing is listed as corrected', !str_contains($recusadaNaPagina['html'], 'CPFs corrigidos nesta conferência'));

// CSRF: the new fields are part of the same form, so a post without a valid
// token — what a forged request from another site would look like — must
// apply no correction at all, like it saves nothing else on this page.
$semToken = render_juiz_page('juiz/certificados_lote.php', $usuarioDaPagina, [], ['_csrf' => 'forjado'] + $formulario + [
    'corrigir_cpf' => [1 => $anaCerto],
]);
T::ok('a post with a forged token is refused', str_contains($semToken['html'], 'A sessão do formulário expirou'));
T::ok('and applies no correction', !str_contains($semToken['html'], 'CPFs corrigidos nesta conferência'));
T::ok('not even into a hidden field', !str_contains($semToken['html'], 'name="correcoes[1]"'));

// --- deleting the batch deletes its record of corrections -------------------------

Gravador::apagarLote($resultado->loteId);
T::same([], Gravador::correcoesDoLote($resultado->loteId), 'deleting a batch deletes its corrections with it');

$cleanup();
