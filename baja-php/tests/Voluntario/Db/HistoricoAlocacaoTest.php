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
 * "Allocated" says what our records say. Nobody checked who was there.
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

    /** One fact for each activity and day, with the real activity and not the name volunteers read. Before the event is over there is nothing to write. */
    public function testWritingIt(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->por($ana, $this->linha(['seguranca-1', 'final'], self::QUA));
        $this->por($ana, $this->linha('final', self::QUI));
        $this->clock->moveTo(self::SAB . ' 23:00:00');
        $this->assertSame(['novos' => 3, 'iguais' => 0, 'sobram' => 0, 'impede' => 'A rodada ainda não terminou: até lá a alocação pode mudar.'], $this->s->historicoAlocacao->previa($this->rodada, $this->gerente));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->historicoAlocacao->gravar($this->rodada, $this->rh));

        $this->clock->moveTo('2099-03-22 08:00:00');
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->historicoAlocacao->gravar($this->rodada, $this->gerente));
        $this->assertSame(['novos' => 3, 'iguais' => 0, 'sobram' => 0], $this->s->historicoAlocacao->gravar($this->rodada, $this->rh));
        $this->assertSame([['final', self::QUA], ['final', self::QUI], ['seguranca-1', self::QUA]], $this->historico($ana));
        $this->assertSame([], $this->historico($bia));
        // Final on two days is one event of experience.
        $this->assertSame(1, $this->s->historico->experiencia($this->pessoaDe($ana), [Historico::ALOCADO])[$this->catalogo('final')]);
        $this->assertSame(['novos' => 0, 'iguais' => 3, 'sobram' => 0], $this->s->historicoAlocacao->gravar($this->rodada, $this->rh));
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
        $this->assertSame(['novos' => 1, 'iguais' => 0, 'sobram' => 1], $this->s->historicoAlocacao->gravar($this->rodada, $this->rh));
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
}
