<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Pessoa\Banco;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Support\WritableTestDatabase;
use Baja\Voluntario\Servicos;
use PHPUnit\Framework\Attributes\Group;

/**
 * Deleting an event, a prova or a queue that the volunteers use, through the
 * real pages (BAJAAPP-119).
 *
 * MySQL has always refused it. Before, the admin saw a database error. Now
 * the page opens again and says what uses it.
 *
 * THE MADE-UP WORLD: a volunteer round linked to the event 96BR, with one
 * activity on the prova ZZA and another on queue 1. Prova ZZB, queue 2 and
 * the event 96SE have no volunteers: deleting those still works, and is
 * tested in ProvaPageTest and EventoPageTest.
 */
#[Group('rbac')]
final class PlaceInUsePageTest extends RbacPageTestCase
{
    private Banco $banco;

    protected function setUp(): void
    {
        parent::setUp();
        $this->banco = new Banco(WritableTestDatabase::propel());
        $s = new Servicos($this->banco, $this->clock);
        $campanha = $s->rodadas->salvarCampanha('BAJA', 'zz-uso', 'Campanha <b>2099</b>', null, null, null);
        $rodada = $s->rodadas->salvarRodada($campanha, 'presencial', ['nome' => 'Presencial', 'conclusao' => 'presenca', 'inicio' => '2099-03-10', 'fim' => '2099-03-12'], null);
        $s->rodadas->gravarEvento($rodada, '96BR');
        foreach (['zz-seguranca' => ['prova_id' => 'ZZA'], 'zz-portaria' => ['fila_id' => 1]] as $codigo => $lugar) {
            $s->rodadas->salvarAtividade($rodada, $s->cadastros->salvar('atividade_catalogo', 'BAJA', $codigo, ['nome' => $codigo], null), $lugar, null);
        }
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
    }

    protected function tearDown(): void
    {
        if (isset($this->banco)) {
            $this->banco->executar("DELETE FROM pessoa WHERE nome = 'Ana Teste' AND criado_em >= '2099-01-01'");
            $this->banco->executar("DELETE a FROM voluntario_atividade a JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE c.codigo = 'zz-uso'");
            $this->banco->executar("DELETE r FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE c.codigo = 'zz-uso'");
            $this->banco->executar("DELETE FROM voluntario_campanha WHERE codigo = 'zz-uso'");
            $this->banco->executar("DELETE FROM atividade_catalogo WHERE codigo IN ('zz-seguranca', 'zz-portaria')");
        }
        parent::tearDown();
    }

    /** The page answers normally, names what uses the place, and escapes the names. */
    private function assertExplained(array $page, string ...$reasons): void
    {
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('id="exclusao-recusada"', $page['body']);
        foreach ($reasons as $reason) {
            $this->assertStringContainsString($reason, html_entity_decode($page['body'], ENT_QUOTES));
        }
        $this->assertStringNotContainsString('SQLSTATE', $page['body']);
        $this->assertStringNotContainsString('<b>2099</b>', $page['body']);
    }

    /** Refused means nothing happened: the event is there, and so is Joana's role on it. */
    public function testAnEventInUse(): void
    {
        $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova('96BR', 'ZZB'));
        $s = new Servicos($this->banco, $this->clock);
        $s->historico->registrar($s->pessoas->criar(['nome' => 'Ana Teste'], 'manual'), [
            'atividade_catalogo_id' => $s->cadastros->idDoCodigo('atividade_catalogo', 'BAJA', 'zz-portaria'), 'certeza' => 'alocado', 'evento_id' => '96BR', 'ano' => 2099,
        ], null);

        $page = $this->submitAs('admin', '96BR', 'evento.php', ['id' => '96BR'], ['act' => 'Deletar Evento']);

        $this->assertExplained($page, 'Este evento não pode ser apagado', 'rodada "Presencial" da campanha "Campanha <b>2099</b>"', 'histórico de participações (1)');
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM evento WHERE evento_id = ?', ['96BR']));
        $this->assertNull($this->grantRows('joana')[0]['revoked_at']);
        $this->assertSame([], array_values(array_filter($this->auditRows(), fn($r) => $r['action'] === 'evento.delete')));
    }

    public function testAProvaInUse(): void
    {
        $page = $this->submitAs('admin', '96BR', 'prova.php', ['id' => 'ZZA'], ['act' => 'Deletar Prova']);

        $this->assertExplained($page, 'Esta prova não pode ser apagada', 'atividade "zz-seguranca" da rodada "Presencial"');
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM prova WHERE evento_id = ? AND prova_id = ?', ['96BR', 'ZZA']));
    }

    /** Queue 1 is in use and stays; queue 2 is not, and goes. */
    public function testAQueueInUse(): void
    {
        $page = $this->submitAs('admin', '96BR', 'fila.php', ['evento' => '96BR', 'id' => '1'], ['act' => 'Deletar Fila']);
        $this->assertExplained($page, 'Esta fila não pode ser apagada', 'atividade "zz-portaria" da rodada "Presencial"');

        $free = $this->submitAs('admin', '96BR', 'fila.php', ['evento' => '96BR', 'id' => '2'], ['act' => 'Deletar Fila']);
        $this->assertSame(302, $free['status']);
        $this->assertSame(['1'], array_map('strval', $this->banco->coluna('SELECT fila_id FROM fila WHERE evento_id = ?', ['96BR'])));
    }
}
