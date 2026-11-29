<?php
/**
 * "Baixar linhas com erro" on the batch review screen (BAJAAPP-104,
 * addendum 2).
 *
 * The situation: a batch is pasted, some rows have problems (an unknown
 * role, a CPF that fails its check digits, ...), and the person reviewing
 * it wants those rows as a file to fix in Excel and send back as a new
 * batch. These tests check:
 *
 * - only the rows still needing attention are in the file — not the good
 *   ones, and not the ones already fixed on the screen (a CPF corrected);
 * - the file has the pasted sheet's columns, in its order, plus `erro`;
 * - it is the kind of CSV Excel in Brazil opens properly (UTF-8 with a
 *   byte-order mark, `;` between columns) and does not turn CPFs into
 *   1,23457E+10;
 * - fixed and sent back, it goes in cleanly, and the `erro` column is
 *   ignored rather than read as data.
 *
 * CPFs come from synthetic_cpf() (lib.php): never a real one.
 */

use Baja\Certificado\Insercao\CorrecoesCpf;
use Baja\Certificado\Insercao\Mapeamento;
use Baja\Certificado\Insercao\Pendencias;
use Baja\Certificado\Insercao\Planilha;
use Baja\Certificado\Insercao\Problema;
use Baja\Certificado\Insercao\Revisao;
use Baja\Certificado\Insercao\Validador;
use Baja\Certificado\Token;
use Baja\Model\EventoQuery;

T::group('pendencias');

T::same('lote-' . str_repeat('A', 22) . '-pendencias.csv', Pendencias::nomeArquivo(str_repeat('A', 22)),
    'the file is named after the batch: lote-<id>-pendencias.csv');
T::same('lote-pendencias.csv', Pendencias::nomeArquivo('../../etc'), 'and a value that is not a batch id never reaches the name');

if (!test_db_available()) {
    T::skip('pending-rows export tests', 'BAJA_TEST_DB is not 1');
    return;
}

$evento = EventoQuery::create()->findOne();
if (!$evento) {
    T::skip('pending-rows export tests', 'no events');
    return;
}
$ev = $evento->getEventoId();

$prefix    = 'ZZFixturePendencias';
$validador = new Validador();

// The pasted sheet. Five columns: event, name, role, document, and a notes
// column the operator mapped to nothing (the review ignores it, but the
// file has to give it back, or it would not line up with their sheet).
$cpfBom     = synthetic_cpf('100200300');
$cpfCerto   = synthetic_cpf('400500600');
$cpfErrado  = substr($cpfCerto, 0, 10) . (string) (((int) substr($cpfCerto, -1) + 1) % 10);
$zeroAFrente = synthetic_cpf('001002003');
$colado = implode("\n", [
    "$ev\t$prefix Ana Valida Testeson\tcompetidor\t$cpfBom\tobs 1",          // row 1: fine
    "$ev\t$prefix Bruno Funcao Testeson\tinventada\t$zeroAFrente\tobs 2",     // row 2: unknown role (an error)
    "$ev\t$prefix Carla Typo Testeson\tcompetidor\t$cpfErrado\tobs 3",        // row 3: mistyped CPF, corrected below
    "$ev\t$prefix Diego Typo Testeson\tjuiz\t$cpfErrado\tobs 4",              // row 4: same typo, another person, left open
]) . "\n";
$planilha   = Planilha::analisar($colado);
$mapeamento = new Mapeamento([0 => 'evento', 1 => 'nome', 2 => 'funcao', 3 => 'documento', 4 => '']);
$brutas     = array_map(static fn (array $c): array => $mapeamento->aplicar($c), $planilha->linhas);

// Carla's CPF is corrected on the screen; Diego's (same typo, other name) is not.
$correcoes = CorrecoesCpf::doFormulario($brutas, [3 => $cpfCerto]);
$revisao   = new Revisao($validador->validar($brutas, [], $correcoes));

$csv = Pendencias::csv($revisao->naoProntas(), $planilha, $mapeamento);

// --- the format Excel in Brazil expects --------------------------------------------

T::ok('the file starts with a UTF-8 byte-order mark, or Excel garbles the accents', str_starts_with($csv, "\xEF\xBB\xBF"));
$linhasDoCsv = explode("\r\n", rtrim(substr($csv, 3), "\r\n"));
T::same('evento;nome;funcao;documento;;erro', $linhasDoCsv[0],
    'the header names each column\'s field, in the pasted order, blank for the ignored one, then "erro"');

// --- only the rows that still need attention ----------------------------------------

T::same(3, count($linhasDoCsv), 'a header and two rows: Bruno\'s and Diego\'s');
T::ok('the valid row is not in the file', !str_contains($csv, 'Ana Valida'));
T::ok('nor the row whose CPF was corrected on the screen', !str_contains($csv, 'Carla Typo'));
// Read back the way Excel reads it: `;` between cells, "..." around a cell
// that has spaces or quotes in it.
$bruno = str_getcsv($linhasDoCsv[1], ';', '"', '');
T::same([$ev, $prefix . ' Bruno Funcao Testeson', 'inventada'], array_slice($bruno, 0, 3),
    'Bruno\'s row is there, its cells as pasted and in the pasted order');
T::same('obs 2', $bruno[4], 'with the ignored notes column given back');
T::same(6, count($bruno), 'five pasted columns and the reason: nothing more');
T::ok('the reason is in Portuguese in the last column', str_contains($linhasDoCsv[1], 'Não existe a função'));
T::ok('Diego\'s reason is the unanswered CPF question', str_contains($linhasDoCsv[2], 'não passa na verificação'));

// --- CPFs survive being opened in Excel ---------------------------------------------
//
// A column of digits opened in Excel becomes numbers: "00100200300" loses its
// zeros and an eleven-digit CPF shows as 1,23457E+10, whose digits are gone.
// The file wraps a digits-only document as ="…", which Excel keeps as text.

T::same('="' . $zeroAFrente . '"', $bruno[3], 'a digits-only document is written as ="…", so Excel keeps it as text');

// --- a row corrected on the screen but still pending carries the corrected CPF -------

$comOutroErro = array_map(static fn (array $c): array => $mapeamento->aplicar($c), Planilha::analisar(
    "$ev\t$prefix Elena Typo Testeson\tinventada\t$cpfErrado\tobs 5\n"
)->linhas);
$elena = (new Revisao($validador->validar(
    $comOutroErro,
    [],
    CorrecoesCpf::doFormulario($comOutroErro, [1 => $cpfCerto])
)))->naoProntas();
$csvElena = Pendencias::csv($elena, Planilha::analisar("$ev\t$prefix Elena Typo Testeson\tinventada\t$cpfErrado\tobs 5\n"), $mapeamento);
T::ok('a corrected row still pending for another reason keeps the correction in the file', str_contains($csvElena, $cpfCerto));
T::ok('and not the mistyped CPF', !str_contains($csvElena, $cpfErrado));

// --- fixed in Excel and sent back, it goes in cleanly --------------------------------
//
// What the operator does with the file: open it, fix the role on Bruno's row,
// type Diego's right CPF over the wrong one, save, and upload it. The
// reasons are still in the `erro` column — nobody deletes them — and must
// be ignored.

$diegoCerto = synthetic_cpf('700800900');
$corrigido = str_replace(
    [';inventada;', '"=""' . $cpfErrado . '"""'],
    [';juiz;', $diegoCerto],
    $csv
);

$colagem = Pendencias::paraColagem($corrigido);
$devolvida = Planilha::analisar($colagem);
$lida = Pendencias::lerExportada($devolvida);

T::ok('the file is recognised as one of these exports', $lida !== null);
T::same(2, count($lida['planilha']->linhas), 'its header is not read as a participant');
T::same(5, $lida['planilha']->largura(), 'and its erro column is gone: the sheet is as wide as the original');
T::same(['evento', 'nome', 'funcao', 'documento', ''], $lida['mapeamento']->colunas(), 'the columns come back already mapped');
T::ok('which is a complete mapping', $lida['mapeamento']->valido());

$devolvidas = array_map(static fn (array $c): array => $lida['mapeamento']->aplicar($c), $lida['planilha']->linhas);
$revisaoDevolvida = new Revisao($validador->validar($devolvidas));
T::ok('fixed, every row is ready to be created', $revisaoDevolvida->podeGravar());
T::same($zeroAFrente, $revisaoDevolvida->linhas[0]->cpf, 'Bruno\'s CPF came back with its leading zeros, from the ="…" cell');
T::same($diegoCerto, $revisaoDevolvida->linhas[1]->cpf, 'and Diego has the CPF typed in Excel');
foreach ($revisaoDevolvida->linhas as $linha) {
    T::ok("row {$linha->numero} has nothing from the erro column in it",
        !str_contains($linha->nomeBruto . $linha->funcaoBruta . $linha->documentoBruto, 'verificação'));
}

// The same file saved by Excel as plain "CSV" (Windows-1252, no BOM), and
// with commas, as a non-Brazilian Excel saves it, reads the same.
$windows = mb_convert_encoding(substr(str_replace(';', ',', $corrigido), 3), 'Windows-1252', 'UTF-8');
$lidaWindows = Pendencias::lerExportada(Planilha::analisar(Pendencias::paraColagem($windows)));
T::ok('a Windows-1252, comma-separated copy is recognised too', $lidaWindows !== null);
T::same($prefix . ' Bruno Funcao Testeson', $lidaWindows['planilha']->linhas[0][1] ?? null, 'with the accents and names intact');

// An ordinary paste is not mistaken for one of these files.
T::same(null, Pendencias::lerExportada($planilha), 'an ordinary paste is left as it is');
T::same(null, Pendencias::lerExportada(Planilha::analisar("Data\tObservação\terro\n")),
    'a header ending in "erro" whose other cells are not field names is not one of ours');

// --- the button on the page --------------------------------------------------------

$usuario = test_certificados_user_id();
$token = csrf_da_pagina(render_juiz_page('juiz/certificados_lote.php', $usuario)['html']);
$formulario = [
    '_csrf'        => $token,
    'colado'       => $colado,
    'colunas'      => [0 => 'evento', 1 => 'nome', 2 => 'funcao', 3 => 'documento', 4 => ''],
    'corrigir_cpf' => [3 => $cpfCerto],
    'lote_alvo'    => Token::generate(),
];

$pagina = render_juiz_page('juiz/certificados_lote.php', $usuario, [], $formulario + ['etapa' => 'revisar']);
T::ok('the review page offers "Baixar linhas com erro" with the count', str_contains($pagina['html'], 'Baixar linhas com erro (2)'));

$download = render_juiz_page('juiz/certificados_lote.php', $usuario, [], $formulario + ['etapa' => 'baixar_pendencias']);
T::same($csv, $download['html'], 'pressing it sends exactly that file instead of a page');

// The upload page reads one of these files in place of a paste: posted as
// the paste, it opens on the mapping step with the columns already mapped.
$upload = render_juiz_page('juiz/certificados_lote.php', $usuario, [], ['_csrf' => $token, 'colado' => $colagem]);
T::ok('pasted back, the page reads 2 rows, not 3', str_contains($upload['html'], '2 linhas'));
T::ok('with the document column already mapped', preg_match('/<option value="documento"\s+selected/', $upload['html']) === 1);
