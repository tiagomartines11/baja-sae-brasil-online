<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Historico;
use PHPUnit\Framework\Attributes\Group;

/**
 * The person's own history: what they did at Baja, as they tell it (BAJAAPP-135).
 *
 * WHY IT MATTERS
 *
 * Experience helps to decide who gets a place. What the person says about it
 * is useful, and it is not proof. So it is always marked as "they said so",
 * they can change only what they wrote, and what we recorded ourselves only
 * HR corrects.
 */
#[Group('voluntarios')]
final class HistoricoProprioTest extends InscricaoDbTestCase
{
    private int $ana;
    private int $projeto;
    private int $final;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = $this->novata('Ana Teste');
        // The event of the tests happened last year.
        $this->con->exec("UPDATE evento SET ano = 2098, titulo = 'Competição Nacional 2098', nome = '99ª Competição&nbsp;Nacional' WHERE evento_id = '96ZX'");
        [$this->projeto, $this->final] = array_map(fn(string $c) => (int) $this->banco->valor("SELECT atividade_catalogo_id FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO' AND codigo = ?", [$c]), ['projeto', 'final']);
    }

    private function adicionar(array $fato): int
    {
        return $this->s->historicoProprio->adicionar($this->ana, 'ZZEXEMPLO', $fato + ['atividade' => $this->projeto])[0];
    }

    private function ler(): array
    {
        return $this->s->historicoProprio->ler($this->ana, 'ZZEXEMPLO');
    }

    /** A fact of ours: HR or an import recorded it. */
    private function nosso(array $mudar = []): int
    {
        return $this->s->historico->registrar($this->ana, $mudar + ['atividade_catalogo_id' => $this->projeto, 'certeza' => Historico::ALOCADO, 'evento_texto' => 'Regional', 'ano' => 2097], null);
    }

    /** She adds an event from the list and one that is so old that it is not there. Both say "Você informou". */
    public function testSheAddsWhatSheDid(): void
    {
        $this->adicionar(['evento' => '96ZX']);
        $this->adicionar(['evento_texto' => 'Regional Sul', 'ano' => '2001']);

        $h = $this->ler();
        $this->assertSame([['Competição Nacional 2098', '96ZX', 2098], ['Regional Sul', null, 2001]], array_map(static fn(array $f) => [$f['evento'], $f['evento_codigo'], $f['ano']], $h['fatos']));
        $this->assertSame(['Você informou'], array_values(array_unique(array_column($h['fatos'], 'certeza_rotulo'))));
        $this->assertSame([true, true], array_column($h['fatos'], 'minha'));
        $this->assertSame(2, $h['eventos']);
        $this->assertFalse($h['novato']);
    }

    /**
     * The event has two names. She sees the short one, "titulo". The long one
     * was written for a web page, with "&nbsp;" in it. If she types either of
     * them, it is that event.
     */
    public function testTheNameOfTheEvent(): void
    {
        $this->con->exec("UPDATE evento SET titulo = 'Baja&nbsp;SAE &amp; Teste - 2098' WHERE evento_id = '96ZX'");
        $this->assertSame(['Baja SAE & Teste - 2098'], array_column($this->s->historicoProprio->opcoes('ZZEXEMPLO')['eventos'], 'nome'));
        $this->adicionar(['evento_texto' => 'baja sae & teste - 2098', 'ano' => 2098]);
        $this->adicionar(['evento_texto' => '99ª competição nacional', 'ano' => 2098, 'atividade' => $this->final]);
        $this->assertSame([['Baja SAE & Teste - 2098', '96ZX'], ['Baja SAE & Teste - 2098', '96ZX']], array_map(static fn(array $f) => [$f['evento'], $f['evento_codigo']], $this->ler()['fatos']));

        $this->con->exec("UPDATE evento SET titulo = '&nbsp;' WHERE evento_id = '96ZX'");
        $this->assertSame('99ª Competição Nacional', $this->ler()['fatos'][0]['evento'], 'With no short name, the long one.');
    }

    /** Two activities in the same event are saved together. If one of them is already there, or does not exist, none is saved. */
    public function testSeveralActivitiesAtOnce(): void
    {
        $varias = fn(mixed $atividades) => $this->s->historicoProprio->adicionar($this->ana, 'ZZEXEMPLO', ['evento' => '96ZX', 'atividades' => $atividades]);
        $ids = $varias([$this->final, $this->projeto, $this->final]);
        $this->assertCount(2, $ids, 'Final came twice, and counts once.');
        $this->assertSame([2, 1], [count($this->ler()['fatos']), $this->ler()['eventos']]);

        $seguranca = (int) $this->banco->valor("SELECT atividade_catalogo_id FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'seguranca'");
        $erros = $this->errosDe(fn() => $varias([$seguranca, $this->projeto]));
        $this->assertSame(['atividades'], array_keys($erros));
        $this->assertStringContainsString('Projeto', $erros['atividades']);
        foreach ([[$seguranca, 999999999], [], 'projeto', null, [[$seguranca]]] as $ruim) {
            $this->assertSame(['atividades'], array_keys($this->errosDe(fn() => $varias($ruim))), json_encode($ruim));
        }
        $this->assertCount(2, $this->ler()['fatos']);
    }

    /**
     * "Outra atividade" says nothing by itself, so it asks "Qual?". Ana ticks it
     * together with Projeto: without the answer nothing is saved, and Projeto
     * asks for nothing.
     *
     * Then the catalogue is changed, as if somebody had taken the setting out of
     * the JSON file: the same activity asks no more. So it is the setting that
     * counts, and not the name of the activity.
     */
    public function testOutraAtividadeAsksWhich(): void
    {
        $outra = (int) $this->banco->valor("SELECT atividade_catalogo_id FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'outra'");
        $this->assertSame([$outra], array_values(array_column(array_filter($this->s->historicoProprio->opcoes('ZZEXEMPLO')['atividades'], static fn(array $a) => $a['pede_qual']), 'atividade_catalogo_id')));
        $duas = fn(mixed $quais) => $this->s->historicoProprio->adicionar($this->ana, 'ZZEXEMPLO', ['evento' => '96ZX', 'atividades' => [$this->projeto, $outra], 'quais' => $quais]);
        // Nothing, only spaces, too long, something that is not a text, and a text about another activity.
        foreach ([null, [$outra => '   '], [$outra => str_repeat('á', 101)], [$outra => ['x']], 'texto', [$this->projeto => 'Montagem']] as $ruim) {
            $this->assertSame(["qual_$outra"], array_keys($this->errosDe(fn() => $duas($ruim))), (string) json_encode($ruim));
        }
        $this->assertSame([], $this->ler()['fatos'], 'All or nothing.');

        $duas([$outra => ' Montagem  das tendas ', $this->projeto => 'ninguém pediu']);
        $this->assertEqualsCanonicalizing([['Projeto', null], ['Outra atividade', 'Montagem das tendas']], array_map(static fn(array $f) => [$f['atividade'], $f['atividade_texto']], $this->ler()['fatos']));

        // She corrects the line: first the text, and then it was Final, which has no text.
        $linha = array_column($this->ler()['fatos'], 'historico_id', 'atividade')['Outra atividade'];
        $corrigir = fn(int $linha, int $atividade, array $quais) => $this->s->historicoProprio->corrigir($this->ana, 'ZZEXEMPLO', $linha, ['evento' => '96ZX', 'atividade' => $atividade, 'quais' => $quais]);
        $this->assertSame(["qual_$outra"], array_keys($this->errosDe(fn() => $corrigir($linha, $outra, []))));
        $linha = $corrigir($linha, $outra, [$outra => 'Rádio']);
        $this->assertSame('Rádio', array_column($this->ler()['fatos'], 'atividade_texto', 'atividade')['Outra atividade']);
        $corrigir($linha, $this->final, []);
        $this->assertNull(array_column($this->ler()['fatos'], 'atividade_texto', 'atividade')['Final']);

        $this->s->cadastros->salvar('atividade_catalogo', 'ZZEXEMPLO', 'outra', ['nome' => 'Outra atividade', 'pede_qual' => false], null);
        $duasOutra = $this->s->historicoProprio->adicionar($this->ana, 'ZZEXEMPLO', ['evento_texto' => 'Regional Sul', 'ano' => 2001, 'atividades' => [$outra]]);
        $this->assertCount(1, $duasOutra);
    }

    /**
     * What she wrote is about her: it is in the copy of her data, and it is
     * gone when she is erased.
     *
     * When she only takes the line out, the row that cancels it does not repeat
     * her words.
     */
    public function testWhatSheWroteIsHerData(): void
    {
        $outra = (int) $this->banco->valor("SELECT atividade_catalogo_id FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'outra'");
        $linha = $this->adicionar(['evento' => '96ZX', 'atividade' => $outra, 'quais' => [$outra => 'Montagem inventada']]);
        $this->s->historicoProprio->remover($this->ana, $linha);
        $this->assertSame(['Montagem inventada', null], $this->banco->coluna('SELECT atividade_texto FROM voluntario_historico WHERE pessoa_id = ? ORDER BY historico_id', [$this->ana]));

        $codigo = (string) $this->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$this->ana]);
        $this->assertSame('Montagem inventada', $this->s->exportacao->montar($this->ana, $this->usuarioCom('admin', 'platform_admin', ScopeNode::platform()), 'PEDIDO-1')['Histórico de atividades'][0]['Qual']);
        $this->s->exclusao->excluir($codigo, 'PEDIDO-2', null);
        $this->assertSame(0, $this->quantas('voluntario_historico', "atividade_texto = 'Montagem inventada'"));
    }

    /** The list offers past events only, and the activities as a tree. */
    public function testWhatSheMayChooseFrom(): void
    {
        $o = $this->s->historicoProprio->opcoes('ZZEXEMPLO');
        $this->assertSame([['codigo' => '96ZX', 'nome' => 'Competição Nacional 2098', 'ano' => 2098]], $o['eventos']);
        $this->assertSame([0, 0, 1, 1], array_slice(array_column($o['atividades'], 'nivel'), 0, 4), 'Relatórios, Segurança, and the two under Segurança.');

        $this->con->exec("UPDATE evento SET ano = 2099, data_inicio = '2099-03-18' WHERE evento_id = '96ZX'");
        $this->assertSame([], $this->s->historicoProprio->opcoes('ZZEXEMPLO')['eventos'], 'It is in March, and today is in January.');
        $this->assertSame(['evento'], array_keys($this->errosDe(fn() => $this->adicionar(['evento' => '96ZX']))));
    }

    /** What cannot be: a year to come, no event, an activity of nowhere. */
    public function testWhatIsRefused(): void
    {
        foreach ([
            'ano' => ['evento_texto' => 'Regional', 'ano' => 2100],
            'evento_texto' => ['ano' => 2097],
            'atividade' => ['evento' => '96ZX', 'atividade' => 0],
        ] as $campo => $fato) {
            $this->assertSame([$campo], array_keys($this->errosDe(fn() => $this->adicionar($fato))));
        }
        $this->assertSame([], $this->ler()['fatos']);
    }

    /** The same event, in the same activity, counts once, however she writes it. Another activity in the same event is another line, of the same event. */
    public function testTheSameThingOnlyOnce(): void
    {
        $this->adicionar(['evento' => '96ZX']);
        $this->adicionar(['evento_texto' => 'Regional Sul', 'ano' => 2001]);

        $this->assertSame(['atividade'], array_keys($this->errosDe(fn() => $this->adicionar(['evento_texto' => 'competicao  nacional 2098', 'ano' => 2098]))), 'She typed the name of the one in the list.');
        $this->assertSame(['atividade'], array_keys($this->errosDe(fn() => $this->adicionar(['evento_texto' => 'REGIONAL SUL', 'ano' => 2001]))));
        $this->adicionar(['evento' => '96ZX', 'atividade' => $this->final]);
        $this->assertSame([3, 2], [count($this->ler()['fatos']), $this->ler()['eventos']]);
    }

    /** There is a limit of 200 lines, so that nobody fills the database. It is far from any real history, so the message says who can help, with the address. */
    public function testAFullHistorySaysWhoToWriteTo(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->nosso(['evento_texto' => "Regional $i"]);
        }
        $this->assertSame(['evento' => 'O seu histórico está cheio. Para incluir mais, escreva para voluntarios@exemplo.invalid.'], $this->errosDe(fn() => $this->adicionar(['evento_texto' => 'Mais um', 'ano' => '2001'])));
    }

    /** She corrects and removes what she wrote. */
    public function testSheChangesOnlyWhatSheWrote(): void
    {
        $dela = $this->adicionar(['evento' => '96ZX']);
        $nossa = $this->nosso();
        $bruno = $this->novata('Bruno Teste');
        $corrigir = fn(int $quem, int $qual) => $this->s->historicoProprio->corrigir($quem, 'ZZEXEMPLO', $qual, ['evento' => '96ZX', 'atividade' => $this->final]);

        $mensagens = [];
        foreach ([[$this->ana, $nossa], [$bruno, $dela], [$this->ana, 999999999]] as [$quem, $qual]) {
            $mensagens[] = $this->recusa(Recusado::NAO_EXISTE, fn() => $corrigir($quem, $qual))->getMessage();
            $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->historicoProprio->remover($quem, $qual));
        }
        $this->assertCount(1, array_unique($mensagens), 'Ours, somebody else\'s, or none: the answer is the same, so it tells nothing.');

        $nova = $corrigir($this->ana, $dela);
        $this->assertSame(['Final', 'Projeto'], array_column($this->ler()['fatos'], 'atividade'));
        $this->s->historicoProprio->remover($this->ana, $nova);
        $this->assertSame([$nossa], array_column($this->ler()['fatos'], 'historico_id'));
        $this->assertSame(4, $this->quantas('voluntario_historico', "pessoa_id = $this->ana"), 'Nothing is ever erased: the correction and the removal are new rows.');
    }

    /** HR checked what she wrote and corrected it. From then on it is ours, and she cannot change it back. */
    public function testWhatHrCorrectedIsNoLongerHers(): void
    {
        $dela = $this->adicionar(['evento' => '96ZX']);
        $nossa = $this->s->historico->corrigir($dela, ['certeza' => Historico::ALOCADO], 'Conferido.', null);

        $this->assertSame([false, 'Nos nossos registros'], [$this->ler()['fatos'][0]['minha'], $this->ler()['fatos'][0]['certeza_rotulo']]);
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->historicoProprio->remover($this->ana, $nossa));
    }

    /**
     * "Nunca participei" makes her a newcomer, which rules may ask about.
     * Not knowing anything about her is not the same as knowing she is new.
     */
    public function testNeverTookPart(): void
    {
        $this->assertSame([false, false], [$this->ler()['novato'], $this->ler()['nunca_participou']]);

        $this->s->historicoProprio->nuncaParticipei($this->ana, 'ZZEXEMPLO', true);
        $this->assertSame([true, true], [$this->ler()['novato'], $this->ler()['nunca_participou']]);
        $this->assertNull($this->s->voluntariado->situacao($this->ana, 'ZZEXEMPLO')['estado'], 'Ticking a box is not asking to be a volunteer.');

        $dela = $this->adicionar(['evento' => '96ZX']);
        $this->s->historicoProprio->remover($this->ana, $dela);
        $this->assertFalse($this->ler()['novato'], 'Adding something took the mark away, and it does not come back by itself.');

        $this->nosso();
        $this->recusa(Recusado::ESTADO, fn() => $this->s->historicoProprio->nuncaParticipei($this->ana, 'ZZEXEMPLO', true));
    }

    /** Years ago she told us "I took part in 4", and only one event is on record. For counting, the larger number is used; and she is no newcomer, whatever she ticks. */
    public function testTheNumberSheDeclaredBefore(): void
    {
        $this->s->ficha->declararParticipacoes($this->ana, 'ZZEXEMPLO', 4, '2097-01-01');
        $this->s->historicoProprio->nuncaParticipei($this->ana, 'ZZEXEMPLO', true);
        $this->assertSame([4, false], [$this->ler()['eventos'], $this->ler()['novato']]);

        $this->nosso();
        $this->assertSame(4, $this->ler()['eventos']);
    }

    /** She was given a place and did not come. It is on record, she sees it, and it is not an event she took part in. */
    public function testAnAbsenceIsNotTakingPart(): void
    {
        $this->nosso(['certeza' => Historico::CONFIRMADO, 'resultado' => 'ausente']);
        $this->assertSame(['ausente'], array_column($this->ler()['fatos'], 'resultado'));
        $this->assertSame(0, $this->ler()['eventos']);
    }

    /** Something of ours is wrong. She says so, HR reads it and answers, and she sees that somebody looked. Nothing changes by itself. */
    public function testPointingOutAMistakeOfOurs(): void
    {
        $nossa = $this->nosso();
        $dela = $this->adicionar(['evento' => '96ZX']);
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->historicoProprio->apontarErro($this->ana, $dela, 'Errado.'));
        $this->assertSame(['texto'], array_keys($this->errosDe(fn() => $this->s->historicoProprio->apontarErro($this->ana, $nossa, ' '))));

        $this->s->historicoProprio->apontarErro($this->ana, $nossa, 'Não fui.');
        $this->s->historicoProprio->apontarErro($this->ana, $nossa, 'Fui em outra atividade.');
        $this->assertSame(['Fui em outra atividade.'], $this->banco->coluna('SELECT texto FROM voluntario_historico_apontamento'), 'One question at a time for HR: the last one.');
        $this->assertSame([true, false], [$this->ler()['fatos'][1]['apontada'], $this->ler()['fatos'][1]['conferida']]);

        $id = (int) $this->banco->valor('SELECT apontamento_id FROM voluntario_historico_apontamento');
        $deOutro = $this->usuarioCom('de-outro', 'volunteer_hr', ScopeNode::programa('AERO'));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->historicoProprio->responder($id, false, $deOutro));
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->s->historicoProprio->responder($id, false, $rh);
        $this->assertSame([false, true], [$this->ler()['fatos'][1]['apontada'], $this->ler()['fatos'][1]['conferida']]);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->historicoProprio->responder($id, true, $rh));
    }
}
