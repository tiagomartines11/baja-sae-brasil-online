<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Historico;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR corrects something WE recorded about somebody (BAJAAPP-135).
 *
 * WHY IT MATTERS
 *
 * What is on record helps to decide who gets a place, so a mistake must be
 * easy to correct, and only by somebody allowed to. Nothing is overwritten:
 * the wrong line stays in the database, with a new one that takes its place,
 * and with who did it, when and why.
 *
 * In these tests, we recorded that Ana worked in Projeto at "Regional",
 * in 2097. She has not seen it yet.
 */
#[Group('voluntarios')]
final class HistoricoRhTest extends InscricaoDbTestCase
{
    private User $rh;
    private int $ana;
    private int $linha;
    /** @var array<string, int> */
    private array $atividades;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->ana = $this->novata('Ana Teste');
        $this->con->exec("UPDATE evento SET ano = 2098, titulo = 'Nacional 2098' WHERE evento_id = '96ZX'");
        $this->atividades = array_map(intval(...), array_column($this->banco->linhas("SELECT codigo, atividade_catalogo_id FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO'"), 'atividade_catalogo_id', 'codigo'));
        $this->linha = $this->nossa();
    }

    /** Something we recorded about Ana. */
    private function nossa(array $mudar = []): int
    {
        return $this->s->historico->registrar($this->ana, $mudar + ['atividade_catalogo_id' => $this->atividades['projeto'], 'certeza' => Historico::ALOCADO, 'evento_texto' => 'Regional', 'ano' => 2097], null);
    }

    private function corrigir(array $dados, ?int $linha = null, string $motivo = 'Conferido na planilha.', ?User $autor = null): int
    {
        return $this->s->historicoRh->corrigir($linha ?? $this->linha, $dados, $motivo, $autor ?? $this->rh);
    }

    /** @return list<array<string, mixed>> her history, as HR reads it */
    private function naFicha(): array
    {
        $this->cadastroDe($this->ana) ?? $this->pedirParaSer($this->ana);
        return $this->s->analiseCadastros->ler((int) $this->cadastroDe($this->ana)['cadastro_id'], $this->rh)['historico'];
    }

    /**
     * HR reads what Ana wrote under "Qual?". When HR says that a line of ours
     * was "Outra atividade", they have to say which too. A line of ours that
     * came from a spreadsheet has no such text, and its day can be corrected
     * all the same.
     */
    public function testOutraAtividadeSaysWhich(): void
    {
        $outra = $this->atividades['outra'];
        $this->s->historicoProprio->adicionar($this->ana, 'ZZEXEMPLO', ['evento' => '96ZX', 'atividade' => $outra, 'quais' => [$outra => 'Montagem']]);
        $this->assertSame('Montagem', array_column($this->naFicha(), 'atividade_texto', 'atividade')['Outra atividade']);

        $this->assertSame(["qual_$outra"], array_keys($this->errosDe(fn() => $this->corrigir(['atividade' => $outra]))));
        $segunda = $this->corrigir(['atividade' => $outra, 'quais' => [$outra => 'Rádio']]);
        $this->assertSame('Rádio', array_column($this->naFicha(), 'atividade_texto', 'historico_id')[$segunda]);
        $terceira = $this->corrigir(['dia' => '2097-03-05'], $segunda);
        $this->assertSame('Rádio', array_column($this->naFicha(), 'atividade_texto', 'historico_id')[$terceira], 'Only the day changed.');
        $quarta = $this->corrigir(['atividade' => $this->atividades['final']], $terceira);
        $this->assertNull(array_column($this->naFicha(), 'atividade_texto', 'historico_id')[$quarta]);

        $daPlanilha = $this->nossa(['atividade_catalogo_id' => $outra, 'ano' => 2096]);
        $this->assertIsInt($this->corrigir(['dia' => '2096-03-05'], $daPlanilha));
    }

    /** One field, and the rest stays. Then every field at once. The first line is still in the database. */
    public function testCorrecting(): void
    {
        $segunda = $this->corrigir(['atividade' => $this->atividades['final']]);
        $this->assertSame([[$segunda, 'Regional', null, 2097, null, 'Final', 'alocado', null]], array_map(
            static fn(array $h) => [$h['historico_id'], $h['evento'], $h['evento_codigo'], (int) $h['ano'], $h['dia'], $h['atividade'], $h['certeza'], $h['resultado']],
            $this->naFicha()
        ));

        $this->corrigir(['evento' => '96ZX', 'atividade' => $this->atividades['seguranca'], 'dia' => '2098-03-06', 'certeza' => 'confirmado', 'resultado' => 'presente'], $segunda);
        [$h] = $this->naFicha();
        $this->assertSame(['Nacional 2098', '96ZX', 2098, '2098-03-06', $this->atividades['seguranca'], 'confirmado', 'presente', false], [$h['evento'], $h['evento_codigo'], (int) $h['ano'], $h['dia'], (int) $h['atividade_catalogo_id'], $h['certeza'], $h['resultado'], $h['da_pessoa']]);
        $this->assertSame(3, $this->quantas('voluntario_historico', "pessoa_id = $this->ana"));
        $this->assertSame([['Conferido na planilha.', $this->rh->getUserId()]], array_map('array_values', $this->banco->linhas('SELECT motivo, autor_id FROM voluntario_historico WHERE substitui_id = ?', [$this->linha])));

        $this->corrigir(['dia' => null, 'resultado' => ''], $h['historico_id']);
        $this->assertSame([null, null], [$this->naFicha()[0]['dia'], $this->naFicha()[0]['resultado']], 'Empty: nobody knows.');
    }

    /** It never happened: nothing takes its place, and it no longer counts. */
    public function testTakingALineOut(): void
    {
        $this->s->historicoRh->anular($this->linha, 'Era outra pessoa.', $this->rh);
        $this->assertSame([], $this->naFicha());
        $this->assertSame(0, $this->s->historicoProprio->ler($this->ana, 'ZZEXEMPLO')['eventos']);
        $this->recusa(Recusado::DESATUALIZADO, fn() => $this->s->historicoRh->anular($this->linha, 'De novo.', $this->rh));
    }

    /** Every value is checked, and the answer says which field. Nothing is written. */
    public function testWhatIsRefused(): void
    {
        foreach ([
            'evento' => ['evento' => '00XX'], 'evento_texto' => ['evento_texto' => ' '], 'ano' => ['ano' => 2100], 'atividade' => ['atividade' => 999999999],
            'dia' => ['dia' => '31/12/2097'], 'certeza' => ['certeza' => 'talvez'], 'resultado' => ['resultado' => 'ótimo'], 'pessoa_id' => ['pessoa_id' => 1],
        ] as $campo => $dados) {
            $this->assertSame([$campo], array_keys($this->errosDe(fn() => $this->corrigir($dados))), $campo);
        }
        $this->assertSame(['dia', 'certeza'], array_keys($this->errosDe(fn() => $this->corrigir(['dia' => '2099-12-31', 'certeza' => 'x']))), 'All the mistakes at once. That day is still to come.');
        $this->assertSame(['dia'], array_keys($this->errosDe(fn() => $this->corrigir(['dia' => '2094-03-01']))), 'Three years before the event.');
        $this->assertGreaterThan(0, $this->nossa(['ano' => 2098, 'dia' => '2097-10-05']), 'Reports are written the year before.');
        foreach (['', '  ', str_repeat('a', 501)] as $motivo) {
            $this->assertSame(['motivo'], array_keys($this->errosDe(fn() => $this->corrigir(['ano' => 2096], motivo: $motivo))));
        }
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->corrigir([]));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->corrigir(['ano' => '2097', 'certeza' => 'alocado']));
        $this->assertSame(0, $this->quantas('voluntario_historico', "substitui_id = $this->linha"));
    }

    /** The same thing twice would count twice. */
    public function testALineThatIsThereAlready(): void
    {
        $this->nossa(['atividade_catalogo_id' => $this->atividades['final']]);
        $this->assertSame(['atividade'], array_keys($this->errosDe(fn() => $this->corrigir(['atividade' => $this->atividades['final']]))));
    }

    /** Two people of HR have the same page open. The second one is told to look again, and does not undo the first. */
    public function testSomebodyCorrectedItMeanwhile(): void
    {
        $this->corrigir(['ano' => 2096]);
        $this->recusa(Recusado::DESATUALIZADO, fn() => $this->corrigir(['ano' => 2095]));
        $this->assertSame([2096], array_map(intval(...), array_column($this->naFicha(), 'ano')));
    }

    /** What Ana wrote is hers. */
    public function testWhatThePersonWroteIsTheirs(): void
    {
        [$dela] = $this->s->historicoProprio->adicionar($this->ana, 'ZZEXEMPLO', ['evento' => '96ZX', 'atividade' => $this->atividades['projeto']]);
        $this->recusa(Recusado::ESTADO, fn() => $this->corrigir(['atividade' => $this->atividades['final']], $dela));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->historicoRh->anular($dela, 'Teste', $this->rh));
    }

    /** She had said "this is wrong". Correcting the line answers her, so HR does not have to do it in two places. */
    public function testItAnswersWhatSheSaidWasWrong(): void
    {
        $this->s->historicoProprio->apontarErro($this->ana, $this->linha, 'Fui na Final.');
        $this->assertSame('Fui na Final.', $this->naFicha()[0]['apontamento']['texto']);
        $this->corrigir(['atividade' => $this->atividades['final']]);
        $this->assertNull($this->naFicha()[0]['apontamento']);
        $this->assertSame([[1, $this->rh->getUserId()]], array_map('array_values', $this->banco->linhas('SELECT corrigido, autor_id FROM voluntario_historico_apontamento WHERE respondido_em IS NOT NULL')));
        $this->assertSame(0, $this->s->analiseCadastros->listar('ZZEXEMPLO', ['historico' => 'apontado'], $this->rh)->total);
    }

    /** Another program's HR, somebody with no permission, and a line that does not exist: the same words. */
    public function testWhoMayDoIt(): void
    {
        $deOutro = $this->usuarioCom('de-outro', 'volunteer_hr', ScopeNode::programa('AERO'));
        $mensagens = [
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->corrigir(['ano' => 2096], autor: $deOutro))->getMessage(),
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->historicoRh->anular($this->linha, 'Teste', $deOutro))->getMessage(),
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->corrigir(['ano' => 2096], 999999999))->getMessage(),
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->historicoRh->opcoes('ZZEXEMPLO', $deOutro))->getMessage(),
        ];
        $this->assertCount(1, array_unique($mensagens));
        $this->assertSame(['eventos', 'atividades', 'outro_evento', 'certezas', 'resultados'], array_keys($this->s->historicoRh->opcoes('ZZEXEMPLO', $this->rh)));
    }

    /** The line came from a round of ours. If the event was wrong, so was the round; if only the activity was, the round stays. */
    public function testTheRoundGoesWithTheEvent(): void
    {
        $linha = $this->nossa(['evento_texto' => 'Nacional', 'ano' => 2096, 'rodada_id' => $this->rodada]);
        $rodada = fn(int $id) => $this->banco->valor('SELECT rodada_id FROM voluntario_historico WHERE historico_id = ?', [$id]);
        $linha = $this->corrigir(['atividade' => $this->atividades['final']], $linha);
        $this->assertSame($this->rodada, (int) $rodada($linha));
        $this->assertNull($rodada($this->corrigir(['evento' => '96ZX'], $linha)));
    }
}
