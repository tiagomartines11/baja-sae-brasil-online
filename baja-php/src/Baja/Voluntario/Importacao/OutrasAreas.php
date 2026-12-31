<?php
declare(strict_types=1);

namespace Baja\Voluntario\Importacao;

use Baja\Certificado\Insercao\Texto;

/** The areas of expertise of a spreadsheet that are not in our list, as one text for pessoa.outras_areas (BAJAAPP-173). */
final class OutrasAreas
{
    /**
     * "Solda", "robótica, solda" become "Solda, robótica": separated by
     * commas, and each only once, whatever the capitals and accents.
     *
     * @param string[] $areas
     * @return array{0: string, 1: bool} the text, and whether everything fit in it
     */
    public static function juntar(#[\SensitiveParameter] array $areas, int $maximo): array
    {
        $umaVez = [];
        foreach (explode(',', implode(',', $areas)) as $area) {
            $area = Texto::normalizarEspacos(Texto::limpar($area));
            if ($area !== '') {
                $umaVez[Tabela::chave($area)] ??= $area;
            }
        }
        $texto = implode(', ', $umaVez);
        if (mb_strlen($texto) <= $maximo) {
            return [$texto, true];
        }
        // One letter more, to see whether an area, or a word, ends exactly there.
        $inicio = mb_substr($texto, 0, $maximo + 1);
        $fim = mb_strrpos($inicio, ',') ?: mb_strrpos($inicio, ' ') ?: $maximo;
        return [mb_substr($inicio, 0, $fim), false];
    }
}
