<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Evento;

use Baja\Evento\EventoDoPedido;
use PHPUnit\Framework\TestCase;

/**
 * Whether the address named the event, or the site filled it in (BAJAAPP-96).
 *
 * BACKGROUND FOR SOMEONE NEW TO THIS
 *
 * The event is part of the address: juiz.<domain>/27FO/index.php is the
 * judge area of event 27FO. nginx cuts "27FO" out and hands it to PHP as
 * $_SERVER['REDIRECT_EVENT']. When the address has no event
 * (juiz.<domain>/index.php), the site fills REDIRECT_EVENT in with its
 * default event, and most pages do not care about the difference.
 *
 * Links back to the same place do care. If the address named 27FO, the link
 * must name it too, or the person ends up in another event. If it named
 * none, the link must not either: today's default may not be tomorrow's.
 *
 * Which event is filled in needs the database: tests/Programa/Db.
 */
final class EventoDoPedidoTest extends TestCase
{
    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
    }

    public function testAnEventInTheAddressIsKeptInLinks(): void
    {
        $_SERVER['REDIRECT_EVENT'] = '27FO';

        $this->assertSame('27FO', EventoDoPedido::noEndereco());
        $this->assertSame('/27FO/index.php', EventoDoPedido::caminho('index.php'));
    }

    public function testAnAddressWithoutAnEventNamesNone(): void
    {
        // The site filled 26BR in: definir() leaves this note beside it.
        $_SERVER['REDIRECT_EVENT'] = '26BR';
        $_SERVER['EVENTO_PREENCHIDO'] = true;

        $this->assertNull(EventoDoPedido::noEndereco());
        $this->assertSame('/index.php', EventoDoPedido::caminho('index.php'));
    }

    /** nginx passes an empty value when the address has no event. */
    public function testAnEmptyValueIsNoEvent(): void
    {
        $_SERVER['REDIRECT_EVENT'] = '';
        $this->assertNull(EventoDoPedido::noEndereco());

        unset($_SERVER['REDIRECT_EVENT']);
        $this->assertNull(EventoDoPedido::noEndereco());
    }
}
