<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Pagina;
use PHPUnit\Framework\Attributes\Group;

/**
 * The list of changes (BAJAAPP-174): who changed the allocation, whom, when,
 * from where and to where.
 *
 * The scene is the one of LiderDbTestCase. HR put four people in their places
 * and told them, on the day before the event. Then each test changes something,
 * and reads the list as HR and as Leo, who leads Segurança with its two tents.
 *
 * A line of the list is written here as "who: whom, from -> to".
 */
#[Group('voluntarios')]
final class MudancasAlocacaoTest extends LiderDbTestCase
{
    /** @return string[] */
    private static function linhas(Pagina $pagina): array
    {
        return array_map(static fn(array $m) => sprintf('%s: %s, %s -> %s', $m['por'], explode(' ', $m['nome'])[0], $m['de']['nome'] ?? 'nada', $m['para']['nome'] ?? ($m['saiu'] ? 'fora' : 'nada')), $pagina->itens);
    }

    /** @return string[] what HR reads since the test began: the four places it gave before that are the oldest ones */
    private function doRh(string $ordem = ''): array
    {
        $linhas = self::linhas($this->s->mudancasAlocacao->daRodada($this->rodada, $this->rh, ordem: $ordem));
        return $ordem === '' ? array_slice($linhas, 0, -4) : $linhas;
    }

    /** @return string[] */
    private function doLeo(string $ordem = ''): array
    {
        return self::linhas($this->s->mudancasAlocacao->deQuemLidera($this->rodada, $this->leo, $ordem));
    }

    /** Leo moves Ana, and a minute later HR moves Bia. Each is one line, and the newest one is on top. */
    public function testWhoChangedWhomAndWhen(): void
    {
        $this->mover('Ana', 'seguranca-2');
        $this->as('10:01', '2099-03-17');
        $this->rhMove('Bia', 'seguranca-2');
        $this->assertSame(['rh: Bia, Tenda 1 -> Tenda 2', 'lider: Ana, Tenda 1 -> Tenda 2'], $this->doLeo());
        $this->assertSame($this->doLeo(), $this->doRh());

        $ana = $this->s->mudancasAlocacao->deQuemLidera($this->rodada, $this->leo)->itens[1];
        $this->assertSame([$this->leo->getUsername(), '2099-03-17 10:00:00', self::QUA, $this->gente['Ana']], [$ana['quem'], $ana['quando'], $ana['dia'], $ana['candidatura_id']]);
    }

    /** Two people who swap are two changes: each of them went somewhere. */
    public function testASwap(): void
    {
        $this->s->alocacaoLider->trocar($this->gente['Ana'], $this->tenda1, $this->gente['Caio'], $this->tenda2, Mudanca::doLider($this->leo, false, [], false, null));
        $linhas = $this->doLeo();
        sort($linhas);
        $this->assertSame(['lider: Ana, Tenda 1 -> Tenda 2', 'lider: Caio, Tenda 2 -> Tenda 1'], $linhas);
    }

    /** What HR did before it told anybody is its preparation. HR reads it, and Leo does not. */
    public function testWhatHrPreparedIsNotShownToALeader(): void
    {
        $this->assertSame([], $this->doLeo());
        $this->assertSame(['rh: Ana, nada -> Tenda 1', 'rh: Bia, nada -> Tenda 1', 'rh: Caio, nada -> Tenda 2', 'rh: Davi, nada -> Projeto'], array_reverse(self::linhas($this->s->mudancasAlocacao->daRodada($this->rodada, $this->rh))));
    }

    /**
     * Bia goes to another area, Davi comes from one, and somebody of Projeto goes
     * to Final. Leo reads the first two, with the names of the other places. The
     * third has nothing to do with him.
     */
    public function testALeaderReadsOnlyWhatTouchesTheirActivities(): void
    {
        $this->rhMove('Bia', 'final');
        $this->as('10:01', '2099-03-17');
        $this->rhMove('Davi', 'seguranca-1');
        $this->as('10:02', '2099-03-17');
        $this->rhMove('Bia', 'projeto');
        $this->assertSame(['rh: Davi, Projeto -> Tenda 1', 'rh: Bia, Tenda 1 -> Final'], $this->doLeo());
        $this->assertSame(['rh: Bia, Final -> Projeto', 'rh: Davi, Projeto -> Tenda 1', 'rh: Bia, Tenda 1 -> Final'], $this->doRh());
    }

    /** HR reads why, and also what a leader confirmed. Leo's list has no reason, not even his own. */
    public function testReasonsAreOnlyForHr(): void
    {
        $this->rhMove('Bia', 'final');
        $motivos = static fn(Pagina $p): array => array_merge(...array_column($p->itens, 'motivos'));
        $this->assertStringContainsString('Combinado com a pessoa', implode(' ', $motivos($this->s->mudancasAlocacao->daRodada($this->rodada, $this->rh))));
        $this->assertSame([], $motivos($this->s->mudancasAlocacao->deQuemLidera($this->rodada, $this->leo)));
        $this->assertStringNotContainsString('Combinado', (string) json_encode($this->s->mudancasAlocacao->deQuemLidera($this->rodada, $this->leo)->itens));
    }

    /** Ana gives up on her own page. Leo has to know, and reads that she did it herself. */
    public function testSomebodyGivesUp(): void
    {
        $this->s->candidaturas->mudar($this->gente['Ana'], EstadoCandidatura::DESISTIU, 'pessoa');
        $this->assertSame(['pessoa: Ana, Tenda 1 -> fora'], $this->doLeo());
        $this->assertSame([null, []], [($ana = $this->s->mudancasAlocacao->daRodada($this->rodada, $this->rh)->itens[0])['quem'], $ana['motivos']]);
    }

    /** HR takes Ana off the day, and later puts her back. Two lines, and no two of the list have the same id. */
    public function testOffAPlaceAndBack(): void
    {
        $this->s->alocacoes->tirar($this->gente['Ana'], $this->tenda1, Lugar::nenhum(), new Mudanca($this->gerente));
        $this->as('10:05', '2099-03-17');
        $this->por($this->gente['Ana'], $this->tenda1);
        $this->as('10:06', '2099-03-17');
        $this->s->alocacoes->tirar($this->gente['Ana'], $this->tenda1, Lugar::nenhum(), new Mudanca($this->gerente));
        $this->assertSame(['rh: Ana, Tenda 1 -> nada', 'rh: Ana, nada -> Tenda 1', 'rh: Ana, Tenda 1 -> nada'], $this->doLeo());
        $ids = array_column($this->s->mudancasAlocacao->daRodada($this->rodada, $this->rh)->itens, 'id');
        $this->assertSame($ids, array_unique($ids));
    }

    /** One person, moved twice in the same second: from 1 to 2, and from 2 to Segurança. Each step has its own line. */
    public function testTwoChangesInTheSameSecond(): void
    {
        $this->mover('Ana', 'seguranca-2');
        $this->mover('Ana', 'seguranca');
        $linhas = $this->doLeo();
        sort($linhas);
        $this->assertSame(['lider: Ana, Tenda 1 -> Tenda 2', 'lider: Ana, Tenda 2 -> Segurança'], $linhas);
    }

    /** By any of its columns, and the other way round. An order nobody knows is refused. */
    public function testSorting(): void
    {
        $this->mover('Bia', 'seguranca-2');
        $this->as('10:01', '2099-03-17');
        $this->rhMove('Ana', 'final');
        $this->assertSame(['rh: Ana, Tenda 1 -> Final', 'lider: Bia, Tenda 1 -> Tenda 2'], $this->doLeo('pessoa'));
        $this->assertSame(['lider: Bia, Tenda 1 -> Tenda 2', 'rh: Ana, Tenda 1 -> Final'], $this->doLeo('-para'));
        $this->assertSame(['lider: Bia, Tenda 1 -> Tenda 2', 'rh: Ana, Tenda 1 -> Final'], $this->doLeo('quando'));
        foreach (['quem', 'dia', '-dia', 'de', '-quem'] as $ordem) {
            $this->assertCount(2, $this->doLeo($ordem));
        }
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->doLeo('motivo'));
    }

    /** HR can ask only for what the leaders did. */
    public function testOnlyWhatLeadersDid(): void
    {
        $this->mover('Ana', 'seguranca-2');
        $this->rhMove('Bia', 'final');
        $this->assertSame(['lider: Ana, Tenda 1 -> Tenda 2'], self::linhas($this->s->mudancasAlocacao->daRodada($this->rodada, $this->rh, 'lider')));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->mudancasAlocacao->daRodada($this->rodada, $this->rh, 'x'));
    }

    /** HR's list is for HR, and a leader's list for who leads something in that round. */
    public function testWhoMayReadIt(): void
    {
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->mudancasAlocacao->daRodada($this->rodada, $this->leo));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->mudancasAlocacao->deQuemLidera($this->rodada, $this->rh));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->mudancasAlocacao->deQuemLidera(999999, $this->leo));
    }
}
