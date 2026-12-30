<?php
declare(strict_types=1);

namespace Baja\Tests\Pessoa\Db;

use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Voluntario\Db\VoluntarioDbTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The CPF vault: how CPFs are stored, and who reads them (BAJAAPP-119).
 *
 * WHY IT MATTERS
 *
 * A CPF is what a fraudster needs to open an account in someone's name. If a
 * copy of the database leaks, it must hold no readable CPF; and inside the
 * system, whoever reads one must have been allowed to, and leaves a trace.
 *
 * The CPFs here are made up by VoluntarioDbTestCase::cpf().
 */
#[Group('voluntarios')]
final class CofreCpfTest extends VoluntarioDbTestCase
{
    /** Neither the number nor its last digits can be found in what is stored; and it can be found by CPF, dots or not. */
    public function testWhatIsStoredIsNotReadable(): void
    {
        $cpf = self::cpf('123123123');
        $ana = $this->pessoa('Ana Teste');
        $this->assertSame(CofreCpf::GRAVADO, $this->s->cpf->guardar($ana, $cpf, 'manual'));
        $this->assertSame(CofreCpf::IGUAL, $this->s->cpf->guardar($ana, $cpf, 'manual'));

        $linha = $this->banco->linha('SELECT * FROM pessoa_documento WHERE pessoa_id = ?', [$ana]);
        $this->assertStringNotContainsString($cpf, implode(' ', $linha));
        $this->assertStringNotContainsString($cpf, (string) base64_decode($linha['cpf_cifrado']));
        $this->assertNotSame(hash('sha256', $cpf), $linha['cpf_indice'], 'A plain hash could be undone by trying every CPF.');

        $comPontos = preg_replace('/(...)(...)(...)(..)/', '$1.$2.$3-$4', $cpf);
        $this->assertSame([$ana], $this->s->cpf->buscar($comPontos));
        $this->assertStringEndsWith(substr($cpf, -3), (string) $this->s->cpf->mascarado($ana));
        $this->assertStringNotContainsString(substr($cpf, 0, 8), (string) $this->s->cpf->mascarado($ana));
    }

    /**
     * Ana and Bia have the same number: one of them typed it wrong, and nobody
     * knows which. Both keep it. Then HR sees Ana's document, and the number is
     * only hers: Bia has none, and nobody else may write it. The refusal does
     * not say whose it is, nor show it. An invalid one is refused too.
     */
    public function testTypedByTwoAndCheckedWithOne(): void
    {
        $cpf = self::cpf('123123123');
        [$ana, $bia] = [$this->pessoa('Ana Teste'), $this->pessoa('Bia Teste')];
        foreach ([$ana, $bia] as $pessoa) {
            $this->assertSame(CofreCpf::GRAVADO, $this->s->cpf->guardar($pessoa, $cpf, 'manual'));
        }
        $this->assertSame([$ana, $bia], $this->s->cpf->buscar($cpf));
        $this->assertSame([[$bia], [$ana]], [$this->s->cpf->quemMais($ana), $this->s->cpf->quemMais($bia)]);
        $this->assertFalse($this->s->cpf->diferentes($ana, $bia));

        $this->assertSame(1, $this->s->cpf->conferirIdentidade($ana, 'gov.br', $this->user('rh')), 'one other person is asked again');
        $this->assertSame([$ana], $this->s->cpf->buscar($cpf));
        $this->assertSame([true, false], [$this->s->cpf->tem($ana), $this->s->cpf->tem($bia)]);
        $this->assertSame(1, $this->quantas('pessoa_duplicata', "pessoa_a_id = $ana AND pessoa_b_id = $bia AND sinais = 'cpf'"), 'HR sees the two together.');
        $recusa = $this->recusa(Recusado::EM_USO, fn() => $this->s->cpf->guardar($bia, $cpf, 'manual'));
        $this->assertStringNotContainsString($cpf, (string) $recusa, 'Neither in the message nor in the stack trace.');
        $this->assertStringNotContainsString('Ana', $recusa->getMessage());
        $this->recusa(Recusado::CPF_INVALIDO, fn() => $this->s->cpf->guardar($bia, '12345678900', 'manual'));
    }

    /**
     * Ana has history in BAJA. Four people try to read her CPF:
     *
     *   cpf reader of BAJA        yes, and it is written down
     *   volunteer manager of BAJA no: managing people does not need CPFs
     *   program manager of BAJA   no: same
     *   cpf reader of AERO        no: Ana is nothing to AERO
     *
     * And nobody signed in: no.
     */
    public function testWhoReadsACpfAndTheTraceItLeaves(): void
    {
        $cpf = self::cpf('123123123');
        $ana = $this->pessoa('Ana Teste');
        $this->s->cpf->guardar($ana, $cpf, 'manual');
        $this->s->historico->registrar($ana, ['atividade_catalogo_id' => $this->atividade('projeto'), 'certeza' => 'alocado', 'evento_id' => '96BR', 'ano' => 2099], null);
        $baja = ScopeNode::programa('BAJA');

        foreach ([
            null,
            $this->usuarioCom('gestora', 'volunteer_manager', $baja),
            $this->usuarioCom('programa', 'program_manager', $baja),
            $this->usuarioCom('aero', 'volunteer_cpf_reader', ScopeNode::programa('AERO')),
        ] as $leitor) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->cpf->ler($ana, $leitor, 'credenciamento'));
        }
        $this->assertSame(0, $this->quantas('pessoa_acesso_restrito', "pessoa_id = $ana"));

        $leitora = $this->usuarioCom('leitora', 'volunteer_cpf_reader', $baja);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->cpf->ler($ana, $leitora, ' '));
        $this->assertSame($cpf, $this->s->cpf->ler($ana, $leitora, 'credenciamento'));
        $this->assertEquals(
            [['tipo' => 'cpf', 'finalidade' => 'credenciamento', 'autor_id' => $this->user('leitora')]],
            $this->banco->linhas('SELECT tipo, finalidade, autor_id FROM pessoa_acesso_restrito WHERE pessoa_id = ?', [$ana])
        );
    }

    /**
     * Three mornings: the key is there; someone deployed without it; someone
     * deployed another one. Without the right key the vault says so, and does
     * NOT answer "nobody has this CPF": an import that believed that would
     * create everybody a second time. The rest of the system goes on.
     */
    public function testWithoutTheRightKeyItRefusesAndTheRestWorks(): void
    {
        $cpf = self::cpf('123123123');
        $ana = $this->pessoa('Ana Teste');
        $this->s->cpf->guardar($ana, $cpf, 'manual');

        foreach ([null, 'b'] as $chave) {
            self::usarChave($chave);
            $this->novaRequisicao();
            $this->assertFalse($this->s->cpf->disponivel());
            $this->recusa(Recusado::SEM_CHAVE, fn() => $this->s->cpf->buscar($cpf));
            $this->recusa(Recusado::SEM_CHAVE, fn() => $this->s->cpf->mascarado($ana));
            $this->assertSame('Ana Teste', $this->s->pessoas->nome($ana));
        }
        self::usarChave('a');
        $this->novaRequisicao();
        $this->assertSame([$ana], $this->s->cpf->buscar($cpf));
    }

    /** Someone with access to the database copies Ana's encrypted CPF over Bia's. It does not open as Bia's. */
    public function testACpfCopiedToAnotherRowDoesNotOpen(): void
    {
        [$ana, $bia] = [$this->pessoa('Ana Teste'), $this->pessoa('Bia Teste')];
        $this->s->cpf->guardar($ana, self::cpf('123123123'), 'manual');
        $this->s->cpf->guardar($bia, self::cpf('321321321'), 'manual');
        $this->banco->executar('UPDATE pessoa_documento b JOIN pessoa_documento a ON a.pessoa_id = ? SET b.cpf_cifrado = a.cpf_cifrado WHERE b.pessoa_id = ?', [$ana, $bia]);
        $this->recusa(Recusado::SEM_CHAVE, fn() => $this->s->cpf->mascarado($bia));
    }

    /** HR checked Ana's identity against her CPF. Then the CPF is corrected: the check was about the old number, so it no longer counts. */
    public function testChangingTheCpfUndoesTheIdentityCheck(): void
    {
        $ana = $this->pessoa('Ana Teste');
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->cpf->conferirIdentidade($ana, 'gov.br', $this->user('rh')));
        $this->s->cpf->guardar($ana, self::cpf('123123123'), 'manual');
        $this->assertFalse($this->s->cpf->identidadeConferida($ana));
        $this->s->cpf->conferirIdentidade($ana, 'gov.br', $this->user('rh'));
        $this->assertTrue($this->s->cpf->identidadeConferida($ana));
        $this->s->cpf->guardar($ana, self::cpf('321321321'), 'manual');
        $this->assertFalse($this->s->cpf->identidadeConferida($ana));
        // She writes the first number again. Only HR can say that it is hers: the check does not come back.
        $this->s->cpf->guardar($ana, self::cpf('123123123'), 'manual');
        $this->assertFalse($this->s->cpf->identidadeConferida($ana));
    }

    /**
     * HR checked the number with Ana: checking it with Bia is refused. And if
     * two people of HR did both at the same moment, the database itself keeps
     * one: its key refuses a second checked row with the same number.
     */
    public function testTheDatabaseKeepsACheckedNumberOnOnePerson(): void
    {
        [$ana, $bia] = [$this->pessoa('Ana Teste'), $this->pessoa('Bia Teste')];
        foreach ([$ana, $bia] as $pessoa) {
            $this->s->cpf->guardar($pessoa, self::cpf('123123123'), 'manual');
        }
        $this->banco->executar('UPDATE pessoa_documento SET conferido = 1 WHERE pessoa_id = ?', [$ana]);
        $this->recusa(Recusado::EM_USO, fn() => $this->s->cpf->conferirIdentidade($bia, 'gov.br', $this->user('rh')));
        $this->expectExceptionMessage('SQLSTATE 23000');
        $this->banco->executar('UPDATE pessoa_documento SET conferido = 1 WHERE pessoa_id = ?', [$bia]);
    }

    /**
     * Bia was registered twice, and the records were joined. Her CPF is on
     * the second record. Whichever one HR has open when it checks her
     * identity, the check counts for Bia, on both. When the CPF changes, it
     * no longer counts on either.
     */
    public function testTheIdentityCheckLooksAtEveryRecordOfThePerson(): void
    {
        foreach ([0, 1] as $aberto) {
            $ids = [$this->pessoa('Bia Teste'), $this->pessoa('Bia T.')];
            $this->s->cpf->guardar($ids[1], self::cpf('12312312' . $aberto), 'manual');
            $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', $ids);

            $this->s->cpf->conferirIdentidade($ids[$aberto], 'presencial', $this->user('rh'));

            $this->assertTrue($this->s->cpf->identidadeConferida($ids[0]));
            $this->assertTrue($this->s->cpf->identidadeConferida($ids[1]));
            $this->s->cpf->guardar($ids[0], self::cpf('32132132' . $aberto), 'manual');
            $this->assertFalse($this->s->cpf->identidadeConferida($ids[0]));
            $this->assertFalse($this->s->cpf->identidadeConferida($ids[1]));
        }
    }

    /** Checked while they were two records, and joined afterwards: the check is on the record that was merged, and still counts. */
    public function testAnIdentityCheckMadeBeforeTheMergeStillCounts(): void
    {
        [$certa, $repetida] = [$this->pessoa('Bia Teste'), $this->pessoa('Bia T.')];
        $this->s->cpf->guardar($repetida, self::cpf('123123123'), 'manual');
        $this->s->cpf->conferirIdentidade($repetida, 'gov.br', $this->user('rh'));
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$certa, $repetida]);
        $this->assertTrue($this->s->cpf->identidadeConferida($certa));
    }

    /**
     * The same CPF stored with two different keys leaves two different
     * fingerprints. If they were equal, the fingerprint would not depend on
     * the secret, and whoever stole the database could try all CPFs, one by
     * one, until each fingerprint matched.
     */
    public function testTheFingerprintDependsOnTheSecretKey(): void
    {
        if ($this->quantas('pessoa_documento') > 0) {
            $this->markTestSkipped('This database has real CPFs, so a second key cannot be tried on it.');
        }
        $marcas = [];
        foreach (['a', 'b'] as $chave) {
            self::usarChave($chave);
            $this->novaRequisicao();
            $ana = $this->pessoa('Ana Teste');
            $this->s->cpf->guardar($ana, self::cpf('123123123'), 'manual');
            $marcas[] = $this->banco->valor('SELECT cpf_indice FROM pessoa_documento WHERE pessoa_id = ?', [$ana]);
            $this->banco->executar('DELETE FROM pessoa WHERE pessoa_id = ?', [$ana]);
        }
        $this->assertNotSame($marcas[0], $marcas[1]);
    }

    /** Bia's CPF is on a record that was merged into another. Searching by it gives the surviving record, which has the CPF too. */
    public function testACpfOnAMergedRecordBelongsToTheSurvivingOne(): void
    {
        [$certa, $repetida] = [$this->pessoa('Bia Teste'), $this->pessoa('Bia Teste')];
        $this->s->cpf->guardar($repetida, self::cpf('321321321'), 'manual');
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$certa, $repetida]);
        $this->assertSame([$certa], $this->s->cpf->buscar(self::cpf('321321321')));
        $this->assertTrue($this->s->cpf->tem($certa));
        $this->assertNotNull($this->s->cpf->mascarado($certa));
        $this->assertSame(CofreCpf::IGUAL, $this->s->cpf->guardar($certa, self::cpf('321321321'), 'manual'));
    }

    /** "Is this the CPF of this person?" Three answers, and never whose it is. A duplicate record of Ana's counts as Ana. */
    public function testIsItTheSamePerson(): void
    {
        [$ana, $repetida, $bia, $caio] = [$this->pessoa('Ana Teste'), $this->pessoa('Ana T.'), $this->pessoa('Bia Teste'), $this->pessoa('Caio Teste')];
        $this->s->cpf->guardar($repetida, self::cpf('123123123'), 'manual');
        $this->s->cpf->guardar($bia, self::cpf('321321321'), 'manual');
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$ana, $repetida]);
        $perguntar = fn(int $pessoa, string $cpf) => $this->s->mesmaPessoa->conferir($pessoa, self::cpf($cpf));
        $this->assertSame(['mesma', 'outra', 'outra'], [$perguntar($ana, '123123123'), $perguntar($ana, '321321321'), $perguntar($ana, '456456456')]);
        $this->assertSame(['outra', 'nao_sei'], [$perguntar($caio, '123123123'), $perguntar($caio, '456456456')]);
        $this->recusa(Recusado::CPF_INVALIDO, fn() => $this->s->mesmaPessoa->conferir($ana, '123'));
    }
}
