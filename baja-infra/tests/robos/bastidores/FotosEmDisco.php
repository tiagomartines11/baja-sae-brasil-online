<?php
declare(strict_types=1);

namespace Robos;

use Baja\Arquivo\Armazens;
use Baja\Pessoa\Banco;
use RuntimeException;

/**
 * The files of the volunteers' photos, which are outside the database: two
 * for each photo, a large and a small one.
 *
 * WHOSE A FILE IS. Only the database knows: the file is called after the code
 * in pessoa_foto. A file whose code is in no row is nobody's. It is what is
 * left when a photo is replaced and the server stops in the middle, and the
 * system's daily command deletes it. It is never ours to delete.
 */
final class FotosEmDisco
{
    private const PASTA = 'fotos';
    private const QUADRADOS = 10;

    public function __construct(private Banco $banco, private Armazens $armazens)
    {
    }

    /**
     * @param string $nossas the SQL condition of the robots' people
     * @return array{robos: list<array{string, string}>, outros: list<array{string, string}>, sem_dono: int} each file as [store, name]; sem_dono: how many of "outros" are nobody's
     */
    public function listar(string $nossas): array
    {
        $dono = [];
        foreach ($this->banco->linhas("SELECT armazem, codigo, $nossas AS nossa FROM pessoa_foto") as $f) {
            $dono["{$f['armazem']}:{$f['codigo']}"] = (bool) $f['nossa'];
        }
        $arquivos = ['robos' => [], 'outros' => [], 'sem_dono' => 0];
        foreach ($this->armazens->nomes() as $armazem) {
            foreach (array_keys($this->armazens->pelo($armazem)->listar(self::PASTA)) as $nome) {
                $nossa = $dono["$armazem:" . self::codigo($nome)] ?? null;
                $arquivos[$nossa === true ? 'robos' : 'outros'][] = [$armazem, $nome];
                $arquivos['sem_dono'] += $nossa === null ? 1 : 0;
            }
        }
        return $arquivos;
    }

    /** @param list<array{string, string}> $arquivos @return int how many are still there: the folder may refuse */
    public function apagar(array $arquivos): int
    {
        foreach ($arquivos as [$armazem, $nome]) {
            try {
                $this->armazens->pelo($armazem)->apagar($nome);
            } catch (RuntimeException) {
                // It is counted below, with any other that stayed.
            }
        }
        return count($arquivos) - count($this->sumiram($arquivos));
    }

    /** @param list<array{string, string}> $arquivos @return list<array{string, string}> the ones that are not there any more */
    public function sumiram(array $arquivos): array
    {
        $ha = [];
        foreach ($this->armazens->nomes() as $armazem) {
            $ha[$armazem] = $this->armazens->pelo($armazem)->listar(self::PASTA);
        }
        return array_values(array_filter($arquivos, static fn(array $a): bool => !isset($ha[$a[0]][$a[1]])));
    }

    /** @param array{string, string} $arquivo is there a photo that says it is this one? */
    public function deAlguem(array $arquivo): bool
    {
        return $this->banco->valor('SELECT 1 FROM pessoa_foto WHERE armazem = ? AND codigo = ?', [$arquivo[0], self::codigo($arquivo[1])]) !== null;
    }

    /** The robot whose drawing this is ("robo-017"), from both sizes; null when they are not there, or are something else. */
    public function robo(string $armazem, string $codigo): ?string
    {
        $numeros = array_map(function (string $tamanho) use ($armazem, $codigo): ?int {
            $conteudo = $this->armazens->pelo($armazem)->ler(self::PASTA . '/' . substr($codigo, 0, 2) . "/$codigo-$tamanho.jpg");
            return $conteudo === null ? null : self::numeroNoDesenho($conteudo);
        }, ['grande', 'pequena']);
        return $numeros[0] !== null && $numeros[0] === $numeros[1] ? sprintf('robo-%03d', $numeros[0]) : null;
    }

    /** The bottom of each drawing has ten squares, black (0) or white (1): the robot's number in binary. See robos/foto.ts. */
    private static function numeroNoDesenho(string $jpeg): ?int
    {
        $foto = @imagecreatefromstring($jpeg);
        if ($foto === false) {
            return null;
        }
        $numero = 0;
        for ($i = 0; $i < self::QUADRADOS; $i++) {
            $cor = imagecolorsforindex($foto, imagecolorat($foto, (int) (($i + 0.5) / self::QUADRADOS * imagesx($foto)), (int) (0.95 * imagesy($foto))));
            $numero = $numero * 2 + ($cor['green'] > 127 ? 1 : 0);
        }
        return $numero;
    }

    /** "fotos/ab/abcd-grande.jpg" => "abcd" */
    private static function codigo(string $nome): string
    {
        return explode('-', basename($nome))[0];
    }
}
