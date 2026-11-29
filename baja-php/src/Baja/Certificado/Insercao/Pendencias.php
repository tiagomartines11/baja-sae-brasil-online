<?php

namespace Baja\Certificado\Insercao;

use Baja\Certificado\Token;

/**
 * "Baixar linhas com erro": the rows of a batch that still need attention,
 * as a CSV file to fix in Excel and send back as a new batch (BAJAAPP-104,
 * addendum 2).
 *
 * The file has the same columns, in the same order, as the sheet that was
 * pasted, so it lines up with the original in Excel, plus one last column,
 * `erro`, saying what is wrong in Portuguese. The first line is a header
 * naming the field each column was mapped to ("evento", "nome", "cpf"...,
 * blank for a column the paste ignored) and ending in "erro".
 *
 * That header is what lets the file come back cleanly. When a paste or an
 * uploaded file starts with it, lerExportada() drops the header and the
 * `erro` column and maps the columns from the header, so the person
 * uploading it has nothing to re-map and the reasons never become data.
 *
 * Which rows: every row that could not be written right now — an error, or
 * a warning nobody has answered (Revisao::naoProntas()). A row the operator
 * already sorted out on the review screen (a warning answered, a CPF
 * corrected) is not in the file; it is ready, and goes in with the batch.
 */
final class Pendencias
{
    /** The name of the last column, with the reasons. */
    public const COLUNA_ERRO = 'erro';

    /** Excel in Brazil opens a CSV with this separator in columns. */
    private const SEPARADOR = ';';

    /** Without a byte-order mark Excel reads UTF-8 as Windows-1252 and garbles the accents. */
    private const BOM = "\xEF\xBB\xBF";

    /** How the reasons for one row are joined in the `erro` cell. */
    private const ENTRE_MOTIVOS = ' | ';

    /**
     * The CSV for the rows that still need attention.
     *
     * @param array<int, Linha> $linhas     the rows to export, normally Revisao::naoProntas()
     * @param Planilha          $planilha   the paste the rows came from, for their cells as pasted
     * @param Mapeamento        $mapeamento how its columns were mapped, for the header and to
     *                                      know which cell holds the document
     */
    public static function csv(array $linhas, Planilha $planilha, Mapeamento $mapeamento): string
    {
        $largura = max($planilha->largura(), $mapeamento->colunasEsperadas());

        $cabecalho = [];
        for ($c = 0; $c < $largura; $c++) {
            $cabecalho[] = $mapeamento->campoDaColuna($c);
        }
        $cabecalho[] = self::COLUNA_ERRO;

        $saida = fopen('php://memory', 'r+');
        fwrite($saida, self::BOM);
        fputcsv($saida, $cabecalho, self::SEPARADOR, '"', '', "\r\n");

        foreach ($linhas as $linha) {
            $celulas = $planilha->linhas[$linha->numero - 1] ?? [];

            $campos = [];
            for ($c = 0; $c < $largura; $c++) {
                $campos[] = self::celula(
                    $linha,
                    $mapeamento->campoDaColuna($c),
                    (string) ($celulas[$c] ?? '')
                );
            }
            $campos[] = self::semFormula(self::motivos($linha));

            fputcsv($saida, $campos, self::SEPARADOR, '"', '', "\r\n");
        }

        rewind($saida);
        $csv = (string) stream_get_contents($saida);
        fclose($saida);

        return $csv;
    }

    /** `lote-<id>-pendencias.csv`, or without the id if it is not one. */
    public static function nomeArquivo(string $lote): string
    {
        return Token::isWellFormed($lote) ? 'lote-' . $lote . '-pendencias.csv' : 'lote-pendencias.csv';
    }

    /**
     * Why a row still needs attention, in the words the review screen uses:
     * its errors, then the warnings nobody has answered yet.
     */
    public static function motivos(Linha $linha): string
    {
        $motivos = [];

        foreach ($linha->erros() as $problema) {
            $motivos[] = $problema->mensagem;
        }

        foreach ($linha->avisos() as $problema) {
            if ($linha->resolucao($problema->codigo) === null) {
                $motivos[] = $problema->mensagem;
            }
        }

        return implode(self::ENTRE_MOTIVOS, $motivos);
    }

    /**
     * A file uploaded on the paste page, turned into the tab-separated text
     * the page works with (the same thing a paste out of Excel gives).
     *
     * Accepts the CSV this class writes, and what Excel writes when it is
     * saved again: separated by `;` (Excel in Brazil) or `,`, with or without
     * a byte-order mark, and in Windows-1252 rather than UTF-8 when it was
     * saved as plain "CSV" instead of "CSV UTF-8". A file that is already
     * tab-separated is used as it is.
     */
    public static function paraColagem(string $arquivo): string
    {
        if (str_starts_with($arquivo, self::BOM)) {
            $arquivo = substr($arquivo, strlen(self::BOM));
        }

        if (!mb_check_encoding($arquivo, 'UTF-8')) {
            $arquivo = (string) mb_convert_encoding($arquivo, 'UTF-8', 'Windows-1252');
        }

        $primeira = strtok($arquivo, "\n");
        if ($primeira === false || str_contains($primeira, "\t")) {
            return $arquivo;
        }

        $separador = substr_count($primeira, ';') >= substr_count($primeira, ',') ? ';' : ',';

        $entrada = fopen('php://memory', 'r+');
        fwrite($entrada, $arquivo);
        rewind($entrada);

        $saida = '';
        while (($campos = fgetcsv($entrada, 0, $separador, '"', '')) !== false) {
            if ($campos === [null]) {
                continue;
            }

            $saida .= implode("\t", array_map(
                static fn ($campo): string => self::paraTsv(self::semProtecao((string) $campo)),
                $campos
            )) . "\n";
        }
        fclose($entrada);

        return $saida;
    }

    /**
     * A paste or file that is one of these exports coming back.
     *
     * Recognised by its header: the last cell is "erro" and every other one
     * is a field name or blank. Then the header row and the `erro` column are
     * dropped — the upload ignores the reasons — and the mapping is read from
     * the header, so the operator does not have to map the columns again.
     *
     * @return array{planilha: Planilha, mapeamento: Mapeamento}|null null for any other paste
     */
    public static function lerExportada(Planilha $planilha): ?array
    {
        $cabecalho = $planilha->linhas[0] ?? null;

        if ($cabecalho === null) {
            return null;
        }

        // Excel may keep trailing empty cells, and a header with nothing but
        // "erro" in it carries no mapping worth trusting.
        while ($cabecalho !== [] && end($cabecalho) === '') {
            array_pop($cabecalho);
        }

        $colunaErro = count($cabecalho) - 1;

        if ($colunaErro < 1 || mb_strtolower($cabecalho[$colunaErro], 'UTF-8') !== self::COLUNA_ERRO) {
            return null;
        }

        $colunas = [];
        for ($c = 0; $c < $colunaErro; $c++) {
            $campo = mb_strtolower($cabecalho[$c], 'UTF-8');

            if ($campo !== '' && !in_array($campo, Mapeamento::CAMPOS, true)) {
                return null;
            }

            $colunas[$c] = $campo;
        }

        return [
            'planilha'   => $planilha->semCabecalhoNemColuna($colunaErro),
            'mapeamento' => new Mapeamento($colunas),
        ];
    }

    /**
     * One cell of an exported row.
     *
     * The value as pasted, so the file matches the sheet the operator has
     * open — except the document of a row whose CPF was corrected on the
     * review screen, which carries the corrected CPF: a correction is never
     * lost on the way out.
     */
    private static function celula(Linha $linha, string $campo, string $valor): string
    {
        $documento = in_array($campo, Mapeamento::CAMPOS_DOCUMENTO, true);

        if ($documento && $linha->correcaoCpf !== null && $campo !== 'passaporte') {
            $valor = $linha->correcaoCpf->cpf;
        }

        if ($documento && preg_match('/\A\d+\z/', $valor) === 1) {
            // Opened in Excel, a column of digits becomes a column of numbers:
            // the leading zeros go, and an eleven-digit CPF shows as
            // 1,23457E+10 — the very value this page refuses, because its
            // digits are gone. ="…" makes Excel keep it as text; the value
            // copied or saved from the cell is the digits alone, and
            // paraColagem() unwraps it if the file comes back untouched.
            return '="' . $valor . '"';
        }

        return self::semFormula($valor);
    }

    /**
     * Text a spreadsheet would run as a formula (a cell starting with =, +,
     * - or @), kept as text with a leading apostrophe, as the lap-count CSV
     * export does (Baja\Contagem\Review\CsvExport::safeCell).
     */
    private static function semFormula(string $valor): string
    {
        if (!is_numeric($valor) && preg_match('/\A[=+\-@\t\r]/', $valor) === 1) {
            return "'" . $valor;
        }

        return $valor;
    }

    /** Undo semFormula() and the ="…" wrapper, for a file coming back untouched. */
    private static function semProtecao(string $valor): string
    {
        if (preg_match('/\A="(.*)"\z/s', $valor, $m) === 1) {
            return $m[1];
        }

        if (preg_match('/\A\'[=+\-@]/', $valor) === 1) {
            return substr($valor, 1);
        }

        return $valor;
    }

    /** One cell as Excel would put it on the clipboard: quoted only if it must be. */
    private static function paraTsv(string $valor): string
    {
        if (strpbrk($valor, "\t\n\r\"") === false) {
            return $valor;
        }

        return '"' . str_replace('"', '""', $valor) . '"';
    }
}
