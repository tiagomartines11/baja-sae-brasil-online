<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Historico;
use PHPUnit\Framework\Attributes\Group;

/**
 * After the event, the allocation becomes part of each person's history
 * (BAJAAPP-119): "Ana, Projeto, Wednesday, 2099, allocated". The next
 * selection reads it as experience.
 *
 * "Allocated" says what our records say. Nobody checked who was there. The
 * last tests are about the days on which somebody did check, and marked who
 * came (Presencas): then the history says so.
 */
#[Group('voluntarios')]
final class HistoricoAlocacaoTest extends AlocacaoDbTestCase
{
    /** @return list<array{0: string, 1: string}> activity and day of every fact that stands for this person */
    private function historico(int $candidatura): array
    {
        $fatos = array_map(static fn(array $h) => [$h['codigo'], $h['dia']], $this->banco->linhas(
            "SELECT k.codigo, h.dia FROM voluntario_historico h JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE h.pessoa_id = ? AND h.tipo = 'fato' AND h.certeza = 'alocado'
             AND NOT EXISTS (SELECT 1 FROM voluntario_historico c WHERE c.substitui_id = h.historico_id)", [$this->pessoaDe($candidatura)]
        ));
        sort($fatos);
        return $fatos;
    }

    /** Only these numbers of what the service answers. */
    private static function numeros(array $resposta): array
    {
        return array_intersect_key($resposta, ['novos' => 0, 'mudam' => 0, 'iguais' => 0, 'sobram' => 0]);
    }

    /** Every fact that stands about this person, in short: ["projeto 18 confirmado presente"]. @return string[] */
    private function fatos(int $candidatura): array
    {
        $fatos = array_map(
            fn(array $h) => implode(' ', array_filter([$this->banco->valor('SELECT codigo FROM atividade_catalogo WHERE atividade_catalogo_id = ?', [$h['atividade_catalogo_id']]), substr($h['dia'], 8), $h['certeza'], $h['resultado']])),
            $this->s->historico->vigentes($this->pessoaDe($candidatura), Historico::CERTEZAS)
        );
        sort($fatos);
        return $fatos;
    }

    private function marcar(int $candidatura, string $atividade, ?string $marca, ?string $vista = null, string $dia = self::QUA): void
    {
        [$f] = $this->s->presencas->marcar($this->rodada, $dia, [['candidatura_id' => $candidatura, 'atividade_id' => $this->local($atividade), 'marca' => $marca, 'vista' => $vista]], $this->rh);
        $this->assertSame('salva', $f['resultado'], (string) $f['motivo']);
    }

    /** One fact for each activity and day, with the real activity and not the name volunteers read. Before the event is over there is nothing to write. */
    public function testWritingIt(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->por($ana, $this->linha(['seguranca-1', 'final'], self::QUA));
        $this->por($ana, $this->linha('final', self::QUI));
        $this->clock->moveTo(self::SAB . ' 23:00:00');
        $this->assertSame(
            ['novos' => 3, 'mudam' => 0, 'iguais' => 0, 'sobram' => 0, 'presentes' => 0, 'ausentes' => 0, 'sem_marca' => 3, 'impede' => 'A rodada ainda não terminou: até lá a alocação pode mudar.', 'lideres_ate' => '2099-03-23'],
            array_diff_key($this->s->historicoAlocacao->previa($this->rodada, $this->gerente), ['impressao' => 0])
        );
        $this->recusa(Recusado::ESTADO, fn() => $this->s->historicoAlocacao->gravar($this->rodada, $this->rh));

        $this->clock->moveTo('2099-03-22 08:00:00');
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->historicoAlocacao->gravar($this->rodada, $this->gerente));
        $this->assertSame(['novos' => 3, 'mudam' => 0, 'iguais' => 0, 'sobram' => 0], self::numeros($this->s->historicoAlocacao->gravar($this->rodada, $this->rh)));
        $this->assertSame([['final', self::QUA], ['final', self::QUI], ['seguranca-1', self::QUA]], $this->historico($ana));
        $this->assertSame([], $this->historico($bia));
        // Final on two days is one event of experience.
        $this->assertSame(1, $this->s->historico->experiencia($this->pessoaDe($ana), [Historico::ALOCADO])[$this->catalogo('final')]);
        $this->assertSame(['novos' => 0, 'mudam' => 0, 'iguais' => 3, 'sobram' => 0], self::numeros($this->s->historicoAlocacao->gravar($this->rodada, $this->rh)));
        $this->clock->moveTo('2099-03-24 08:00:00');
        $this->assertNull($this->s->historicoAlocacao->previa($this->rodada, $this->rh)['lideres_ate'], 'their two extra days are over');
    }

    /** HR cancels one fact, because Ana was not on Final. Writing again does not bring it back. */
    public function testWhatAPersonCorrected(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $linha = $this->linha(['projeto', 'final'], self::QUA));
        $this->clock->moveTo('2099-03-22 08:00:00');
        $this->s->historicoAlocacao->gravar($this->rodada, $this->rh);
        $this->s->historico->anular((int) $this->banco->valor('SELECT historico_id FROM voluntario_historico WHERE atividade_catalogo_id = ?', [$this->catalogo('final')]), 'Não esteve lá', null);
        $this->assertSame(0, $this->s->historicoAlocacao->gravar($this->rodada, $this->rh)['novos']);
        $this->assertSame([['projeto', self::QUA]], $this->historico($ana));
        // Off the line altogether, only Projeto is one too many: Final was already cancelled.
        $this->s->alocacoes->tirar($ana, $linha, Lugar::nenhum(), new Mudanca($this->rh, trabalhouAte: [$ana => false]));
        $this->assertSame(1, $this->s->historicoAlocacao->previa($this->rodada, $this->rh)['sobram']);
    }

    /** Somebody fixed the allocation after it was written. The new fact is added. The old one is only counted: history is not undone by itself. */
    public function testAnAllocationThatChangedAfterwards(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $projeto = $this->linha('projeto', self::QUA));
        $final = $this->linha('final', self::QUA);
        $this->clock->moveTo('2099-03-22 08:00:00');
        $this->s->historicoAlocacao->gravar($this->rodada, $this->rh);
        $this->s->alocacoes->mover($ana, $projeto, Lugar::linha($final), new Mudanca($this->rh, 'Trocou no dia', trabalhouAte: [$ana => false]));
        $this->assertSame(['novos' => 1, 'mudam' => 0, 'iguais' => 0, 'sobram' => 1], self::numeros($this->s->historicoAlocacao->gravar($this->rodada, $this->rh)));
        $this->assertSame([['final', self::QUA], ['projeto', self::QUA]], $this->historico($ana));
    }

    /** Whoever left before the event, or was recorded as absent, was not there. Who was there and who never confirmed are written. */
    public function testWhoIsLeftOut(): void
    {
        $gente = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null, 'Davi' => null]);
        $linha = $this->linha('projeto', self::QUA, 4);
        foreach ($gente as $c) {
            $this->por($c, $linha);
        }
        $this->s->inscricoes->desistir($gente['Bia'], $this->pessoaDe($gente['Bia']));
        $this->s->candidaturas->mudar($gente['Caio'], EstadoCandidatura::CONFIRMADO, 'pessoa');
        $this->s->candidaturas->mudar($gente['Davi'], EstadoCandidatura::CONFIRMADO, 'pessoa');
        $this->clock->moveTo('2099-03-22 08:00:00');
        $this->s->candidaturas->mudar($gente['Caio'], EstadoCandidatura::AUSENTE, 'rh', 'Faltou');
        $this->s->candidaturas->mudar($gente['Davi'], EstadoCandidatura::PRESENTE, 'rh', 'Veio');
        $this->s->historicoAlocacao->gravar($this->rodada, $this->rh);
        $this->assertSame(['Ana' => 1, 'Bia' => 0, 'Caio' => 0, 'Davi' => 1], array_map(fn(int $c) => count($this->historico($c)), $gente));
    }

    // ---- When somebody marked who came -------------------------------------

    /**
     * Four people in Projeto on Wednesday:
     *
     *     Ana   veio            confirmed, present
     *     Bia   parte do dia    the same: she worked
     *     Caio  faltou          nothing
     *     Davi  no mark         allocated: nobody checked
     *
     * Davi must not lose the day because a leader forgot him.
     */
    public function testWithMarks(): void
    {
        $gente = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null, 'Davi' => null]);
        $linha = $this->linha('projeto', self::QUA, 4);
        foreach ($gente as $c) {
            $this->por($c, $linha);
        }
        $this->clock->moveTo('2099-03-22 08:00:00');
        $this->marcar($gente['Ana'], 'projeto', 'veio');
        $this->marcar($gente['Bia'], 'projeto', 'parte');
        $this->marcar($gente['Caio'], 'projeto', 'faltou');
        $esperado = ['novos' => 3, 'mudam' => 0, 'iguais' => 0, 'sobram' => 0, 'presentes' => 2, 'ausentes' => 1, 'sem_marca' => 1];
        $this->assertSame($esperado, array_intersect_key($this->s->historicoAlocacao->previa($this->rodada, $this->rh), $esperado));
        $this->assertSame($esperado, $this->s->historicoAlocacao->gravar($this->rodada, $this->rh));
        $this->assertSame(
            ['Ana' => ['projeto 18 confirmado presente'], 'Bia' => ['projeto 18 confirmado presente'], 'Caio' => [], 'Davi' => ['projeto 18 alocado']],
            array_map($this->fatos(...), $gente)
        );
        // By default the next selection counts both kinds. Caio has no experience of this event, and no penalty either.
        $conta = fn(string $quem): int => $this->s->historico->experiencia($this->pessoaDe($gente[$quem]), [Historico::ALOCADO, Historico::CONFIRMADO])[$this->catalogo('projeto')] ?? 0;
        $this->assertSame([1, 1, 0, 1], array_map($conta, array_keys($gente)));
    }

    /**
     * A mark is corrected after the history was written, and HR presses the
     * button again. Every step corrects what the step before wrote.
     */
    public function testAMarkCorrectedLater(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $this->linha('projeto', self::QUA));
        $this->clock->moveTo('2099-03-22 08:00:00');
        $escreve = fn(): array => array_values(self::numeros($this->s->historicoAlocacao->gravar($this->rodada, $this->rh)));

        $this->assertSame([1, 0, 0, 0], $escreve());
        $this->assertSame(['projeto 18 alocado'], $this->fatos($ana));

        $this->marcar($ana, 'projeto', 'veio');
        $this->assertSame([0, 1, 0, 0], $escreve(), 'one fact changes');
        $this->assertSame(['projeto 18 confirmado presente'], $this->fatos($ana));
        $this->assertSame([0, 0, 1, 0], $escreve(), 'and again there is nothing to do');

        $this->marcar($ana, 'projeto', 'faltou', 'veio');
        $this->assertSame([0, 1, 0, 0], $escreve(), 'the fact is cancelled');
        $this->assertSame([], $this->fatos($ana));
        $this->assertSame([0, 0, 0, 0], $escreve());

        $this->marcar($ana, 'projeto', 'parte', 'faltou');
        $this->assertSame([1, 0, 0, 0], $escreve(), 'written again');
        $this->assertSame(['projeto 18 confirmado presente'], $this->fatos($ana));

        $this->marcar($ana, 'projeto', null, 'parte');
        $this->assertSame([0, 1, 0, 0], $escreve(), 'nobody checked, after all');
        $this->assertSame(['projeto 18 alocado'], $this->fatos($ana));
    }

    /** HR cancelled Ana's day by hand, with a reason. A mark that says "veio" does not bring it back: a person has the last word. */
    public function testAPersonHasTheLastWord(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $this->linha('projeto', self::QUA));
        $this->clock->moveTo('2099-03-22 08:00:00');
        $this->marcar($ana, 'projeto', 'veio');
        $this->s->historicoAlocacao->gravar($this->rodada, $this->rh);
        $this->s->historico->anular((int) $this->banco->valor('SELECT historico_id FROM voluntario_historico'), 'Era outra pessoa', null);
        foreach (['parte', 'faltou', 'veio'] as $i => $marca) {
            $this->marcar($ana, 'projeto', $marca, ['veio', 'parte', 'faltou'][$i]);
            $r = $this->s->historicoAlocacao->gravar($this->rodada, $this->rh);
            $this->assertSame([0, 0], [$r['novos'], $r['mudam']], $marca);
            $this->assertSame([], $this->fatos($ana));
        }
    }

    /** Ana was marked, and later HR took her off the line, saying that she was not there. Whoever saw her marked it, so her day counts, and nothing is left over. */
    public function testMarkedAndNoLongerInTheAllocation(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $linha = $this->linha('projeto', self::QUA));
        $this->clock->moveTo('2099-03-22 08:00:00');
        $this->marcar($ana, 'projeto', 'veio');
        $this->s->alocacoes->tirar($ana, $linha, Lugar::nenhum(), new Mudanca($this->rh, trabalhouAte: [$ana => false]));
        $this->assertSame(['novos' => 1, 'mudam' => 0, 'iguais' => 0, 'sobram' => 0], self::numeros($this->s->historicoAlocacao->gravar($this->rodada, $this->rh)));
        $this->assertSame(['projeto 18 confirmado presente'], $this->fatos($ana));
    }
}
