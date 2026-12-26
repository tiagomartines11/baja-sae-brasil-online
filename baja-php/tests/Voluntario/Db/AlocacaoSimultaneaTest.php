<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use PHPUnit\Framework\Attributes\Group;

/**
 * The buttons of the allocation, pressed at the same instant (BAJAAPP-119).
 * See AcoesSimultaneas.
 */
#[Group('voluntarios')]
final class AlocacaoSimultaneaTest extends AlocacaoDbTestCase
{
    use AcoesSimultaneas;

    /** Three people of HR, one place on Projeto, three different volunteers: one of them gets it. */
    public function testTheLastPlace(): void
    {
        $gente = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        $linha = $this->linha('projeto', self::QUA);
        $this->assertSame(['em_uso' => 2, 'ok' => 1], $this->aoMesmoTempo(array_map(static fn(int $c) => ['alocacoes', 'colocar', [$c, $linha, '@']], array_values($gente))));
        $this->assertSame(1, $this->quantas('voluntario_alocacao', "demanda_id = $linha AND encerrada_em IS NULL"));
    }

    /** HR puts Ana on a line as she leaves the event. Whoever comes first, she is on no line in the end. */
    public function testSomebodyLeavingMeanwhile(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $fim = $this->aoMesmoTempo([['alocacoes', 'colocar', [$ana, $this->linha('projeto', self::QUA), '@']], ['inscricoes', 'desistir', [$ana, $this->pessoaDe($ana)]]]);
        $this->assertContains($fim, [['ok' => 2], ['estado' => 1, 'ok' => 1]]);
        $this->assertSame(['desistiu', []], [$this->estado($ana), $this->lugares($ana)]);
    }

    /** Ana presses "I will be there" in four tabs. It is one answer, and one change of her place. */
    public function testConfirmingInSeveralTabs(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $this->linha('projeto', self::QUA));
        $this->mandar($ana);
        $this->assertSame(['ok' => 4], $this->aoMesmoTempo(array_fill(0, 4, ['minhaAlocacao', 'confirmar', [$ana, $this->pessoaDe($ana), 1]])));
        $this->assertSame([1, 1], [$this->quantas('voluntario_alocacao_resposta'), $this->quantas('voluntario_candidatura_mudanca', "candidatura_id = $ana AND para = 'confirmado'")]);
    }
}
