<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Juiz;

use Baja\Juiz\Papeis;
use Baja\Rbac\Delegation\GrantRefused;
use PHPUnit\Framework\TestCase;

/**
 * The words the role page shows when giving or taking a role is refused
 * (Baja\Juiz\Papeis::recusa).
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * When the rules say no, the RBAC code throws a GrantRefused: a REASON
 * (a short code, like "valid_until_after_granter") and an English message
 * meant for the logs. The page must show Portuguese words chosen for the
 * reason, never that English message.
 *
 * WHAT USED TO BE WRONG
 *
 * Two reasons pasted the English message into the page: a date after the
 * giver's own end ("A data de término é depois... The granter may only
 * give roles here until..."), and any reason without words of its own.
 */
final class PapeisTest extends TestCase
{
    /** A message a page must never show: if it appears, the English leaked. */
    private const ENGLISH = 'ENGLISH MESSAGE FOR THE LOGS';

    /** Every reason GrantRefused has, read from its constants. @return string[] */
    private static function everyReason(): array
    {
        return array_values((new \ReflectionClass(GrantRefused::class))->getConstants());
    }

    /** No reason, known or unknown, shows the English message. */
    public function testTheEnglishMessageIsNeverShown(): void
    {
        foreach ([...self::everyReason(), 'a_reason_added_later'] as $reason) {
            $text = Papeis::recusa(new GrantRefused($reason, self::ENGLISH));

            $this->assertStringNotContainsString(self::ENGLISH, $text, "reason $reason");
            $this->assertNotSame('', $text, "reason $reason");
        }
    }

    /** A date after the giver's own end: their end, in Portuguese. */
    public function testADateAfterTheGiversEndSaysUntilWhen(): void
    {
        $limit = new \DateTimeImmutable('2026-12-31 23:59:59', new \DateTimeZone('America/Sao_Paulo'));

        $this->assertSame(
            'Você só pode dar papéis aqui até 31/12/2026 às 23:59: escolha essa data ou uma anterior, ou deixe em branco.',
            Papeis::recusa(new GrantRefused(GrantRefused::VALID_UNTIL_AFTER_GRANTER, self::ENGLISH, $limit))
        );
    }

    /** A lap counter on a prova without lap counting. */
    public function testALapCountingRoleOnAJudgedProva(): void
    {
        $this->assertSame(
            'Esse papel só pode ser dado numa prova com contagem de voltas.',
            Papeis::recusa(new GrantRefused(GrantRefused::ROLE_NOT_FOR_THIS_PROVA, self::ENGLISH))
        );
    }
}
