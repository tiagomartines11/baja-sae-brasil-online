<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\Historico;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Changing somebody's place on a day that has already begun (BAJAAPP-119).
 *
 * Ana works in Segurança on Wednesday morning. At noon HR moves her to Final.
 * She did work in Segurança, so that must not disappear: her page says both,
 * and so does her history, which the next selection reads.
 *
 *     08:00          12:00                    18:00
 *       |  Segurança   |        Final           |
 *
 * So HR is asked one thing: until when was she there? The answer comes filled
 * in with the time now. It can also be "she was not there", and then the
 * morning is nobody's.
 *
 * The normal day here is from 08:00 to 18:00, and the event ends on 21 March.
 */
#[Group('voluntarios')]
final class MeioDoDiaTest extends AlocacaoDbTestCase
{
    /** People who already read that they are in Segurança on Wednesday. @return array{0: array<string, int>, 1: int} name => candidacy; the line */
    private function naSeguranca(string ...$nomes): array
    {
        $gente = $this->comLugar(array_fill_keys($nomes, null));
        $linha = $this->linha('seguranca', self::QUA, count($nomes));
        foreach ($gente as $c) {
            $this->por($c, $linha);
        }
        $this->mandar(...array_values($gente));
        return [$gente, $linha];
    }

    private function agora(string $hora, string $dia = self::QUA): void
    {
        $this->clock->moveTo("$dia $hora:00");
    }

    /** The first day of the person's page in short: "08:00-12:00 Segurança (feito)", "12:00-18:00 Final". @return string[] */
    private function pagina(int $candidatura): array
    {
        return self::emLinhas($this->minha($candidatura)['dias'][0]);
    }

    /** @return string[] */
    private static function emLinhas(array $dia): array
    {
        $horas = static fn(array $p) => substr($p['inicio'], 11, 5) . '-' . substr($p['fim'], 11, 5) . ' ' . implode(', ', $p['atividades']);
        return [...array_map(static fn(array $f) => $horas($f) . ' (feito)', $dia['feito']), ...($dia['atividades'] === [] ? [] : [$horas($dia)])];
    }

    /** What the history says after the event. @return string[] the activities */
    private function historico(int $candidatura): array
    {
        $this->clock->moveTo('2099-03-22 08:00:00');
        $this->s->historicoAlocacao->gravar($this->rodada, $this->rh);
        return $this->banco->coluna(
            'SELECT k.codigo FROM voluntario_historico h JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE h.pessoa_id = ? AND h.certeza = ? ORDER BY k.codigo',
            [$this->pessoaDe($candidatura), Historico::ALOCADO]
        );
    }

    /**
     * The whole path, and in one touch for HR:
     *
     *     1. the page asks what would happen, and gets "12:00" to fill in
     *     2. HR says yes, and Ana is told
     *     3. her page has the morning and the afternoon
     *     4. after the event, so does her history, and the copy of her data
     */
    public function testMovedAtNoon(): void
    {
        [['Ana' => $ana], $seguranca] = $this->naSeguranca('Ana');
        $final = $this->linha('final', self::QUA);
        $this->agora('12:00');
        $mover = fn(Mudanca $como) => $this->s->alocacoes->mover($ana, $seguranca, Lugar::linha($final), $como);

        $previa = $mover(new Mudanca($this->rh, avisar: true, ensaio: true));
        $this->assertSame([false, '12:00'], [$previa['salvou'], $previa['pessoas'][0]['ate_sugerido']]);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $mover(new Mudanca($this->rh)));
        $this->assertSame([$seguranca], $this->lugares($ana), 'without the answer, nothing is saved');

        $feito = $mover(new Mudanca($this->rh, avisar: true, trabalhouAte: [$ana => $previa['pessoas'][0]['ate_sugerido']], impressao: $previa['impressao']));
        $this->assertSame([true, true], [$feito['salvou'], $feito['pessoas'][0]['avisada']]);
        $this->assertSame(['08:00-12:00 Segurança (feito)', '12:00-18:00 Final'], $this->pagina($ana));
        $this->assertSame(['08:00-18:00 Segurança'], self::emLinhas($this->minha($ana)['mudancas'][0]['antes']));
        $this->assertSame(['final', 'seguranca'], $this->historico($ana));
        $copia = $this->s->exportacao->montar($this->pessoaDe($ana), $this->usuarioCom('admin', 'platform_admin', ScopeNode::platform()), 'LGPD-1')['Suas atividades no evento'];
        $this->assertSame([null, 'Segurança, das 08:00 às 12:00'], array_map(static fn(array $l) => $l['O que você já tinha feito no dia'] ?? null, $copia), 'the copy of her data has both versions she was sent');
    }

    /** She never came to Segurança. The morning is on no page and in no history. */
    public function testSheWasNotThere(): void
    {
        [['Ana' => $ana], $seguranca] = $this->naSeguranca('Ana');
        $this->agora('12:00');
        $this->s->alocacoes->mover($ana, $seguranca, Lugar::linha($this->linha('final', self::QUA)), new Mudanca($this->rh, avisar: true, trabalhouAte: [$ana => false]));
        $this->assertSame(['08:00-18:00 Final'], $this->pagina($ana));
        $this->assertSame(['final'], $this->historico($ana));
    }

    /** It is 12:00, and she has been in Segurança since 08:00. Which answers are possible? */
    #[DataProvider('horas')]
    public function testAnHourThatIsNotPossible(string $ate): void
    {
        [['Ana' => $ana], $seguranca] = $this->naSeguranca('Ana');
        $this->agora('12:00');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->tirar($ana, $seguranca, Lugar::nenhum(), new Mudanca($this->rh, trabalhouAte: [$ana => $ate])));
        $this->assertSame([$seguranca], $this->lugares($ana));
    }

    public static function horas(): array
    {
        return ['before it began' => ['07:30'], 'the minute it began' => ['08:00'], 'later than now' => ['12:01'], 'no such hour' => ['25:00'], 'not an hour' => ['meio-dia'], 'nothing' => ['']];
    }

    /** The place ended at 18:00 and it is 20:00: "18:00" is suggested, not the time now. She cannot start a place that is over too. One that goes on in the evening is fine. */
    public function testAfterThePlaceEnded(): void
    {
        [['Ana' => $ana], $seguranca] = $this->naSeguranca('Ana');
        $final = $this->linha('final', self::QUA);
        $this->agora('20:00');
        $mover = fn(Lugar $para, bool $ensaio = false) => $this->s->alocacoes->mover($ana, $seguranca, $para, new Mudanca($this->rh, 'Faltou gente à noite', mesmoAssim: true, avisar: !$ensaio, trabalhouAte: $ensaio ? [] : [$ana => '18:00'], ensaio: $ensaio));
        $noite = Lugar::atividade($this->local('final'), self::QUA, '17:00', '22:00');
        $this->assertSame('18:00', $mover($noite, ensaio: true)['pessoas'][0]['ate_sugerido']);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $mover(Lugar::linha($final)));
        $mover($noite);
        $this->assertSame(['08:00-18:00 Segurança (feito)', '18:00-22:00 Final'], $this->pagina($ana), 'from 18:00, although the place begins at 17:00');
    }

    /** Wednesday's place goes from 20:00 to 02:00, and it is 01:00 on Thursday. "00:30" is half past midnight, and "23:00" is still Wednesday. */
    #[DataProvider('noites')]
    public function testAPlaceThatGoesPastMidnight(string $ate): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $noite = $this->linha('final', self::QUA, 1, ['inicio' => '20:00', 'fim' => '02:00']));
        $this->agora('01:00', self::QUI);
        $tirar = fn(string $ate, bool $ensaio = false) => $this->s->alocacoes->tirar($ana, $noite, Lugar::nenhum(), new Mudanca($this->rh, avisar: true, trabalhouAte: $ensaio ? [] : [$ana => $ate], ensaio: $ensaio));
        $this->assertSame('01:00', $tirar('', ensaio: true)['pessoas'][0]['ate_sugerido']);
        foreach (['01:30', '19:00'] as $nao) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $tirar($nao));
        }
        $feito = $tirar($ate)['pessoas'][0]['agora'];
        $this->assertSame([self::QUA, ["20:00-$ate Final (feito)"]], [$feito[0]['dia'], self::emLinhas($feito[0])]);
    }

    public static function noites(): array
    {
        return ['before midnight' => ['23:00'], 'after midnight' => ['00:30']];
    }

    /** Two people change places at noon. HR says until when for each one, and each keeps their own morning. */
    public function testASwapAtNoon(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->por($ana, $seguranca = $this->linha('seguranca', self::QUA));
        $this->por($bia, $final = $this->linha('final', self::QUA));
        $this->agora('12:00');
        $trocar = fn(array $ate) => $this->s->alocacoes->trocar($ana, $seguranca, $bia, $final, new Mudanca($this->rh, avisar: true, trabalhouAte: $ate));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $trocar([$ana => '12:00']));
        $this->assertSame([[$seguranca], [$final]], [$this->lugares($ana), $this->lugares($bia)], 'both or neither');
        $trocar([$ana => '12:00', $bia => '11:30']);
        $this->assertSame(['08:00-12:00 Segurança (feito)', '12:00-18:00 Final'], $this->pagina($ana));
        $this->assertSame(['08:00-11:30 Final (feito)', '11:30-18:00 Segurança'], $this->pagina($bia));
    }

    /** Ana goes home at noon, and nobody gives her anything else. The page keeps what she did, there is nothing left to do that day, and the history counts it. */
    public function testSheWentHome(): void
    {
        [['Ana' => $ana], $seguranca] = $this->naSeguranca('Ana');
        $this->agora('12:00');
        $this->s->alocacoes->tirar($ana, $seguranca, Lugar::nenhum(), new Mudanca($this->rh, avisar: true, trabalhouAte: [$ana => '12:00']));
        $this->assertSame(['08:00-12:00 Segurança (feito)'], $this->pagina($ana));
        $this->recusa(Recusado::ESTADO, fn() => $this->naoPosso($ana, [self::QUA]));
        $this->assertSame(['seguranca'], $this->historico($ana));
    }

    /** Moved at noon, and again at 15:00. The second place counts from noon, and not from 08:00. */
    public function testMovedTwice(): void
    {
        [['Ana' => $ana], $seguranca] = $this->naSeguranca('Ana');
        [$final, $projeto] = [$this->linha('final', self::QUA), $this->linha('projeto', self::QUA)];
        $this->agora('12:00');
        $this->s->alocacoes->mover($ana, $seguranca, Lugar::linha($final), new Mudanca($this->rh, trabalhouAte: [$ana => '12:00']));
        $this->agora('15:00');
        $segunda = fn(string $ate) => $this->s->alocacoes->mover($ana, $final, Lugar::linha($projeto), new Mudanca($this->rh, avisar: true, trabalhouAte: [$ana => $ate]));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $segunda('11:00'));
        $segunda('15:00');
        $this->assertSame(['08:00-12:00 Segurança (feito)', '12:00-15:00 Final (feito)', '15:00-18:00 Projeto'], $this->pagina($ana));
        $this->assertSame(['final', 'projeto', 'seguranca'], $this->historico($ana));
    }

    /** On Wednesday, HR changes Thursday. It has not begun: nothing is asked, and an answer makes no sense. */
    public function testADayThatHasNotBegun(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $quinta = $this->linha('seguranca', self::QUI));
        $this->agora('12:00');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->tirar($ana, $quinta, Lugar::nenhum(), new Mudanca($this->rh, trabalhouAte: [$ana => '12:00'])));
        $feito = $this->s->alocacoes->tirar($ana, $quinta, Lugar::nenhum(), new Mudanca($this->rh));
        $this->assertSame([true, null], [$feito['salvou'], $feito['pessoas'][0]['ate_sugerido']]);
    }

    /** Bia has nothing to do on Wednesday. Ana does not show up, and at 09:00 Bia takes her place. Caio, who works there too, sees no change. */
    public function testSomebodyDidNotShowUp(): void
    {
        [['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio], $seguranca] = $this->naSeguranca('Ana', 'Bia', 'Caio');
        $this->s->alocacoes->tirar($bia, $seguranca, Lugar::nenhum(), new Mudanca($this->rh, avisar: true));
        $antes = $this->minha($caio);
        $this->agora('09:00');
        $feito = $this->s->alocacoes->substituir($ana, $seguranca, $bia, Lugar::nenhum(), new Mudanca($this->rh, avisar: true, trabalhouAte: [$ana => false]));
        $this->assertSame([true, true], array_column($feito['pessoas'], 'avisada'));
        $this->assertSame([[], [$seguranca], $antes], [$this->lugares($ana), $this->lugares($bia), $this->minha($caio)]);
        $this->assertSame([], $this->historico($ana));
    }
}
