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
        $this->assertSame(['em_uso' => 2, 'ok' => 1], $this->aoMesmoTempo(array_map(static fn(int $c) => ['alocacoes', 'colocar', [$c, ['linha' => $linha], '@mudanca']], array_values($gente))));
        $this->assertSame(1, $this->quantas('voluntario_alocacao', "demanda_id = $linha AND encerrada_em IS NULL"));
    }

    /**
     * Ana is leaving the event, and it is not finished yet, when HR puts her
     * on a line. HR's button waits, and then finds that she left.
     */
    public function testSomebodyLeavingMeanwhile(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $colocar = ['alocacoes', 'colocar', [$ana, ['linha' => $this->linha('projeto', self::QUA)], '@mudanca']];
        $this->con->beginTransaction();
        $this->s->inscricoes->desistir($ana, $this->pessoaDe($ana));
        $fim = $this->aoMesmoTempo([$colocar], function (): void {
            // Until HR's button has been waiting for her for a second. Nothing else it does takes that long.
            $espera = "SELECT 1 FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND USER = SUBSTRING_INDEX(CURRENT_USER(), '@', 1) AND COMMAND <> 'Sleep' AND TIME >= 1 LIMIT 1";
            for ($i = 0; $i < 100 && $this->banco->valor($espera) === null; $i++) {
                usleep(100_000);
            }
            $this->con->commit();
            $this->assertLessThan(100, $i, 'nobody waited, so this test says nothing');
        });
        $this->assertSame([['estado' => 1], 'desistiu', []], [$fim, $this->estado($ana), $this->lugares($ana)]);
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
