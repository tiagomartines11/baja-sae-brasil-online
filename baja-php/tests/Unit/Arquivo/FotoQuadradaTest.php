<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Arquivo;

use Baja\Arquivo\FotoQuadrada;
use Baja\Voluntario\Formulario\RespostasInvalidas;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * What the server does with a photo before keeping it (BAJAAPP-141).
 *
 * WHY IT MATTERS
 *
 * A photo from a phone carries more than the picture: often the exact place
 * where it was taken, which can be somebody's home. And a file can be called
 * "photo.jpg" and be something else. So nothing of the file itself is kept:
 * the picture is opened, and drawn again.
 */
final class FotoQuadradaTest extends TestCase
{
    /** @return array{0: int, 1: int, 2: string} width, height and type */
    private static function medidas(string $foto): array
    {
        $m = getimagesizefromstring($foto);
        return [$m[0], $m[1], $m['mime']];
    }

    /** Two photos come out of any picture: a large one, never larger than what was sent, and one of 256 for lists. */
    #[DataProvider('tamanhos')]
    public function testTwoSquares(int $largura, int $altura, string $tipo, int $esperado): void
    {
        $fotos = FotoQuadrada::fazer(FotoTeste::lisa($largura, $altura, $tipo));
        $this->assertSame([[$esperado, $esperado, 'image/jpeg'], [256, 256, 'image/jpeg']], [self::medidas($fotos['grande']), self::medidas($fotos['pequena'])]);
    }

    public static function tamanhos(): array
    {
        return [
            'larger than we keep' => [2400, 1600, 'jpeg', 1200], 'exactly what the page sends' => [1200, 1200, 'webp', 1200],
            'smaller: not enlarged' => [700, 900, 'png', 700], 'the smallest' => [256, 256, 'jpeg', 256],
        ];
    }

    /**
     * The largest photo we accept has 4 million pixels. A request may use 128 MB
     * of memory, and this one must fit in half of it. This runs in a process of its own, because
     * the memory here is already taken by the tests that ran before.
     */
    #[RunInSeparateProcess]
    public function testTheLargestFitsInOneRequest(): void
    {
        ini_set('memory_limit', '64M');
        $this->assertSame([1200, 1200, 'image/jpeg'], self::medidas(FotoQuadrada::fazer(FotoTeste::enorme(2000, 2000))['grande']));
    }

    /** The middle is kept. Here it is red, and the two sides are blue. */
    public function testTheMiddleIsKept(): void
    {
        $foto = imagecreatetruecolor(900, 300);
        imagefill($foto, 0, 0, imagecolorallocate($foto, 0, 0, 255));
        imagefilledrectangle($foto, 300, 0, 599, 299, imagecolorallocate($foto, 255, 0, 0));
        $grande = FotoQuadrada::fazer(FotoTeste::arquivo($foto))['grande'];
        $this->assertSame(['red', 'red'], [FotoTeste::cor($grande, 10, 150), FotoTeste::cor($grande, 289, 150)]);
    }

    /** What the phone wrote in the file does not pass, and neither does something hidden after the end of the picture. */
    public function testOnlyThePicturePasses(): void
    {
        $arquivo = FotoTeste::comNotas(FotoTeste::lisa(400, 400), 1, 'Rua Inventada, 10') . '<?php echo "escondido";';
        $this->assertSame('Rua Inventada, 10', exif_read_data('data://image/jpeg;base64,' . base64_encode($arquivo))['ImageDescription'], 'The test file really has it.');
        foreach (FotoQuadrada::fazer($arquivo) as $foto) {
            $this->assertDoesNotMatchRegularExpression('/Rua Inventada|escondido|Exif/', $foto);
        }
    }

    /**
     * A phone held upright may store the photo lying down, and write next to
     * it how to turn it. We throw the note away, so the photo must be turned
     * first, or people would appear lying down.
     *
     * In the file, the top left corner is red and the top right one is green.
     * The numbers 1 to 8, and where each corner must end up, come from the
     * EXIF standard ("the first row is the right-hand side", and so on).
     */
    #[DataProvider('orientacoes')]
    public function testItIsTurnedTheRightWayUp(int $orientacao, string $vermelho, string $verde): void
    {
        $foto = imagecreatetruecolor(400, 400);
        imagefill($foto, 0, 0, imagecolorallocate($foto, 0, 0, 255));
        imagefilledrectangle($foto, 0, 0, 199, 199, imagecolorallocate($foto, 255, 0, 0));
        imagefilledrectangle($foto, 200, 0, 399, 199, imagecolorallocate($foto, 0, 255, 0));
        $pronta = FotoQuadrada::fazer(FotoTeste::comNotas(FotoTeste::arquivo($foto), $orientacao, 'x'))['grande'];
        $cantos = ['top left' => [100, 100], 'top right' => [300, 100], 'bottom left' => [100, 300], 'bottom right' => [300, 300]];
        $onde = array_flip(array_unique(array_map(static fn(array $p) => FotoTeste::cor($pronta, ...$p), $cantos)));
        $this->assertSame([$vermelho, $verde], [$onde['red'], $onde['green']]);
    }

    public static function orientacoes(): array
    {
        return [
            [1, 'top left', 'top right'], [2, 'top right', 'top left'], [3, 'bottom right', 'bottom left'], [4, 'bottom left', 'bottom right'],
            [5, 'top left', 'bottom left'], [6, 'top right', 'bottom right'], [7, 'bottom right', 'top right'], [8, 'bottom left', 'top left'],
        ];
    }

    /** A PNG may have no background. It becomes white, and not black. */
    public function testTransparentBecomesWhite(): void
    {
        $foto = imagecreatetruecolor(300, 300);
        imagesavealpha($foto, true);
        imagealphablending($foto, false);
        imagefill($foto, 0, 0, imagecolorallocatealpha($foto, 0, 0, 0, 127));
        $this->assertSame('white', FotoTeste::cor(FotoQuadrada::fazer(FotoTeste::arquivo($foto, 'png'))['pequena'], 128, 128));
    }

    /** What is refused, with a sentence for the person and not a failure of the server. */
    #[DataProvider('recusadas')]
    public function testRefused(callable $arquivo, string $mensagem): void
    {
        try {
            FotoQuadrada::fazer($arquivo());
            $this->fail('This should have been refused.');
        } catch (RespostasInvalidas $e) {
            $this->assertSame(['foto'], array_keys($e->erros));
            $this->assertStringContainsString($mensagem, $e->erros['foto']);
        }
    }

    public static function recusadas(): array
    {
        return [
            'nothing' => [static fn() => '', 'JPEG, PNG ou WebP'],
            'a text' => [static fn() => str_repeat('não é uma foto ', 100), 'JPEG, PNG ou WebP'],
            'a page called photo.jpg' => [static fn() => '<html><script>alert(1)</script></html>', 'JPEG, PNG ou WebP'],
            'another type of picture' => [static fn() => FotoTeste::lisa(400, 400, 'gif'), 'JPEG, PNG ou WebP'],
            'too small' => [static fn() => FotoTeste::lisa(255, 900), 'pequena demais'],
            // Only the first bytes, which say "100 000 x 100 000". Opening it would need 40 GB.
            'a small file that says it is enormous' => [static fn() => "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 100000, 100000) . "\x08\x02\0\0\0" . pack('N', 0), 'grande demais'],
            'one pixel row too many' => [static fn() => FotoTeste::enorme(2000, 2001), 'até 4 megapixels'],
            'only the beginning of a PNG' => [static fn() => substr(FotoTeste::lisa(400, 400, 'png'), 0, 60), 'Não conseguimos abrir'],
            'too many bytes' => [static fn() => FotoTeste::lisa(400, 400) . str_repeat('x', FotoQuadrada::BYTES), 'até 2 MB'],
        ];
    }
}
