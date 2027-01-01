<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Voluntario\Alocacao\Contagem;
use Baja\Voluntario\Alocacao\Retrato;
use PHPUnit\Framework\TestCase;

/**
 * "4 de 5": how many people are in an activity, against how many were asked
 * for (BAJAAPP-174). No database: each test draws a small event and reads the
 * sentence that the pages show.
 *
 * HOW TO READ A TEST
 *
 *     $this->conta([lines], [people])['texto']
 *
 * A line is linha(number, how many people, ...). A person is the number of the
 * line they are on, and sometimes their rank. Everything happens in Tenda 1, on
 * 20 March, from 8:00 to 18:00, unless the test says otherwise.
 */
final class ContagemTest extends TestCase
{
    private const DIA = '2099-03-20';
    private const TENDA_1 = 15;
    private const TENDA_2 = 16;
    private const JUIZ = ['cargo_id' => 3, 'codigo' => 'juiz', 'nome' => 'Juiz', 'ordem' => 3, 'exato' => true];

    /** @param array<string, mixed> $mais what is different about this line */
    private static function linha(int $id, ?int $quantos, array $mais = [], string $de = '08:00', string $ate = '18:00'): array
    {
        return $mais + [
            'demanda_id' => $id, 'dia' => self::DIA, 'inicio' => self::DIA . " $de:00", 'fim' => self::DIA . " $ate:00", 'tipo' => 'pedida', 'quantidade' => $quantos, 'estado' => 'aberta',
            'comite' => false, 'cargo' => null, 'credencial' => null, 'atividades' => [['atividade_id' => self::TENDA_1, 'nome' => 'Tenda 1']],
        ];
    }

    /** One extra place that was made for one person, whom the demand did not ask for. */
    private static function aMais(int $id, string $de = '08:00', string $ate = '18:00'): array
    {
        return self::linha($id, 1, ['tipo' => 'mao'], $de, $ate);
    }

    /** @param list<int|array{0: int, 1: string}> $pessoas the line each one is on, or the line and their rank: 'juiz', or 'comite'. Without a rank they are 'assessor' */
    private function contas(array $linhas, array $pessoas): array
    {
        $lugares = $fatos = [];
        foreach ($pessoas as $n => $p) {
            [$linha, $cargo] = is_array($p) ? $p : [$p, 'assessor'];
            $lugares[$n + 1] = [$linha];
            $fatos[$n + 1] = ['comite' => $cargo === 'comite', 'fatos' => ['cargo' => $cargo === 'comite' ? 'assessor' : $cargo, 'cargo_ordem' => $cargo === 'juiz' ? 3 : 2]];
        }
        return Contagem::de(new Retrato([], array_column($linhas, null, 'demanda_id'), $lugares, [], [], [], static fn() => $fatos, static fn() => []));
    }

    private function conta(array $linhas, array $pessoas): array
    {
        return $this->contas($linhas, $pessoas)[Contagem::chave(self::DIA, self::TENDA_1)];
    }

    /** Five were asked for, and four are there. */
    public function testPeopleAgainstWhatWasAskedFor(): void
    {
        $conta = $this->conta([self::linha(1, 5)], [1, 1, 1, 1]);
        $this->assertSame('4 de 5', $conta['texto']);
        $this->assertSame([self::DIA, 'Tenda 1', 4, 5, 0, []], [$conta['dia'], $conta['atividade'], $conta['pessoas'], $conta['pedidas'], $conta['no_padrao'], $conta['faltam']]);
        $this->assertSame('0 de 5', $this->conta([self::linha(1, 5)], [])['texto']);
    }

    /** João's example: both tents are full, and the leader moves one person from Tenda 1 to Tenda 2, to an extra place. */
    public function testBothTentsFull(): void
    {
        $tenda2 = ['atividades' => [['atividade_id' => self::TENDA_2, 'nome' => 'Tenda 2']]];
        $linhas = [self::linha(1, 5), self::linha(2, 4, $tenda2)];
        $textos = fn(array $linhas, array $pessoas) => array_column($this->contas($linhas, $pessoas), 'texto', 'atividade');
        $this->assertSame(['Tenda 1' => '5 de 5', 'Tenda 2' => '4 de 4'], $textos($linhas, [1, 1, 1, 1, 1, 2, 2, 2, 2]));
        $this->assertSame(['Tenda 1' => '4 de 5', 'Tenda 2' => '5 de 4'], $textos([...$linhas, $tenda2 + self::aMais(3)], [1, 1, 1, 1, 2, 2, 2, 2, 3]));
    }

    /** Four were asked for, one of them left, and one is on an extra place. Nobody is missing. */
    public function testAnExtraPersonFillsAnEmptyPlace(): void
    {
        $this->assertSame('4 de 4', $this->conta([self::linha(1, 4), self::aMais(2)], [1, 1, 1, 2])['texto']);
    }

    /** The number is right, and nobody there is a judge. */
    public function testARankThatNobodyHas(): void
    {
        $linhas = [self::linha(1, 3), self::linha(2, 1, ['cargo' => self::JUIZ]), self::aMais(3)];
        $this->assertSame('4 de 4, falta 1 juiz', $this->conta($linhas, [1, 1, 1, 3])['texto']);
        $this->assertSame([['demanda_id' => 2, 'quantas' => 1, 'o_que' => 'juiz']], $this->conta($linhas, [1, 1, 1, 3])['faltam']);
        // HR put somebody who is no judge on the judge's line, and said why. There is still no judge.
        $this->assertSame('4 de 4, falta 1 juiz', $this->conta($linhas, [1, 1, 1, 2])['texto']);
        // Also when the number is not right: two are missing, and one of them has to be a judge.
        $this->assertSame('2 de 4, falta 1 juiz', $this->conta($linhas, [1, 1])['texto']);
    }

    /** The judge is there, on a place that did not ask for one. So no judge is missing. */
    public function testAJudgeOnAnotherPlace(): void
    {
        $linhas = [self::linha(1, 3), self::linha(2, 1, ['cargo' => self::JUIZ]), self::aMais(3)];
        $this->assertSame('4 de 4', $this->conta($linhas, [1, 1, [1, 'juiz'], 3])['texto']);
        $this->assertSame('3 de 4', $this->conta($linhas, [1, 1, [1, 'juiz']])['texto']);
    }

    /**
     * One line asks for a judge, and another for an assessor or above. The
     * judge stands on the second one, and could be counted on either. The
     * assessor can only be the second: so the judge is the first, and nobody is missing.
     */
    public function testWhoCanBeTwoThingsIsTheOneThatIsNeeded(): void
    {
        $acima = ['cargo' => ['cargo_id' => 2, 'codigo' => 'assessor', 'nome' => 'Assessor Técnico', 'ordem' => 2, 'exato' => false]];
        $linhas = [self::linha(1, 1, $acima), self::linha(2, 1, ['cargo' => self::JUIZ]), self::aMais(3)];
        $this->assertSame('2 de 2', $this->conta($linhas, [[1, 'juiz'], 3])['texto']);
        $this->assertSame('0 de 2, falta 1 assessor técnico ou acima e 1 juiz', $this->conta($linhas, [])['texto']);
    }

    /** Comitê and a credential are asked for like a rank, and said in their own words. */
    public function testComiteAndCredentials(): void
    {
        $credencial = ['credencial' => ['tipo_credencial_id' => 1, 'codigo' => 'CNH', 'nome' => 'CNH']];
        $linhas = [self::linha(1, 2, ['comite' => true]), self::linha(2, 1, $credencial)];
        $this->assertSame('3 de 3, falta 1 do Comitê e 1 com CNH', $this->conta($linhas, [[1, 'comite'], 1, 2])['texto']);
        $this->assertSame('3 de 3, faltam 3 (juiz com CNH)', $this->conta([self::linha(1, 3, ['cargo' => self::JUIZ] + $credencial)], [1, 1, 1])['texto']);
    }

    /** Two in the morning and two in the afternoon were asked for. Three came in the morning: the number is right, and the afternoon is not. */
    public function testMorningAndAfternoon(): void
    {
        $linhas = [self::linha(1, 2, [], '08:00', '13:00'), self::linha(2, 2, [], '13:00', '18:00'), self::aMais(3, '08:00', '13:00')];
        $this->assertSame('4 de 4, falta 1 das 13:00 às 18:00', $this->conta($linhas, [1, 1, 3, 2])['texto']);
        $this->assertSame('4 de 4', $this->conta($linhas, [1, 1, 2, 2])['texto']);
    }

    /** One line until 14:00 and another from 12:00. Whoever is on the first one is there then, so it is the second that is empty. */
    public function testEachOneCountsFirstWhereTheyAre(): void
    {
        $linhas = [self::linha(1, 1, [], '12:00', '18:00'), self::linha(2, 1, [], '08:00', '14:00')];
        $this->assertSame('1 de 2, falta 1 das 12:00 às 18:00', $this->conta($linhas, [2])['texto']);
    }

    /** Fourteen people with nothing specific to do are there as well. They are another number. */
    public function testTheDefaultActivityIsCountedApart(): void
    {
        $padrao = self::linha(2, null, ['tipo' => 'padrao']);
        $conta = $this->conta([self::linha(1, 2), $padrao], [1, ...array_fill(0, 14, 2)]);
        $this->assertSame(['1 de 2', 1, 14], [$conta['texto'], $conta['pessoas'], $conta['no_padrao']]);
        $this->assertSame([null, 1], [$this->conta([$padrao], [2])['texto'], $this->conta([$padrao], [2])['no_padrao']]);
    }

    /** People where nobody was asked for, and a line that was closed with somebody on it. */
    public function testNobodyWasAskedFor(): void
    {
        $this->assertSame('1 pessoa, nenhuma pedida', $this->conta([self::aMais(1)], [1])['texto']);
        $this->assertSame('3 de 2', $this->conta([self::linha(1, 2), self::linha(2, 5, ['estado' => 'fechada'])], [1, 1, 2])['texto']);
        $this->assertSame([], $this->contas([self::linha(1, 5, ['estado' => 'fechada'])], []), 'a closed line with nobody is not on the board');
    }

    /** One line for two activities: whoever is on it is in both. */
    public function testALineOfTwoActivities(): void
    {
        $duas = ['atividades' => [['atividade_id' => self::TENDA_1, 'nome' => 'Tenda 1'], ['atividade_id' => self::TENDA_2, 'nome' => 'Tenda 2']]];
        $this->assertSame(['Tenda 1' => '3 de 4', 'Tenda 2' => '2 de 2'], array_column($this->contas([self::linha(1, 2, $duas), self::linha(2, 2)], [1, 1, 2]), 'texto', 'atividade'));
    }

    /** A round of reports has no days and no hours. */
    public function testReports(): void
    {
        $contas = $this->contas([self::linha(1, 3, ['dia' => null, 'inicio' => null, 'fim' => null])], [1, 1]);
        $this->assertSame(['2 de 3'], array_column($contas, 'texto'));
        $this->assertNull(current($contas)['dia']);
    }
}
