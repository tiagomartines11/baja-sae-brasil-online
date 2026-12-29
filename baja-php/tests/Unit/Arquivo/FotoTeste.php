<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Arquivo;

use GdImage;

/** Made-up pictures for the tests: coloured squares, never a photo of somebody (BAJAAPP-141). */
final class FotoTeste
{
    /** One colour, in "jpeg", "png", "webp" or "gif". */
    public static function lisa(int $largura, int $altura, string $tipo = 'jpeg', array $cor = [200, 30, 30]): string
    {
        $foto = imagecreatetruecolor($largura, $altura);
        imagefill($foto, 0, 0, imagecolorallocate($foto, ...$cor));
        return self::arquivo($foto, $tipo);
    }

    /** A very large JPEG, all red. Made with a list of colours, which takes a quarter of the memory. As a file it is like any other. */
    public static function enorme(int $largura, int $altura): string
    {
        $foto = imagecreate($largura, $altura);
        imagecolorallocate($foto, 200, 30, 30);
        return self::arquivo($foto);
    }

    public static function arquivo(GdImage $foto, string $tipo = 'jpeg'): string
    {
        ob_start();
        ("image$tipo")($foto);
        return (string) ob_get_clean();
    }

    /**
     * The same JPEG with the notes that a phone writes in it: how to turn it,
     * and a text, here in the place of where the photo was taken.
     *
     * A JPEG is a row of blocks. The notes are a block of their own, right
     * after the first two bytes.
     */
    public static function comNotas(string $jpeg, int $orientacao, string $texto): string
    {
        $texto .= "\0";
        $notas = "Exif\0\0" . 'II' . pack('vV', 42, 8) // Says how the numbers are written, and where the list of notes begins.
            . pack('v', 2) // Two notes:
            . pack('vvVV', 0x010E, 2, strlen($texto), 38) // a description, written after the list;
            . pack('vvVvv', 0x0112, 3, 1, $orientacao, 0) // and how to turn the photo.
            . pack('V', 0) . $texto;
        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($notas) + 2) . $notas . substr($jpeg, 2);
    }

    /** The colour of one point, as "red", "green", "blue", "white" or "other". A JPEG changes colours a little. */
    public static function cor(string $jpeg, int $x, int $y): string
    {
        $foto = imagecreatefromstring($jpeg);
        $c = imagecolorsforindex($foto, imagecolorat($foto, $x, $y));
        $forte = array_keys(array_filter(array_slice($c, 0, 3), static fn(int $v) => $v > 170));
        return count($forte) === 3 ? 'white' : (count($forte) === 1 ? $forte[0] : 'other');
    }
}
