<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\AcessoPessoa;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Unit\Arquivo\FotoTeste;
use Baja\Tests\Voluntario\Db\Support\Regional;
use PHPUnit\Framework\Attributes\Group;

/**
 * Whom HR of a regional reaches.
 *
 * There is one registration for each person, kept by the national program
 * (ZZEXEMPLO here). HR of the regional (ZZSUB) works with the people who have
 * something to do with the regional: they sent a sign-up to one of its events,
 * or worked at one. AcessoPessoa is the one place that answers this, so here
 * we make one person for each case and ask about each of them.
 */
#[Group('voluntarios')]
final class AcessoRegionalTest extends InscricaoDbTestCase
{
    use Regional;

    private User $rh;
    private User $rhDoRegional;

    protected function setUp(): void
    {
        parent::setUp();
        $this->criarRegional();
        $this->rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->rhDoRegional = $this->usuarioCom('rh-regional', 'volunteer_hr', ScopeNode::programa('ZZSUB'));
    }

    /** Does the regional reach them? Asked in both ways there are, which have to agree: about one person, and as a query for a list. */
    private function alcanca(int $pessoaId): bool
    {
        $um = $this->s->acesso->pode($this->rhDoRegional, Permission::VOLUNTARIO_READ, $pessoaId);
        $this->assertSame($um, $this->s->acesso->pode($this->rhDoRegional, Permission::VOLUNTARIO_READ, $pessoaId, ['ZZSUB']), 'the same, through the ties to the regional only');
        [$sql, $valores] = AcessoPessoa::ligadas(['ZZSUB']);
        $this->assertSame($um, in_array($pessoaId, array_map(intval(...), $this->banco->coluna($sql, $valores)), true), 'the list says the same as the check about one person');
        return $um;
    }

    /** Each person sent their registration, so the national HR reaches all of them. */
    public function testTheTiesThatCount(): void
    {
        $inscrita = $this->pronta('Ana Teste');
        $this->noRegional($inscrita);
        $trabalhou = $this->pronta('Bia Teste');
        $this->trabalhou($trabalhou, '96ZS');
        $soNacional = $this->pronta('Caio Teste');
        $this->trabalhou($soNacional, '96ZX');

        $this->assertSame([true, true, false], array_map($this->alcanca(...), [$inscrita, $trabalhou, $soNacional]));
        foreach ([$inscrita, $trabalhou, $soNacional] as $pessoa) {
            $this->assertTrue($this->s->acesso->pode($this->rh, Permission::VOLUNTARIO_READ, $pessoa));
        }
    }

    /** Three that look like a tie and are not: a sign-up never sent, one that was withdrawn, and a line of the history that was annulled. */
    public function testTheTiesThatDoNotCount(): void
    {
        $rascunho = $this->pronta('Ana Teste');
        $this->noRegional($rascunho, 'rascunho');
        $retirada = $this->pronta('Bia Teste');
        $this->noRegional($retirada, 'cancelada');
        $anulada = $this->pronta('Caio Teste');
        $linha = $this->trabalhou($anulada, '96ZS');
        $this->assertTrue($this->alcanca($anulada), 'while the line stands');
        $this->s->historicoRh->anular($linha, 'Era outra pessoa.', $this->rh);

        $this->assertSame([false, false, false], array_map($this->alcanca(...), [$rascunho, $retirada, $anulada]));
    }

    /** A line that was corrected to another event is a tie to the new event, and no longer to the old one. */
    public function testACorrectedLineCountsWhereItIsNow(): void
    {
        $ana = $this->pronta('Ana Teste');
        $linha = $this->trabalhou($ana, '96ZS');
        $this->con->exec("UPDATE evento SET ano = 2098 WHERE evento_id = '96ZX'");
        $this->s->historicoRh->corrigir($linha, ['evento' => '96ZX'], 'Foi no nacional.', $this->rh);
        $this->assertFalse($this->alcanca($ana));
    }

    /** Ana has two records, joined, and the tie is on the one that was joined to the other: she is one person, and is reached. */
    public function testATieOnAJoinedRecord(): void
    {
        $ana = $this->pronta('Ana Teste');
        $outra = $this->pessoa('Ana Teste');
        $this->noRegional($outra);
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$ana, $outra]);
        $this->assertTrue($this->s->acesso->pode($this->rhDoRegional, Permission::VOLUNTARIO_READ, $ana));
        $lista = $this->s->analiseCadastros->listar('ZZSUB', ['estado' => 'em_analise'], $this->rhDoRegional);
        $this->assertSame([$ana], array_column($lista->itens, 'pessoa_id'));
    }

    /**
     * The services ask the same: the whole CPF, for who may read CPFs, and
     * the photo. The refusal is the same whether or not the person exists.
     */
    public function testTheServicesAskTheSame(): void
    {
        $leitor = $this->usuarioCom('leitor-cpf', 'volunteer_cpf_reader', ScopeNode::programa('ZZSUB'));
        [$dela, $deFora] = [$this->pronta('Ana Teste', ['identificacao' => ['cpf' => self::cpf('123123123')]]), $this->pronta('Bia Teste', ['identificacao' => ['cpf' => self::cpf('321321321')]])];
        $this->noRegional($dela);
        $this->assertSame(self::cpf('123123123'), preg_replace('/\D/', '', (string) $this->s->cpf->ler($dela, $leitor, 'Teste')));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->cpf->ler($deFora, $leitor, 'Teste'));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->fotos->remover($deFora, 'Teste', $this->rhDoRegional));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->fotos->trocar($deFora, FotoTeste::lisa(300, 300), 'Teste', null, $this->rhDoRegional, 'ZZSUB'));
        $this->assertSame(0, $this->quantas('pessoa_foto'));
        $this->assertSame(1, $this->quantas('pessoa_acesso_restrito', "tipo = 'cpf'"), 'only what was read is written down as read');
    }

    /**
     * Whom each program keeps the registrations of. The regional is one of the
     * family of ZZEXEMPLO; when it starts to keep its own, it no longer is.
     */
    public function testTheProgramsOfOneRegistration(): void
    {
        $this->assertSame(['ZZEXEMPLO', 'ZZSUB'], $this->s->programas->familia('ZZEXEMPLO'));
        $this->con->exec("INSERT INTO voluntario_programa (programa_id, privacidade_texto_id, atualizado_em) SELECT 'ZZSUB', privacidade_texto_id, '2099-01-01 00:00:00' FROM voluntario_programa WHERE programa_id = 'ZZEXEMPLO'");
        $this->assertSame(['ZZEXEMPLO'], $this->s->programas->familia('ZZEXEMPLO'));
    }
}
