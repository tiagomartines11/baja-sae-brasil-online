<?php
declare(strict_types=1);

namespace Baja\Tests\Pessoa\Db;

use Baja\Model\User;
use Baja\Pessoa\Duplicatas;
use Baja\Pessoa\Links;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Voluntario\Db\InscricaoDbTestCase;
use Baja\Voluntario\Cli\Comando;
use Baja\Voluntario\Cli\DuplicatasComando;
use Baja\Voluntario\EstadoCadastro;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Historico;
use Baja\Voluntario\Importacao\Tabela;
use PHPUnit\Framework\Attributes\Group;

/**
 * Two records that may be the same person (BAJAAPP-119).
 *
 * THE USUAL STORY
 *
 * Ana worked in 2098. The old spreadsheet brought her in, with an address she
 * no longer uses. In January 2099 she signs in to the forum with her new
 * address, the system does not recognise her, and she says "I am new". Now
 * there are two Anas:
 *
 *     the OLD record   her history, her rank, no forum account
 *     the NEW record   her forum account and her sign-up
 *
 * The system noticed the same name and put the pair on a list. HR decides.
 *
 * WHY IT MATTERS
 *
 * Left apart, Ana looks like a newcomer with no experience. Joined by
 * mistake with somebody else, she would see that person's data. So only a
 * person decides, and a join can be undone.
 */
#[Group('voluntarios')]
final class DuplicatasTest extends InscricaoDbTestCase
{
    private User $rh;
    private string $pasta;
    private string $saida = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->usuarioCom('admin', 'platform_admin', ScopeNode::platform());
        $this->pasta = sys_get_temp_dir() . '/duplicatas-' . bin2hex(random_bytes(6));
        mkdir($this->pasta, 0700);
    }

    protected function tearDown(): void
    {
        if (isset($this->pasta)) {
            array_map('unlink', glob($this->pasta . '/*'));
            rmdir($this->pasta);
        }
        parent::tearDown();
    }

    /** A record as an import leaves it: a name, an address, a registration, and one job in 2098. */
    private function antiga(string $nome, string $email = 'antigo@exemplo.invalid', string $atividade = 'projeto'): int
    {
        $id = $this->s->pessoas->criar(['nome' => $nome], 'importacao');
        $this->s->pessoas->adicionarEmail($id, $email);
        $this->s->registroCadastro->criar('ZZEXEMPLO', $id, EstadoCadastro::APROVADO, 'importacao');
        $this->trabalhou($id, $atividade);
        return $id;
    }

    private function trabalhou(int $pessoaId, string $atividade, string $programa = 'ZZEXEMPLO'): void
    {
        $this->s->historico->registrar($pessoaId, ['atividade_catalogo_id' => $this->atividade($atividade, programa: $programa), 'certeza' => 'alocado', 'evento_texto' => 'Nacional 2098', 'ano' => 2098], null);
    }

    private function codigo(int $pessoaId): string
    {
        return (string) $this->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$pessoaId]);
    }

    private function par(int $a, int $b): int
    {
        return $this->s->pessoas->paresEntre($this->s->pessoas->registros($a), $this->s->pessoas->registros($b))[0];
    }

    /** HR decides about one pair. Whether it was carried out, and what the system says. */
    private function decidir(int $a, int $b, string $decisao, ?int $fica = null, ?User $quem = null): array
    {
        $this->s->pessoas->apontarDuplicata($a, $b, ['nome']);
        [$r] = $this->s->duplicatas->decidir([['par' => $this->par($a, $b), 'decisao' => $decisao, 'fica' => $this->codigo($fica ?? $a)]], $quem ?? $this->rh, true);
        return $r;
    }

    /** They are the same person, and the first record stays. When she has to confirm it, she opens the link (ConfirmacaoUniaoTest). */
    private function unir(int $fica, int $sai): void
    {
        $this->esvaziarFila();
        $r = $this->decidir($fica, $sai, Duplicatas::MESMA);
        $this->assertTrue($r['feito'], $r['texto']);
        if ($r['espera']) {
            $this->enviarFila();
            $conta = $this->s->pessoas->contaForum($fica) ?? $this->s->pessoas->contaForum($sai);
            $this->assertSame($fica, $this->s->duplicatas->usarLink($this->carteiro->segredo(), self::conta($conta, 'ana'), 'ZZEXEMPLO'));
        }
    }

    /** What the system knows about a person, whichever of their records is asked. */
    private function retrato(int $pessoaId): array
    {
        return [
            'dados' => $this->s->pessoas->dados($pessoaId),
            'conta' => $this->s->pessoas->contaForum($pessoaId),
            'fatos' => count($this->s->historico->vigentes($pessoaId, Historico::CERTEZAS)),
            'campanhas' => $this->s->inscricoes->ler($this->campanha, $pessoaId)['inscricao_id'] ?? null,
        ];
    }

    // ------------------------------------------------------------------

    /**
     * The usual story. After joining, asking about either record gives one
     * Ana, with her history, her account and her sign-up. Her phone is only on
     * the record that went, and is found too. Undoing leaves both exactly as
     * they were.
     */
    public function testJoiningTheOldRecordAndTheNewOne(): void
    {
        $velha = $this->antiga('Ana Teste');
        $nova = $this->novata('Ana Teste');
        $this->inscrever($nova);
        [$antesVelha, $antesNova] = [$this->retrato($velha), $this->retrato($nova)];
        $this->assertSame([1, 0], [$antesVelha['fatos'], $antesNova['fatos']]);
        [$lista] = $this->s->duplicatas->pendentes($this->rh)['pares'];
        $this->assertSame([[$velha, $nova], ['nome']], [$lista['pessoas'], $lista['sinais']]);

        $this->unir($velha, $nova);

        $ana = $this->retrato($velha);
        $this->assertSame($ana, $this->retrato($nova));
        $this->assertSame([1, $antesNova['conta'], $antesNova['campanhas']], [$ana['fatos'], $ana['conta'], $ana['campanhas']]);
        $this->assertSame('+5511911111111', $ana['dados']['telefone']);
        $this->assertSame([], $this->s->duplicatas->pendentes($this->rh)['pares']);
        $this->assertSame(['mesma', $this->rh->getUserId()], array_values($this->banco->linha('SELECT decisao, decidido_por FROM pessoa_duplicata WHERE duplicata_id = ?', [$lista['par']])));

        $this->s->duplicatas->separar($this->codigo($nova), $this->rh);
        $this->assertSame([$antesVelha, $antesNova], [$this->retrato($velha), $this->retrato($nova)]);
        $this->assertFalse($this->s->pessoas->apontarDuplicata($velha, $nova, ['nome']), 'They are two people: HR is not asked again.');
        $this->assertSame('diferente', $this->banco->valor('SELECT decisao FROM pessoa_duplicata WHERE duplicata_id = ?', [$lista['par']]));
    }

    /**
     * Both records have areas in her own words. HR reads the two texts before
     * deciding. Afterwards the record that stays says which one counts, as
     * with the company. The other text is not lost: it is in the copy of her
     * data, and comes back when the records are taken apart.
     */
    public function testBothRecordsHaveAreasInTheirOwnWords(): void
    {
        [$velha, $nova] = [$this->antiga('Ana Teste'), $this->novata('Ana Teste')];
        $this->s->pessoas->definir($velha, ['outras_areas' => 'Solda']);
        $this->s->pessoas->definir($nova, ['outras_areas' => 'Pintura']);
        $this->assertSame(['Solda', 'Pintura'], array_map(fn(int $id): string => $this->s->duplicatas->comparar($id)['outras areas'], [$velha, $nova]));

        $this->unir($velha, $nova);
        foreach ([$velha, $nova] as $registro) {
            $this->assertSame('Solda', $this->s->pessoas->dados($registro)['outras_areas']);
        }
        $this->assertSame(['Solda', 'Pintura'], array_column($this->s->exportacao->montar($velha, $this->rh, 'LGPD-1')['Cadastro'], 'Outras áreas'));

        $this->s->duplicatas->separar($this->codigo($nova), $this->rh);
        $this->assertSame(['Solda', 'Pintura'], array_map(fn(int $id): ?string => $this->s->pessoas->dados($id)['outras_areas'], [$velha, $nova]));
    }

    /** Joined, she clears the field: the text of her other record does not come up in its place. */
    public function testClearingTheAreasClearsThemOnBothRecords(): void
    {
        [$velha, $nova] = [$this->antiga('Ana Teste'), $this->novata('Ana Teste')];
        $this->s->pessoas->definir($velha, ['outras_areas' => 'Solda']);
        $this->s->pessoas->definir($nova, ['outras_areas' => 'Pintura']);
        $this->unir($velha, $nova);
        $this->s->pessoas->definir($velha, ['outras_areas' => null]);
        $this->assertNull($this->s->pessoas->dados($velha)['outras_areas']);
    }

    /**
     * Two people really called Ana Teste. HR says so once. Later one of them
     * turns out to have a second record too: what was decided holds for that
     * one, and nobody is asked again.
     */
    public function testTwoDifferentPeopleAreNotAskedAboutAgain(): void
    {
        [$ana, $outra] = [$this->antiga('Ana Teste'), $this->antiga('Ana Teste', 'outra@exemplo.invalid')];
        $this->assertTrue($this->decidir($ana, $outra, Duplicatas::DIFERENTE)['feito']);
        $this->assertSame($ana, $this->s->pessoas->sobrevivente($ana));
        $this->assertSame($outra, $this->s->pessoas->sobrevivente($outra));

        $repetida = $this->antiga('Ana T.', 'terceira@exemplo.invalid');
        $this->unir($ana, $repetida);
        $this->assertFalse($this->s->pessoas->apontarDuplicata($repetida, $outra, ['email']));
        $this->assertSame([], $this->s->duplicatas->pendentes($this->rh)['pares']);
    }

    /**
     * Three records of one person, and pairs between all of them. Deciding two
     * pairs joins the three, and the third pair has no question left.
     */
    public function testThreeRecordsOfOnePerson(): void
    {
        [$a, $b, $c] = [$this->antiga('Ana Teste', 'a@exemplo.invalid'), $this->antiga('Ana Teste', 'b@exemplo.invalid'), $this->antiga('Ana Teste', 'c@exemplo.invalid')];
        $this->s->pessoas->apontarDuplicata($a, $c, ['nome']);
        $this->unir($b, $a);
        $this->unir($c, $b);
        $this->assertSame([], $this->s->duplicatas->pendentes($this->rh)['pares']);
        $this->assertSame([$c, $b, $a], $this->s->pessoas->registros($a));

        // Taking b out again takes a with it: they were joined before.
        $this->s->duplicatas->separar($this->codigo($b), $this->rh);
        $this->assertSame([[$c], [$b, $a]], [$this->s->pessoas->registros($c), $this->s->pessoas->registros($a)]);
    }

    /**
     * Two CPFs mean two people, so joining is refused. Unless HR checked with
     * Ana that one number was typed wrong: then that one is deleted, and she
     * has a single CPF.
     */
    public function testTwoCpfsAreTwoPeopleUnlessOneIsWrong(): void
    {
        [$certa, $errada] = [$this->antiga('Ana Teste'), $this->antiga('Ana Teste', 'b@exemplo.invalid')];
        $this->s->cpf->guardar($certa, self::cpf('123123123'), 'manual');
        $this->s->cpf->guardar($errada, self::cpf('321321321'), 'manual');

        $r = $this->decidir($certa, $errada, Duplicatas::MESMA);
        $this->assertFalse($r['feito']);
        $this->assertStringContainsString('CPF', $r['texto']);
        $this->assertSame($errada, $this->s->pessoas->sobrevivente($errada));

        $this->assertTrue($this->decidir($certa, $errada, Duplicatas::MESMA_CPF_ERRADO)['feito']);
        $this->assertSame([$certa], $this->s->cpf->buscar(self::cpf('123123123')));
        $this->assertSame([], $this->s->cpf->buscar(self::cpf('321321321')));
    }

    /** Ana typed her number on both records. It is the same, so nothing is wrong with it, and it stays also when they are told apart. */
    public function testTheSameCpfOnBothIsNoReasonToRefuse(): void
    {
        [$ana, $repetida] = [$this->antiga('Ana Teste'), $this->antiga('Ana Teste', 'b@exemplo.invalid')];
        foreach ([$ana, $repetida] as $registro) {
            $this->s->cpf->guardar($registro, self::cpf('321321321'), 'manual');
        }
        $this->assertStringContainsString('é o mesmo', $this->decidir($ana, $repetida, Duplicatas::MESMA_CPF_ERRADO)['texto']);
        $this->assertTrue($this->decidir($ana, $repetida, Duplicatas::MESMA)['feito']);
        $this->assertSame([$ana], $this->s->cpf->buscar(self::cpf('321321321')));
        // HR checks her document: there is nobody else to ask.
        $this->assertSame(0, $this->s->cpf->conferirIdentidade($repetida, 'gov.br', $this->user('rh')));
        $this->assertTrue($this->s->cpf->identidadeConferida($ana));
    }

    /**
     * Joined, and the only CPF is on the record that went. Ana types another
     * number later: it replaces the old one. She never has two.
     */
    public function testANewCpfReplacesTheOneOnTheOtherRecord(): void
    {
        [$ana, $repetida] = [$this->antiga('Ana Teste'), $this->antiga('Ana Teste', 'b@exemplo.invalid')];
        $this->s->cpf->guardar($repetida, self::cpf('321321321'), 'manual');
        $this->unir($ana, $repetida);
        $this->assertSame([$ana], $this->s->cpf->buscar(self::cpf('321321321')));

        $this->s->cpf->guardar($ana, self::cpf('123123123'), 'inscricao');
        $this->assertSame([], $this->s->cpf->buscar(self::cpf('321321321')));
        $this->assertSame(1, $this->quantas('pessoa_documento', "pessoa_id IN ($ana, $repetida)"));
    }

    /**
     * Ana made two forum accounts, and signed in with both. One person has one
     * account: the one of the record that stays. The other opens nothing any
     * more, and does not connect again by itself.
     */
    public function testTwoForumAccounts(): void
    {
        [$ana, $outra] = [$this->novata('Ana Teste'), $this->novata('Ana Teste')];
        [$fica, $sai] = [$this->s->pessoas->contaForum($ana), $this->s->pessoas->contaForum($outra)];
        $r = $this->decidir($ana, $outra, Duplicatas::MESMA);
        $this->assertStringContainsString('conta do fórum', $r['texto']);
        $this->assertSame($fica, $this->s->pessoas->contaForum($outra));
        $this->assertNull($this->s->pessoas->porConta($sai));
        $this->assertNull($this->s->contas->entrar(self::conta($sai, 'ana'), 'ZZEXEMPLO'));
    }

    /**
     * Ana signed up with both records, on Monday from the old one and on
     * Tuesday from the new one. Tuesday's counts, whichever record stays. The
     * other candidacy is withdrawn, with the reason and who did it, so that
     * the selection does not see her twice.
     */
    public function testTwoSignUpsBecomeOne(): void
    {
        [$primeira, $segunda] = [$this->novata('Ana Teste'), $this->novata('Ana Teste')];
        $deSegunda = $this->inscrever($primeira);
        $this->clock->moveTo('2099-01-12 10:00:00');
        $deTerca = $this->inscrever($segunda);

        $r = $this->decidir($primeira, $segunda, Duplicatas::MESMA);
        $this->assertStringContainsString('1 candidatura(s) repetida(s)', $r['texto']);

        $this->assertSame(['desistiu', 'inscrito'], [$this->estado($deSegunda), $this->estado($deTerca)]);
        $this->assertSame($deTerca, $this->candidatura($primeira));
        $this->assertCount(1, $this->s->inscricoes->ler($this->campanha, $primeira)['candidaturas']);
        $mudanca = $this->banco->linha('SELECT origem, motivo, autor_id FROM voluntario_candidatura_mudanca WHERE candidatura_id = ? ORDER BY mudanca_id DESC LIMIT 1', [$deSegunda]);
        $this->assertSame('rh', $mudanca['origem']);
        $this->assertStringContainsString('repetidos', $mudanca['motivo']);
        $this->assertSame($this->rh->getUserId(), (int) $mudanca['autor_id']);

        // She corrects an answer: the same sign-up changes, and no other appears.
        $this->assertSame($deTerca, $this->inscrever($primeira));
        $this->assertSame('desistiu', $this->estado($deSegunda));
    }

    /**
     * Ana was selected with the first record, and signed up again with the
     * second. Her place is worth more than the newer form: it stays. If both
     * records have a place, nobody guesses: HR withdraws one first.
     */
    public function testAPlaceIsNeverLostByJoining(): void
    {
        $comLugar = $this->selecionada('Ana Teste');
        $ana = (int) $this->banco->valor('SELECT pessoa_id FROM voluntario_inscricao JOIN voluntario_candidatura USING (inscricao_id) WHERE candidatura_id = ?', [$comLugar]);
        $this->clock->moveTo('2099-01-12 10:00:00');
        $outra = $this->novata('Ana Teste');
        $nova = $this->inscrever($outra);
        $this->unir($outra, $ana);
        $this->assertSame(['selecionado', 'desistiu'], [$this->estado($comLugar), $this->estado($nova)]);

        // HR's list has her once, by the record that stayed.
        $lista = $this->s->itens->comLugar($this->rodada);
        $this->assertSame([[$comLugar, $outra]], array_map(static fn(array $c) => [(int) $c['candidatura_id'], (int) $c['pessoa_id']], $lista));

        [$um, $dois] = [$this->selecionada('Bia Teste'), $this->selecionada('Bia Teste')];
        [$bia, $biaDeNovo] = array_map(fn(int $c) => (int) $this->banco->valor('SELECT pessoa_id FROM voluntario_inscricao JOIN voluntario_candidatura USING (inscricao_id) WHERE candidatura_id = ?', [$c]), [$um, $dois]);
        $r = $this->decidir($bia, $biaDeNovo, Duplicatas::MESMA);
        $this->assertFalse($r['feito']);
        $this->assertSame(['selecionado', 'selecionado'], [$this->estado($um), $this->estado($dois)]);
        $this->assertSame($biaDeNovo, $this->s->pessoas->sobrevivente($biaDeNovo));

        // Refused means nothing happened, also what comes before the refusal: the CPF is still there.
        $this->s->cpf->guardar($biaDeNovo, self::cpf('321321321'), 'manual');
        $this->assertFalse($this->decidir($bia, $biaDeNovo, Duplicatas::MESMA_CPF_ERRADO)['feito']);
        $this->assertSame([$biaDeNovo], $this->s->cpf->buscar(self::cpf('321321321')));
    }

    /**
     * HR refused Ana. She signed up again with a second account, and that
     * one is waiting: after joining, the refusal is what counts. When the
     * second one already has a place, HR has to decide first.
     */
    public function testARefusalIsNotLostByJoining(): void
    {
        [$recusada, $outra] = [$this->novata('Ana Teste'), $this->novata('Ana Teste')];
        $rh = $this->user('rh');
        $this->s->candidaturas->mudar($this->inscrever($recusada), EstadoCandidatura::RECUSADO, 'rh', 'Motivo interno', $rh);
        $this->clock->moveTo('2099-01-11 10:00:00');
        $nova = $this->inscrever($outra);
        $this->banco->executar("UPDATE voluntario_candidatura SET estado = 'selecionado' WHERE candidatura_id = ?", [$nova]);
        $this->assertFalse($this->decidir($outra, $recusada, Duplicatas::MESMA)['feito']);
        $this->banco->executar("UPDATE voluntario_candidatura SET estado = 'inscrito' WHERE candidatura_id = ?", [$nova]);
        $this->unir($outra, $recusada);
        $this->assertSame('desistiu', $this->estado($nova));
        $this->assertSame(['recusado'], $this->banco->coluna("SELECT estado FROM voluntario_candidatura WHERE rodada_id = ? AND estado <> 'desistiu'", [$this->rodada]));
    }

    /**
     * The report round of this same season was imported on the old record:
     * "delivered". She signs up to the competition with the new one. These are
     * two rounds, so nothing is withdrawn, and her page shows both.
     */
    public function testRoundsOfTheSameCampaignOnTwoRecordsAddUp(): void
    {
        $relatorio = $this->s->rodadas->salvarRodada($this->campanha, 'relatorio-2099', ['nome' => 'Relatórios', 'conclusao' => 'entrega', 'inicio' => '2099-01-01', 'fim' => '2099-02-01'], null);
        $velha = $this->antiga('Ana Teste');
        $this->s->candidaturas->importar($velha, $relatorio, EstadoCandidatura::ENTREGUE, null);
        $nova = $this->novata('Ana Teste');
        $this->inscrever($nova);
        $this->unir($velha, $nova);

        $i = $this->s->inscricoes->ler($this->campanha, $velha);
        $this->assertNotNull($i['enviada_em'], 'The form is the one she sent, not the import\'s empty sign-up.');
        $estados = array_column($i['candidaturas'], 'estado', 'codigo');
        ksort($estados);
        $this->assertSame(['presencial' => 'inscrito', 'relatorio-2099' => 'confirmado'], $estados, 'as she may know them');
    }

    /**
     * A round that is over is the past: two records that both applied to it
     * keep what they have. Nobody "withdrew" from an event of last year.
     */
    public function testThePastIsNotRewritten(): void
    {
        $passada = $this->s->rodadas->idDaRodada('exemplo-2098', 'presencial');
        [$a, $b] = [$this->antiga('Ana Teste'), $this->antiga('Ana Teste', 'b@exemplo.invalid')];
        foreach ([$a, $b] as $id) {
            $this->s->candidaturas->importar($id, $passada, EstadoCandidatura::NAO_SELECIONADO, null);
        }
        // The report round still has days to go, but both already delivered: that is a fact too.
        $relatorio = $this->s->rodadas->salvarRodada($this->campanha, 'relatorio-2099', ['nome' => 'Relatórios', 'conclusao' => 'entrega', 'inicio' => '2099-01-01', 'fim' => '2099-02-01'], null);
        foreach ([$a, $b] as $id) {
            $this->s->candidaturas->importar($id, $relatorio, EstadoCandidatura::ENTREGUE, null);
        }
        $this->unir($a, $b);
        $this->assertSame(0, $this->quantas('voluntario_candidatura', "estado = 'desistiu'"));
    }

    /**
     * Both records say "graduated in 2090", in different schools. Ana fills in
     * the form: what she says today replaces both, and does not become a third
     * degree. The same goes for how many times she took part.
     */
    public function testWhatSheSaysNowReplacesWhatBothRecordsSaid(): void
    {
        $velha = $this->antiga('Ana Teste');
        $nova = $this->novata('Ana Teste');
        foreach ([$velha => 'Escola Um', $nova => 'Escola Dois'] as $id => $escola) {
            $this->s->ficha->registrarFormacao($id, 'graduacao', 'Engenharia', $escola, 2089, true);
            $this->s->ficha->declararParticipacoes($id, 'ZZEXEMPLO', 3, '2099-01-01');
        }
        $this->unir($velha, $nova);
        $this->inscrever($nova);
        $this->s->ficha->declararParticipacoes($velha, 'ZZEXEMPLO', 5, '2099-01-10');

        $dela = "pessoa_id IN ($velha, $nova)";
        $this->assertSame([2090], array_map('intval', $this->banco->coluna("SELECT ano_conclusao FROM pessoa_formacao WHERE $dela")));
        $this->assertSame([5], array_map('intval', $this->banco->coluna("SELECT quantidade FROM pessoa_participacoes WHERE $dela")));
    }

    /**
     * Ana signs in with the account of the new record, and the forum has her
     * old address now. We write to that one, although it is on the other record.
     */
    public function testWeWriteToTheAddressSheKeepsUpToDate(): void
    {
        $velha = $this->antiga('Ana Teste', 'antigo@exemplo.invalid');
        $nova = $this->novata('Ana Teste');
        $this->unir($nova, $velha);
        $this->assertSame('ana@exemplo.invalid', $this->s->pessoas->emailPrincipal($velha)['email']);
        $this->s->contas->entrar(self::conta($this->s->pessoas->contaForum($nova), 'ana', email: 'antigo@exemplo.invalid'), 'ZZEXEMPLO');
        $this->assertSame('antigo@exemplo.invalid', $this->s->pessoas->emailPrincipal($nova)['email']);
        $this->assertSame(1, $this->quantas('pessoa_email', "email = 'antigo@exemplo.invalid'"), 'She has it already: not written twice.');
    }

    /**
     * Ana and Bia were joined by mistake, and a link for "Ana" went to Bia's
     * address. After they are separated that link must open nothing, or Bia's
     * account would be connected to Ana. An e-mail still waiting to go to that
     * address does not go either.
     */
    public function testAfterSeparatingNothingOfOneReachesTheOther(): void
    {
        [$ana, $bia] = [$this->antiga('Ana Teste', 'ana@exemplo.invalid'), $this->antiga('Bia Teste', 'bia@exemplo.invalid')];
        $this->unir($ana, $bia);
        $emailDeBia = (int) $this->banco->valor("SELECT email_id FROM pessoa_email WHERE pessoa_id = ?", [$bia]);
        $link = $this->s->links->criar($ana, $emailDeBia, Links::CONTA, null);
        $this->s->contas->pedirLink('bia@exemplo.invalid', 'ZZEXEMPLO');

        $this->s->duplicatas->separar($this->codigo($bia), $this->rh);

        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->contas->usarLink($link['segredo'], self::conta(900900, 'bia'), 'ZZEXEMPLO'));
        $this->assertSame(['cancelado' => 1], $this->enviarFila());
        $this->assertSame([], $this->carteiro->enviados);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->duplicatas->separar($this->codigo($ana), $this->rh));
    }

    /**
     * Whoever manages AERO sees people with a tie to AERO. Of a pair with
     * somebody known only to another program, they learn that it exists, and
     * neither see it nor decide it. Of a pair of their own people, whoever
     * manages sees it, and only HR decides: joining somebody to an approved
     * record approves them.
     */
    public function testEachManagerDecidesOnlyAboutTheirOwnPeople(): void
    {
        $gerente = $this->usuarioCom('gerente', 'program_manager', ScopeNode::programa('AERO'));
        $aero = $this->usuarioCom('aero', 'volunteer_hr', ScopeNode::programa('AERO'));
        [$um, $dois, $deFora] = [$this->pessoa('Ana Teste'), $this->pessoa('Ana Teste'), $this->antiga('Ana Teste')];
        $this->trabalhou($um, 'asa', 'AERO');
        $this->trabalhou($dois, 'asa', 'AERO');
        $this->s->pessoas->apontarDuplicata($um, $dois, ['nome']);
        $this->s->pessoas->apontarDuplicata($um, $deFora, ['nome']);

        $lista = $this->s->duplicatas->pendentes($aero);
        $this->assertSame([[$um, $dois]], array_column($lista['pares'], 'pessoas'));
        $this->assertSame(1, $lista['de_outros']);
        $this->assertCount(2, $this->s->duplicatas->pendentes($this->rh)['pares']);

        foreach ([Duplicatas::MESMA, Duplicatas::DIFERENTE] as $decisao) {
            $this->assertFalse($this->decidir($um, $deFora, $decisao, quem: $aero)['feito']);
        }
        $this->assertSame($lista, $this->s->duplicatas->pendentes($gerente));
        $this->assertFalse($this->decidir($um, $dois, Duplicatas::MESMA, quem: $gerente)['feito']);
        $this->assertTrue($this->decidir($um, $dois, Duplicatas::MESMA, quem: $aero)['feito']);
        $this->unir($um, $deFora);
        $ninguem = $this->usuarioCom('baja', 'volunteer_hr', ScopeNode::programa('BAJA'));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->duplicatas->separar($this->codigo($dois), $ninguem));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->duplicatas->separar('nao-existe', $this->rh));
    }

    // ------------------------------------------------------------------

    private function rodar(string ...$opcoes): int
    {
        $this->saida = '';
        $comando = new DuplicatasComando($this->s, function (string $t): void { $this->saida .= $t; }, dirname(__DIR__, 3));
        return $comando->rodar(['--autor=zzrbac_admin', ...$opcoes]);
    }

    /** Fills in the column "decisao" as HR would in a spreadsheet program: row number => what is written there. */
    private function preencher(string $arquivo, array $decisoes): string
    {
        $linhas = array_map(static fn(string $l) => str_getcsv($l, ';', '"', ''), explode("\r\n", trim(file_get_contents($arquivo))));
        foreach ($decisoes as $numero => $texto) {
            $linhas[$numero - 1][1] = $texto;
        }
        $novo = $this->pasta . '/decisoes-' . bin2hex(random_bytes(4)) . '.csv';
        $saida = fopen($novo, 'w');
        array_map(static fn(array $l) => fputcsv($saida, $l, ';', '"', ''), $linhas);
        fclose($saida);
        return $novo;
    }

    /**
     * The command, as João runs it: list, fill in, simulate, write, undo.
     * The names go only to the file, which nobody else can read. The screen
     * has pair numbers and random codes. The simulation writes nothing and
     * says the same as the real run, also for a third record that depends on
     * the first two.
     */
    public function testTheCommand(): void
    {
        [$a, $b, $c] = [$this->antiga('=Ana Teste', 'a@exemplo.invalid'), $this->antiga('Ana Teste', 'b@exemplo.invalid'), $this->antiga('Ana Teste', 'c@exemplo.invalid')];
        $this->s->cpf->guardar($a, self::cpf('123123123'), 'manual');
        $this->s->cpf->guardar($c, self::cpf('321321321'), 'manual');
        $this->s->pessoas->apontarDuplicata($a, $b, ['nome']);
        $this->s->pessoas->apontarDuplicata($b, $c, ['nome']);
        $telas = '';

        $lista = $this->pasta . '/lista.csv';
        $this->assertSame(Comando::OK, $this->rodar("--detalhes=$lista"), $this->saida);
        $telas .= $this->saida;
        $this->assertStringContainsString('2 par(es)', $this->saida);
        $this->assertSame('600', decoct(fileperms($lista) & 0777));
        $texto = file_get_contents($lista);
        $this->assertStringContainsString("'=Ana Teste", $texto, 'A spreadsheet program must not run a name as a formula.');
        $this->assertStringContainsString('2098 Nacional 2098', $texto);
        $this->assertStringNotContainsString(self::cpf('123123123'), $texto, 'The CPF is masked.');
        $this->assertCount(4, Tabela::ler($lista)->linhas);

        // Row 2 is a and row 3 is b; row 4 is b and row 5 is c.
        // a and b are the same. Then b and c cannot be: a brought a CPF, and c has another.
        $decisoes = $this->preencher($lista, [2 => 'Mesma', 4 => 'mesma']);
        $this->assertSame(Comando::FALHOU, $this->rodar("--decisoes=$decisoes"));
        $telas .= $this->saida;
        $simulado = $this->saida;
        $this->assertStringContainsString('SIMULAÇÃO', $simulado);
        $this->assertSame(0, $this->quantas('pessoa', 'unida_a_id IS NOT NULL') + $this->quantas('pessoa_duplicata', 'decisao IS NOT NULL'));

        $this->assertSame(Comando::FALHOU, $this->rodar("--decisoes=$decisoes", '--gravar'));
        $telas .= $this->saida;
        $this->assertSame(str_replace("SIMULAÇÃO: nada foi gravado.\n", "GRAVADO.\n", $simulado), $this->saida);
        $this->assertStringContainsString('1 feito(s), 1 recusado(s)', $this->saida);
        $this->assertSame([$a, $b], $this->s->pessoas->registros($b));

        $this->assertSame(Comando::OK, $this->rodar('--separar=' . $this->codigo($b)));
        $this->assertSame([$a, $b], $this->s->pessoas->registros($b), 'Only a simulation.');
        $this->assertSame(Comando::OK, $this->rodar('--separar=' . $this->codigo($b), '--gravar'));
        $telas .= $this->saida;
        $this->assertSame([$b], $this->s->pessoas->registros($b));
        foreach (['Ana', 'exemplo.invalid', '123.123', substr(self::cpf('123123123'), -5)] as $pessoal) {
            $this->assertStringNotContainsString($pessoal, $telas);
        }
    }

    /**
     * A pair is decided once. Two people of HR had the same list open: the
     * second one is refused, whatever they chose, and what the first decided
     * stays. The script answers the same, for a file filled in twice.
     */
    public function testAPairIsDecidedOnlyOnce(): void
    {
        [$ana, $outra] = [$this->antiga('Ana Teste'), $this->antiga('Ana Teste', 'outra@exemplo.invalid')];
        $this->s->pessoas->apontarDuplicata($ana, $outra, ['nome']);
        $lista = $this->pasta . '/lista.csv';
        $this->rodar("--detalhes=$lista");
        $this->assertSame(Comando::OK, $this->rodar('--decisoes=' . $this->preencher($lista, [2 => 'diferente', 3 => 'diferente']), '--gravar'));
        $this->assertSame(Comando::FALHOU, $this->rodar('--decisoes=' . $this->preencher($lista, [2 => 'mesma']), '--gravar'));
        $this->assertStringContainsString('já foi decidido: são duas pessoas', $this->saida);
        foreach (Duplicatas::DECISOES as $decisao) {
            $this->assertFalse($this->decidir($ana, $outra, $decisao)['feito'], $decisao);
        }
        $this->assertSame([$ana], $this->s->pessoas->registros($ana));
        $this->assertSame(['diferente'], $this->banco->coluna('SELECT decisao FROM pessoa_duplicata'));

        [$bia, $repetida] = [$this->antiga('Bia Teste', 'bia@exemplo.invalid'), $this->antiga('Bia Teste', 'b@exemplo.invalid')];
        $this->unir($bia, $repetida);
        $quando = $this->banco->linhas('SELECT * FROM pessoa_duplicata ORDER BY duplicata_id');
        foreach (Duplicatas::DECISOES as $decisao) {
            [$r] = $this->s->duplicatas->decidir([['par' => (int) $quando[1]['duplicata_id'], 'decisao' => $decisao, 'fica' => $this->codigo($bia)]], $this->rh, true);
            $this->assertFalse($r['feito'], $decisao);
        }
        $this->assertSame($quando, $this->banco->linhas('SELECT * FROM pessoa_duplicata ORDER BY duplicata_id'));
    }

    /** Filled in wrongly, nothing is guessed: "mesma" on both rows does not say which one stays, and an unknown word stops everything. */
    public function testABadlyFilledInFileIsRefused(): void
    {
        $this->s->pessoas->apontarDuplicata($this->antiga('Ana Teste'), $this->antiga('Ana Teste', 'b@exemplo.invalid'), ['nome']);
        $lista = $this->pasta . '/lista.csv';
        $this->rodar("--detalhes=$lista");
        foreach ([[2 => 'mesma', 3 => 'mesma'], [2 => 'sim'], [2 => 'mesma', 3 => 'diferente']] as $errado) {
            $this->assertSame(Comando::FALHOU, $this->rodar('--decisoes=' . $this->preencher($lista, $errado), '--gravar'));
        }
        $this->assertSame(0, $this->quantas('pessoa_duplicata', 'decisao IS NOT NULL'));
        $this->assertSame(Comando::OK, $this->rodar('--decisoes=' . $this->preencher($lista, [2 => 'diferente', 3 => 'diferente']), '--gravar'));
        $this->assertSame(Comando::OK, $this->rodar('--detalhes=' . $this->pasta . '/outra.csv'));
        $this->assertStringContainsString('Nenhum par', $this->saida);
        $this->assertSame(Comando::USO, $this->rodar());
    }
}
