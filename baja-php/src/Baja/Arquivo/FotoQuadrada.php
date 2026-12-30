<?php
declare(strict_types=1);

namespace Baja\Arquivo;

use Baja\Perfil\Entrada;
use GdImage;

/**
 * Turns what somebody sent into the two photos we keep (BAJAAPP-141).
 *
 * WE NEVER KEEP THE FILE ITSELF. A photo from a phone carries things that
 * cannot be seen in it, such as the place where it was taken. A file may also
 * be a photo and something else at once. So the picture is opened, and drawn
 * again on an empty one: only what can be seen passes.
 *
 * THE SIZE IS CHECKED BEFORE OPENING. A small file can hold an enormous
 * picture, which would take all of the server's memory. Open, a picture of 4
 * million pixels takes about 20 MB. The page sends 1.4 million at most (1200
 * by 1200), so nobody who uses it notices the limit.
 */
final class FotoQuadrada
{
    public const CAMPO = 'foto';
    /** The name of each one we keep => the most pixels on each side. */
    public const LADOS = ['grande' => 1200, 'pequena' => 256];
    public const TIPO = 'image/jpeg';

    public const BYTES = 2 * 1024 * 1024;
    public const PIXELS = 4_000_000;
    /** The least on each side, or the small one would have to be enlarged. */
    public const MINIMO = 256;
    private const QUALIDADE = 82;

    /**
     * @return array{grande: string, pequena: string} two JPEGs
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas
     */
    public static function fazer(#[\SensitiveParameter] string $arquivo): array
    {
        if (strlen($arquivo) > self::BYTES) {
            throw self::erro('A foto pode ter até 2 MB. Escolha uma menor.');
        }
        // By what is inside. The name of the file, and what the browser says it is, can be anything.
        [$largura, $altura, $tipo] = @getimagesizefromstring($arquivo) ?: [0, 0, 0];
        if (!in_array($tipo, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw self::erro('Escolha uma foto em JPEG, PNG ou WebP.');
        }
        if ($largura * $altura > self::PIXELS) {
            throw self::erro('Esta foto é grande demais. Use uma com até 4 megapixels.');
        }
        if (min($largura, $altura) < self::MINIMO) {
            throw self::erro('Esta foto é pequena demais. Use uma com pelo menos ' . self::MINIMO . ' pixels de cada lado.');
        }
        $original = @imagecreatefromstring($arquivo);
        if ($original === false) {
            throw self::erro('Não conseguimos abrir esta foto. Tente com outra.');
        }
        $lado = min($largura, $altura);
        $grande = self::quadrado($original, intdiv($largura - $lado, 2), intdiv($altura - $lado, 2), $lado, min(self::LADOS['grande'], $lado));
        unset($original);
        // After the cut: turning a square of 1200 takes much less memory than turning the original.
        $grande = self::virar($grande, $tipo === IMAGETYPE_JPEG ? self::orientacao($arquivo) : 1);
        return ['grande' => self::jpeg($grande), 'pequena' => self::jpeg(self::quadrado($grande, 0, 0, imagesx($grande), self::LADOS['pequena']))];
    }

    /** A square piece of $de, drawn on an empty white picture. What was transparent becomes white. */
    private static function quadrado(GdImage $de, int $x, int $y, int $lado, int $novoLado): GdImage
    {
        $nova = imagecreatetruecolor($novoLado, $novoLado);
        imagefill($nova, 0, 0, imagecolorallocate($nova, 255, 255, 255));
        imagecopyresampled($nova, $de, 0, 0, $x, $y, $novoLado, $novoLado, $lado, $lado);
        return $nova;
    }

    /**
     * A phone may store a photo lying down, with a note that says how to turn
     * it: a number from 1 (nothing to do) to 8. The note is not kept, so the
     * photo has to be turned now.
     */
    private static function orientacao(string $arquivo): int
    {
        $memoria = fopen('php://memory', 'r+b');
        fwrite($memoria, $arquivo);
        rewind($memoria);
        $notas = @exif_read_data($memoria);
        fclose($memoria);
        return is_array($notas) ? (int) ($notas['Orientation'] ?? 1) : 1;
    }

    private static function virar(GdImage $foto, int $orientacao): GdImage
    {
        // GD turns to the left: 270 is a quarter turn to the right.
        $graus = [3 => 180, 5 => 270, 6 => 270, 7 => 270, 8 => 90][$orientacao] ?? 0;
        $espelho = [2 => IMG_FLIP_HORIZONTAL, 4 => IMG_FLIP_VERTICAL, 5 => IMG_FLIP_HORIZONTAL, 7 => IMG_FLIP_VERTICAL][$orientacao] ?? null;
        $foto = $graus === 0 ? $foto : imagerotate($foto, $graus, 0);
        if ($espelho !== null) {
            imageflip($foto, $espelho);
        }
        return $foto;
    }

    private static function jpeg(GdImage $foto): string
    {
        ob_start();
        imagejpeg($foto, null, self::QUALIDADE);
        return (string) ob_get_clean();
    }

    private static function erro(string $mensagem): \Throwable
    {
        return Entrada::erro(self::CAMPO, $mensagem);
    }
}
