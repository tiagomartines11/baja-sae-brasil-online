<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Voluntario\ArvoreAtividades;
use PHPUnit\Framework\TestCase;

/**
 * The tree of activities (BAJAAPP-119).
 *
 * THE MADE-UP TREE
 *
 *     1 Projeto
 *       2 Dinâmico
 *         3 Suspensão
 *           4 Amortecedores
 *         5 Freios
 *     6 Segurança
 *
 * The code receives it as "each activity => the one directly above it".
 *
 * WHY IT MATTERS
 *
 * The rules of who gets a place will ask "how much experience does this
 * person have in Projeto?". The answer depends on which activities are below
 * Projeto. A mistake here gives a place to the wrong person, quietly.
 */
final class ArvoreAtividadesTest extends TestCase
{
    private const ACIMA = [1 => null, 2 => 1, 3 => 2, 4 => 3, 5 => 2, 6 => null];

    /** Four levels, walked in both directions. The depth is not limited anywhere. */
    public function testWalksAnyDepth(): void
    {
        $arvore = new ArvoreAtividades(self::ACIMA);
        $this->assertSame([3, 2, 1], $arvore->acimaDe(4), 'From the nearest to the top.');
        $this->assertEqualsCanonicalizing([2, 3, 4, 5], $arvore->abaixoDe(1));
        $this->assertSame([], $arvore->acimaDe(1), 'Nothing is above the top.');
        $this->assertSame([], $arvore->abaixoDe(6));

        // Fifty levels, one under the other: 1 above 2 above 3...
        $funda = new ArvoreAtividades([1 => null] + array_combine(range(2, 50), range(1, 49)));
        $this->assertCount(49, $funda->acimaDe(50));
    }

    /**
     * Someone tries to move Projeto to below Suspensão, which is itself below
     * Projeto. That would be a circle with no top. It must be noticed before
     * it is saved, however far apart the two are.
     */
    public function testNoticesAMoveThatWouldMakeALoop(): void
    {
        $arvore = new ArvoreAtividades(self::ACIMA);
        $this->assertTrue($arvore->fariaLaco(1, 4));
        $this->assertTrue($arvore->fariaLaco(1, 1), 'Under itself.');
        $this->assertFalse($arvore->fariaLaco(3, 6), 'Moving Suspensão to Segurança is fine.');
    }

    /** If a loop got into the data anyway (someone edited the database by hand), the walk still ends. */
    public function testALoopInTheDataDoesNotHangTheProgram(): void
    {
        $quebrada = new ArvoreAtividades([1 => 3, 2 => 1, 3 => 2]);
        $this->assertSame([2, 1], $quebrada->acimaDe(3));
        $this->assertCount(2, $quebrada->abaixoDe(1));
    }

    /**
     * One person worked once on Suspensão. That is experience in Suspensão,
     * Dinâmico and Projeto, everything ABOVE. It is not experience in
     * Amortecedores (below), nor in Freios (beside).
     */
    public function testExperienceCountsUpwardsOnly(): void
    {
        $experiencia = (new ArvoreAtividades(self::ACIMA))->experiencia([['atividade' => 3, 'evento' => '26BR']]);
        ksort($experiencia);
        $this->assertSame([1 => 1, 2 => 1, 3 => 1], $experiencia);
    }

    /**
     * What is counted is events. At 25BR this person did Suspensão on two
     * days and Freios on one; at 26BR, Freios. In Projeto that is TWO events,
     * not four. Otherwise someone who does three small jobs in one weekend
     * would look more experienced than someone who came three years in a row.
     */
    public function testSeveralJobsAtOneEventAreOneEvent(): void
    {
        $experiencia = (new ArvoreAtividades(self::ACIMA))->experiencia([
            ['atividade' => 3, 'evento' => '25BR'],
            ['atividade' => 3, 'evento' => '25BR'],
            ['atividade' => 5, 'evento' => '25BR'],
            ['atividade' => 5, 'evento' => '26BR'],
        ]);
        $this->assertSame(2, $experiencia[1], 'Projeto');
        $this->assertSame(1, $experiencia[3], 'Suspensão');
        $this->assertSame(2, $experiencia[5], 'Freios');
    }
}
