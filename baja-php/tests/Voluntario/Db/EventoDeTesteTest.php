<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use PHPUnit\Framework\Attributes\Group;

/**
 * A test event (BAJAAPP-160) is in none of the lists that volunteers read. Each
 * is read first with 96ZX as a real event, which proves it is the right place.
 */
#[Group('voluntarios')]
final class EventoDeTesteTest extends InscricaoDbTestCase
{
    private function vira(): void
    {
        $this->con->exec("UPDATE evento SET teste = 1 WHERE evento_id = '96ZX'");
        $this->novaRequisicao();
    }

    public function testItsRoundIsNotOffered(): void
    {
        $rodadas = fn(): array => array_merge(...array_column($this->s->campanhas->abertas('ZZEXEMPLO'), 'rodadas'));
        $antes = array_column($rodadas(), 'rodada_id');
        $this->assertContains($this->rodada, $antes);
        $this->vira();
        $this->assertSame(array_values(array_diff($antes, [$this->rodada])), array_column($rodadas(), 'rodada_id'));

        // With no other round, the campaign goes too.
        $this->con->exec("UPDATE voluntario_rodada SET evento_id = '96ZX' WHERE campanha_id = {$this->campanha}");
        $this->assertNotContains($this->campanha, array_column($this->s->campanhas->abertas('ZZEXEMPLO'), 'campanha_id'));
    }

    public function testItIsNoPastEventAndItsSchoolsAreNotSuggested(): void
    {
        $this->con->exec("UPDATE evento SET ano = 2098 WHERE evento_id = '96ZX'");
        $this->banco->inserir('equipe', ['evento_id' => '96ZX', 'equipe_id' => 1, 'escola' => 'Escola Só Daqui', 'equipe' => 'Equipe 1']);
        $passados = fn(): array => array_column($this->s->historicoProprio->opcoes('ZZEXEMPLO')['eventos'], 'codigo');
        $escolas = fn(): array => $this->s->formacao->escolas('Escola Só Daqui');
        $this->assertContains('96ZX', $passados());
        $this->assertCount(1, $escolas());
        $this->vira();
        $this->assertNotContains('96ZX', $passados());
        $this->assertSame([], $escolas());
    }
}
