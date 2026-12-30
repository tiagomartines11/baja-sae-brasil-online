<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Site;

use Baja\Site\MenuLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which links an event's menu may have: web pages, and the site's own. */
final class MenuLinkTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function links(): array
    {
        return [
            'another site' => ['https://exemplo.invalid/almanaque.pdf'],
            'another site, without https' => ['http://exemplo.invalid'],
            'in capitals' => ['HTTPS://exemplo.invalid/'],
            'with a ":" after the site' => ['https://exemplo.invalid:8080/a:b'],
            'a page of ours' => ['mapa.php'],
            'a page of ours, with a ":" in what it is asked' => ['fila.php?hora=10:30'],
            'from the start of the site' => ['/26BR/fila.php?id=2&amp;x=1#fim'],
            'only a query' => ['?id=1'],
            'the start page' => ['/'],
            'a name with a space inside' => ['mapa da pista.php'],
            'nothing' => [''],
        ];
    }

    #[DataProvider('links')]
    public function testAWebPageIsALink(string $address): void
    {
        $this->assertTrue(MenuLink::isAllowed($address));
        $this->assertSame($address, MenuLink::href($address));
    }

    /** @return array<string, array{string}> */
    public static function others(): array
    {
        return [
            'a script' => ['javascript:alert(1)'],
            'a script, with php in it' => ['javascript:php()'],
            'in capitals' => ['JavaScript:alert(1)'],
            'after a space' => [' javascript:alert(1)'],
            'with a tab inside' => ["java\tscript:alert(1)"],
            'with a line break inside' => ["java\nscript:alert(1)"],
            'the ":" as HTML writes it' => ['javascript&#58;alert(1)'],
            'the ":" by its name' => ['javascript&colon;alert(1)'],
            'a page inside the address' => ['data:text/html,ola'],
            'an e-mail' => ['mailto:alguem@exemplo.invalid'],
            'a file' => ['file:///etc/hosts'],
            'another site without saying how' => ['//exemplo.invalid/'],
            'the same with "\\"' => ['/\\exemplo.invalid/'],
            'https with no site' => ['https://'],
            'https with one slash' => ['https:/exemplo.invalid'],
        ];
    }

    #[DataProvider('others')]
    public function testAnythingElseIsNot(string $address): void
    {
        $this->assertFalse(MenuLink::isAllowed($address));
        $this->assertSame('#', MenuLink::href($address), 'a menu saved before shows a link that leads nowhere');
    }

    /** In a submenu, only what has "php" in it is a link: the rest are codes of resultados. */
    public function testTheLinksOfAMenu(): void
    {
        $menu = json_decode('["26BR_GER", {"Ruim": "ftp://x"}, {"Bom": "https://exemplo.invalid"},
            {"Área": ["26BR_ACE", "x:php"]}, {"Outra": {"Mapa": "mapa.php", "Pior": "javascript:php()", "Resultado": "26BR_ACE"}}]');

        $this->assertSame(['Ruim', '1', 'Pior'], MenuLink::notAllowedIn($menu));
        foreach ([null, [], '', (object) [], json_decode('[{"X": null}, 3, [], {"Y": [null, 3]}]')] as $empty) {
            $this->assertSame([], MenuLink::notAllowedIn($empty));
        }
    }
}
