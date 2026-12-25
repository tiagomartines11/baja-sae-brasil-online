<?php
declare(strict_types=1);

namespace Baja\Voluntario\Importacao;

use Baja\Certificado\Insercao\Texto;
use Baja\Certificado\Nome;
use Baja\Pessoa\Recusado;

/**
 * A spreadsheet saved as CSV (or TSV), as the imports read it (BAJAAPP-119).
 *
 * Rows keep the number they have in the spreadsheet, so "linha 12" can be
 * found there. A cell with a line break inside is still one row.
 *
 * TWO HEADER ROWS. In the allocation spreadsheet the first row names a group
 * ("Alocação 2026") over several columns, and the second one each column
 * ("5ª"). The group is written only over its first column, so it is carried
 * to the right. Such a column is called "Alocação 2026 > 5ª". With one header
 * row, or for a column with nothing in the second, it is just its name.
 */
final class Tabela
{
    /**
     * @param array<int, array{grupo: string, nome: string}> $colunas
     * @param array<int, list<string>> $linhas spreadsheet row number => cells
     */
    private function __construct(private array $colunas, public readonly array $linhas, public readonly string $sha256)
    {
    }

    public static function ler(string $caminho, int $cabecalhos = 1): self
    {
        $texto = is_file($caminho) ? file_get_contents($caminho) : false;
        if ($texto === false) {
            throw new Recusado(Recusado::NAO_EXISTE, 'Não consegui ler a planilha.');
        }
        $sha256 = hash('sha256', $texto);
        $texto = (string) preg_replace('/^\xEF\xBB\xBF/', '', $texto);
        if (!mb_check_encoding($texto, 'UTF-8')) {
            $texto = mb_convert_encoding($texto, 'UTF-8', 'Windows-1252'); // Excel's "CSV" in Brazil
        }
        $registros = self::registros($texto);
        if (count($registros) < $cabecalhos || !in_array($cabecalhos, [1, 2], true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'A planilha não tem as linhas de cabeçalho esperadas (1 ou 2).');
        }
        $colunas = [];
        $grupo = '';
        foreach (range(0, max(array_map('count', array_slice($registros, 0, $cabecalhos))) - 1) as $i) {
            $primeira = $registros[0][$i] ?? '';
            $segunda = $cabecalhos === 2 ? ($registros[1][$i] ?? '') : '';
            $grupo = $primeira !== '' ? $primeira : $grupo;
            $colunas[$i] = $segunda === '' ? ['grupo' => '', 'nome' => $primeira] : ['grupo' => $grupo, 'nome' => $segunda];
        }
        $linhas = [];
        foreach (array_slice($registros, $cabecalhos) as $i => $celulas) {
            $linhas[$i + $cabecalhos + 1] = $celulas;
        }
        return new self($colunas, $linhas, $sha256);
    }

    /**
     * Which column is this? Capitals, accents and extra spaces don't matter.
     *
     * @param string $referencia "Nome", or "Alocação 2026 > 5ª"
     */
    public function coluna(string $referencia): int
    {
        $partes = array_map(self::chave(...), explode(' > ', $referencia, 2));
        $achadas = array_keys(array_filter($this->colunas, static fn(array $c) => count($partes) === 2
            ? self::chave($c['grupo']) === $partes[0] && self::chave($c['nome']) === $partes[1]
            : self::chave($c['nome']) === $partes[0]));
        return match (count($achadas)) {
            1 => $achadas[0],
            0 => throw new Recusado(Recusado::NAO_EXISTE, "A planilha não tem a coluna \"$referencia\" que está no mapa."),
            default => throw new Recusado(Recusado::VALOR_INVALIDO, "A planilha tem mais de uma coluna \"$referencia\": use \"Grupo > Coluna\", ou mude um dos nomes."),
        };
    }

    /** The form in which two labels are compared: no accents, capitals or extra spaces. */
    public static function chave(string $texto): string
    {
        return trim(Texto::normalizarEspacos(Nome::fold($texto)));
    }

    /** @return list<list<string>> */
    private static function registros(string $texto): array
    {
        $primeira = strtok($texto, "\r\n") ?: '';
        $separador = ';';
        foreach ([',', "\t"] as $candidato) {
            if (substr_count($primeira, $candidato) > substr_count($primeira, $separador)) {
                $separador = $candidato;
            }
        }
        $arquivo = fopen('php://temp', 'r+');
        fwrite($arquivo, $texto);
        rewind($arquivo);
        $registros = [];
        while (($celulas = fgetcsv($arquivo, null, $separador, '"', '')) !== false) {
            $registros[] = array_map(static fn(?string $c) => Texto::limpar((string) $c), $celulas);
        }
        fclose($arquivo);
        return $registros;
    }
}
