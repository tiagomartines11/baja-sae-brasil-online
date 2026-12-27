<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Arquivo;

use Baja\Arquivo\Armazens;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Where files are kept, and how the server's configuration says so
 * (BAJAAPP-141).
 *
 * WHY IT MATTERS. João may move the photos to another place one day. The day
 * he changes the setting, the old photos must still be found. And a mistake
 * in the setting must stop with a clear message: quietly using some other
 * folder would lose the photos at the next deploy.
 */
final class ArmazensTest extends TestCase
{
    private const NOMES = ['ARMAZENS', 'ARMAZEM_LOCAL_TIPO', 'ARMAZEM_LOCAL_PASTA', 'ARMAZEM_NOVO_TIPO', 'ARMAZEM_NOVO_PASTA', 'ARMAZEM_DE_FOTO_VOLUNTARIO'];

    private string $pasta;
    /** @var array<string, string|false> */
    private array $antes = [];

    protected function setUp(): void
    {
        $this->pasta = sys_get_temp_dir() . '/armazens-' . bin2hex(random_bytes(6));
        mkdir("$this->pasta/a", 0700, true);
        mkdir("$this->pasta/b", 0700);
        foreach (self::NOMES as $nome) {
            $this->antes[$nome] = getenv($nome);
            $this->configurar([$nome => null]);
        }
        $this->configurar(['ARMAZEM_LOCAL_PASTA' => "$this->pasta/a"]);
    }

    protected function tearDown(): void
    {
        $this->configurar(array_map(static fn($v) => $v === false ? null : $v, $this->antes));
        exec('rm -rf ' . escapeshellarg($this->pasta));
    }

    /** @param array<string, string|null> $valores null: not set */
    private function configurar(array $valores): void
    {
        foreach ($valores as $nome => $valor) {
            unset($_ENV[$nome]);
            putenv($valor === null ? $nome : "$nome=$valor");
        }
    }

    /** What goes in comes out; deleting twice is no problem; and the list has everything under a folder. */
    public function testAFolderKeepsFiles(): void
    {
        $local = (new Armazens())->pelo('local');
        $this->assertSame([], $local->listar('fotos'), 'Before the first one.');
        $local->gravar('fotos/ab/abc-1.jpg', "\0conteúdo");
        $local->gravar('outros/x.jpg', 'x');
        $this->assertSame(["\0conteúdo", null], [$local->ler('fotos/ab/abc-1.jpg'), $local->ler('fotos/ab/nada.jpg')]);
        $this->assertSame(['fotos/ab/abc-1.jpg'], array_keys($local->listar('fotos')), 'And nothing half written left behind.');
        $this->assertSame('0600', substr(sprintf('%o', fileperms("$this->pasta/a/fotos/ab/abc-1.jpg")), -4), 'Only the server itself may open it.');
        $local->apagar('fotos/ab/abc-1.jpg');
        $local->apagar('fotos/ab/abc-1.jpg');
        $this->assertSame([], $local->listar('fotos'));
    }

    /** A name cannot lead out of the folder. */
    #[DataProvider('nomesRuins')]
    public function testANameNeverLeavesTheFolder(string $chave): void
    {
        $this->expectException(RuntimeException::class);
        (new Armazens())->pelo('local')->ler($chave);
    }

    public static function nomesRuins(): array
    {
        return [['../b/x.jpg'], ['/etc/passwd'], ['fotos/../../b/x.jpg'], ["fotos/x.jpg\n"], ['']];
    }

    /** The day João moves the photos: new ones go to the new store, and an old one is still read from its own. */
    public function testChangingTheStoreLosesNothing(): void
    {
        $this->assertSame('local', (new Armazens())->para('foto_voluntario'), 'With nothing set.');
        (new Armazens())->pelo('local')->gravar('fotos/velha.jpg', 'velha');

        $this->configurar(['ARMAZENS' => 'local, novo', 'ARMAZEM_NOVO_TIPO' => 'pasta', 'ARMAZEM_NOVO_PASTA' => "$this->pasta/b", 'ARMAZEM_DE_FOTO_VOLUNTARIO' => 'novo']);
        $depois = new Armazens();
        $this->assertSame('novo', $depois->para('foto_voluntario'));
        $depois->pelo('novo')->gravar('fotos/nova.jpg', 'nova');
        $this->assertSame(['velha', null, 'nova'], [$depois->pelo('local')->ler('fotos/velha.jpg'), $depois->pelo('local')->ler('fotos/nova.jpg'), $depois->pelo('novo')->ler('fotos/nova.jpg')]);
    }

    /** Each mistake stops at once, and the message says which setting. */
    #[DataProvider('enganos')]
    public function testAMistakeInTheSettingStops(array $valores, string $mensagem): void
    {
        $this->configurar($valores);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($mensagem);
        $armazens = new Armazens();
        $armazens->pelo($armazens->para('foto_voluntario'))->gravar('fotos/x.jpg', 'x');
    }

    public static function enganos(): array
    {
        return [
            'a store that is not in the list' => [['ARMAZEM_DE_FOTO_VOLUNTARIO' => 'r2'], 'ARMAZENS has no store called "r2"'],
            'a store with nothing said about it' => [['ARMAZENS' => 'novo'], 'ARMAZEM_NOVO_TIPO is not set'],
            'a store without its folder' => [['ARMAZENS' => 'novo', 'ARMAZEM_NOVO_TIPO' => 'pasta'], 'ARMAZEM_NOVO_PASTA is not set'],
            'a type that does not exist' => [['ARMAZEM_LOCAL_TIPO' => 'nuvem'], 'no type of store called "nuvem"'],
            'the volume is not there' => [['ARMAZEM_LOCAL_PASTA' => '/nao/existe'], 'is the volume missing?'],
        ];
    }
}
