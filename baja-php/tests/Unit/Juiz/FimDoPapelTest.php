<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Juiz;

use Baja\Juiz\FimDoPapel;
use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\Scope\ScopeNode;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The note next to "Até" on the role page (BAJAAPP-116): when the role
 * will end, said BEFORE it is given.
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * On the page, the end of each place comes from RoleGranting::previewEnd,
 * the very code that gives the role (the database tests check that). Here
 * a made-up function stands in for it: $ends says which end each place
 * gets, or which refusal it would get. That keeps these tests about the
 * WORDS: what the person reads for each case.
 */
final class FimDoPapelTest extends TestCase
{
    /**
     * @param array<string, DateTimeImmutable|string|null> $ends node key => its end, null for none, or a GrantRefused reason
     * @return array{texto: string, erro: bool}
     */
    private static function note(array $ends): array
    {
        $places = array_map(function (string $key): ScopeNode {
            [$type, $id] = explode(':', $key, 2);
            return ScopeNode::fromStored($type, $id);
        }, array_keys($ends));

        return FimDoPapel::nota($places, function (ScopeNode $node) use ($ends): ?DateTimeImmutable {
            $end = $ends[$node->key()];
            if (is_string($end)) {
                throw new GrantRefused($end, 'refused in the test');
            }
            return $end;
        });
    }

    private static function at(string $moment): DateTimeImmutable
    {
        return new DateTimeImmutable($moment);
    }

    /** Nothing chosen yet: what happens without a date. */
    public function testWithNoPlaceTheRuleIsShown(): void
    {
        $this->assertSame(['texto' => FimDoPapel::SEM_LUGAR, 'erro' => false], self::note([]));
    }

    /** One end for every place: that end. */
    public function testOneEnd(): void
    {
        $note = self::note(['prova:26SU/END' => self::at('2026-11-22 23:59:59'), 'prova:26SU/TRA' => self::at('2026-11-22 23:59:59')]);

        $this->assertSame(['texto' => 'Termina em 22/11/2026 às 23:59.', 'erro' => false], $note);
    }

    /** Different ends (two events): the earliest, saying they differ. */
    public function testDifferentEndsShowTheEarliest(): void
    {
        $note = self::note(['evento:27BR' => self::at('2027-03-24 23:59:59'), 'evento:26SE' => self::at('2026-12-12 23:59:59')]);

        $this->assertSame('O primeiro termina em 12/12/2026 às 23:59 (os lugares terminam em datas diferentes).', $note['texto']);
        $this->assertFalse($note['erro']);
    }

    /** A program role with no end: "Sem fim." */
    public function testNoEnd(): void
    {
        $this->assertSame(['texto' => 'Sem fim.', 'erro' => false], self::note(['programa:BAJA' => null]));
    }

    /**
     * The event ended already, so the end it would get has passed: in red,
     * with the very words the button's refusal uses (Papeis::recusa).
     */
    public function testAnEndAlreadyGoneIsShownInRed(): void
    {
        $one = self::note(['prova:26SU/END' => GrantRefused::VALID_UNTIL_IN_PAST]);
        $several = self::note(['prova:26SU/END' => GrantRefused::VALID_UNTIL_IN_PAST, 'prova:27BR/END' => self::at('2027-03-24 23:59:59')]);

        $this->assertSame(['texto' => 'Já passou: escolha uma data.', 'erro' => true], $one);
        $this->assertSame(['texto' => '26SU — Já passou: escolha uma data.', 'erro' => true], $several, 'with several places, which event');
    }

    /** An event with no data_fim: a date is needed. */
    public function testAnEventWithoutEndDateAsksForADate(): void
    {
        $note = self::note(['evento:27BR' => GrantRefused::VALID_UNTIL_REQUIRED]);

        $this->assertSame(['texto' => 'O evento 27BR não tem data de término: escolha uma data.', 'erro' => true], $note);
    }

    /** A refusal that is not about the end (a role that cannot go there) says nothing here. */
    public function testOtherRefusalsAreLeftToTheButton(): void
    {
        $this->assertSame(['texto' => '', 'erro' => false], self::note(['fila:26SU/1' => GrantRefused::ROLE_NOT_ALLOWED_HERE]));
        $this->assertSame(
            ['texto' => 'Termina em 22/11/2026 às 23:59.', 'erro' => false],
            self::note(['fila:26SU/1' => GrantRefused::ESCALATION, 'prova:26SU/END' => self::at('2026-11-22 23:59:59')])
        );
    }
}
