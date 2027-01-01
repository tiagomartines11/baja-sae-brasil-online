<?php
declare(strict_types=1);

namespace Baja\Tests\Pessoa\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Voluntario\Db\PessoaCompleta;
use Baja\Tests\Voluntario\Db\VoluntarioDbTestCase;
use Baja\Voluntario\Cli\Comando;
use Baja\Voluntario\Cli\ExcluirPessoaComando;
use PHPUnit\Framework\Attributes\Group;

/**
 * Erasing a person (BAJAAPP-119).
 *
 * WHY IT MATTERS
 *
 * Brazilian law lets a person ask for their data to be deleted. "Deleted"
 * must mean everywhere: every table, every duplicate record of theirs, and
 * also after somebody restores an old backup in which they still exist.
 */
#[Group('voluntarios')]
final class ExclusaoPessoaTest extends VoluntarioDbTestCase
{
    use PessoaCompleta;

    /** @return array<string, int> every table with a pessoa_id => rows about these people */
    private function rastros(int ...$ids): array
    {
        $rastros = [];
        foreach ($this->banco->coluna("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'pessoa_id'") as $tabela) {
            $rastros[$tabela] = $this->quantas($tabela, 'pessoa_id IN (' . implode(',', $ids) . ')');
        }
        return array_filter($rastros);
    }

    private function codigo(int $id): string
    {
        return (string) $this->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$id]);
    }

    /**
     * Ana has two records that were joined, and Bia is somebody else. Erasing
     * Ana leaves nothing of either of her records in ANY table, and touches
     * nothing of Bia's. Two codes are left to be written in the erasure log,
     * one for each record.
     */
    public function testErasingLeavesNothingOfThePersonAndNothingElseIsTouched(): void
    {
        [$ana, $repetida, $bia] = [$this->comTudo('Ana Teste', '123123123'), $this->comTudo('Ana T.', '321321321'), $this->comTudo('Bia Teste', '231231231')];
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$ana, $repetida]);
        $codigos = [$this->codigo($ana), $this->codigo($repetida)];
        $deBia = $this->rastros($bia);
        $arquivos = fn(): int => count(glob("$this->pastaDeFotos/fotos/*/*"));
        $this->assertSame(6, $arquivos(), 'Each has a photo, in two sizes.');
        $this->assertSame([], array_diff(
            $this->banco->coluna("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'pessoa_id'"),
            array_keys($deBia)
        ), 'A table about people that comTudo() does not fill, so this test says nothing about it.');
        $soltas = ['voluntario_selecao_candidato', 'voluntario_selecao_alteracao', 'voluntario_alocacao', 'voluntario_candidatura', 'voluntario_candidatura_mudanca', 'voluntario_disponibilidade', 'voluntario_preferencia', 'voluntario_resposta', 'voluntario_resposta_item', 'voluntario_resposta_sigilosa', 'voluntario_item_pessoa', 'voluntario_lembrete', 'voluntario_cadastro_mudanca', 'voluntario_alocacao_envio', 'voluntario_papel_dado'];
        $antes = array_map(fn($t) => $this->quantas($t), $soltas);
        $formularios = $this->quantas('voluntario_envio');
        $this->s->pessoas->apontarDuplicata($ana, $bia, ['nome']);

        // Asked with the code of the REPEATED record: the whole person goes.
        $this->assertSame($codigos, $this->s->exclusao->excluir($codigos[1], 'LGPD-TESTE-1', null));

        $this->assertSame([], $this->rastros($ana, $repetida));
        $this->assertSame(1, $this->quantas('pessoa', "outras_areas = 'Solda inventada'"), 'What Ana wrote is gone; Bia wrote the same.');
        $this->assertSame($deBia, $this->rastros($bia));
        $this->assertSame([2, false], [$arquivos(), $this->s->fotos->ler($bia)['codigo'] === null], 'Only the photo of Bia is left, as files too.');
        $this->assertSame(0, $this->quantas('pessoa_duplicata', "pessoa_a_id = $ana"));
        // These have no pessoa_id: they hang from the sign-up. Two of the three people are gone, so one row of three is left.
        foreach ($soltas as $i => $tabela) {
            $this->assertSame($antes[$i] - 2, $this->quantas($tabela), $tabela);
        }
        $this->assertSame($formularios - 4, $this->quantas('voluntario_envio'), 'each had filled in two: the registration and an item');
        $pendentes = fn() => array_values(array_intersect(array_column($this->s->exclusao->pendentes(), 'pessoa_codigo'), $codigos));
        $this->assertSame($codigos, $pendentes());
        $this->s->exclusao->marcarRegistrada($codigos[0]);
        $this->assertSame([$codigos[1]], $pendentes());
    }

    /**
     * Yesterday's backup is restored, and Ana is back, with all her data. The
     * erasure log runs exactly this statement for each of its lines. One
     * DELETE, and she is gone from every table again. (Here "restoring" is
     * creating her again: what is proved is that the log's single statement
     * is enough.)
     */
    public function testTheErasureLogsSingleStatementIsEnoughAfterARestore(): void
    {
        $ana = $this->comTudo('Ana Teste', '123123123');
        $this->con->exec("DELETE FROM `pessoa` WHERE `codigo` = '" . $this->codigo($ana) . "'");
        $this->assertSame([], $this->rastros($ana));
    }

    /**
     * Ana is a judge with a login. Erasing her record would leave a working
     * login that no longer says whose it is, so it is refused until her roles
     * are taken away, or whoever erases says they stay. The login itself is
     * not deleted here.
     */
    public function testSomeoneWithRolesIsNotErasedByAccident(): void
    {
        $ana = $this->pessoa('Ana Teste');
        $this->giveDirectly($this->user('ana'), 'judge', ScopeNode::prova('96BR', 'ZZA'));
        $this->banco->executar('UPDATE pessoa SET user_id = ? WHERE pessoa_id = ?', [$this->user('ana'), $ana]);
        $codigo = $this->codigo($ana);

        $this->recusa(Recusado::TEM_PAPEIS, fn() => $this->s->exclusao->excluir($codigo, 'LGPD-1', null));
        $this->assertSame(1, $this->quantas('pessoa', "pessoa_id = $ana"));
        $this->s->exclusao->excluir($codigo, 'LGPD-1', null, manterPapeis: true);
        $this->assertSame(0, $this->quantas('pessoa', "pessoa_id = $ana"));
        $this->assertSame(1, $this->quantas('user', 'user_id = ' . $this->user('ana')));
    }

    /**
     * The command, as João runs it. Without --gravar nothing is deleted. With
     * it, it prints the exact lines for the erasure log. Nothing it prints
     * has the name, the e-mail or the CPF. Someone who manages only BAJA may
     * not erase a person every program shares.
     */
    public function testTheCommand(): void
    {
        $ana = $this->comTudo('Ana Teste Exemplo', '123123123');
        $codigo = $this->codigo($ana);
        $this->usuarioCom('admin', 'platform_admin', ScopeNode::platform());
        $this->usuarioCom('baja', 'program_manager', ScopeNode::programa('BAJA'));
        $saida = '';
        $rodar = function (string ...$opcoes) use (&$saida): int {
            $saida = '';
            $comando = new ExcluirPessoaComando($this->s, function (string $t) use (&$saida): void { $saida .= $t; }, fn() => self::cpf('123123123') . "\n");
            return $comando->rodar($opcoes);
        };

        $this->assertSame(Comando::FALHOU, $rodar('--pedido=LGPD-1', '--autor=zzrbac_baja', '--gravar'));
        $this->assertSame(Comando::OK, $rodar('--pedido=LGPD-1', '--autor=zzrbac_admin'));
        $this->assertStringContainsString('SIMULAÇÃO', $saida);
        $this->assertSame(1, $this->quantas('pessoa', "pessoa_id = $ana"));

        $this->assertSame(Comando::OK, $rodar('--pedido=LGPD-1', '--autor=zzrbac_admin', '--gravar'));
        $this->assertStringContainsString("--request LGPD-1 --database baja_resultados --table pessoa --column codigo --value $codigo", $saida);
        foreach (['Exemplo', 'exemplo.invalid', self::cpf('123123123')] as $pessoal) {
            $this->assertStringNotContainsString($pessoal, $saida);
        }
        $this->assertSame([], $this->rastros($ana));
        $this->assertSame(Comando::FALHOU, $rodar('--pendentes'), 'Something is still waiting for the erasure log.');
        $this->assertStringContainsString($codigo, $saida);
        $this->assertSame(Comando::OK, $rodar("--registrada=$codigo"));
        $rodar('--pendentes');
        $this->assertStringNotContainsString($codigo, $saida);
    }

    /**
     * Ana's e-mail has digits in it, and "00000000191" happens to be a valid
     * CPF: somebody else's. Typing the e-mail must find Ana, never the other
     * person, who would be erased in her place.
     */
    public function testAnEmailWithDigitsIsNotTakenForACpf(): void
    {
        $ana = $this->pessoa('Ana Teste');
        $this->s->pessoas->adicionarEmail($ana, 'ana191@exemplo.invalid');
        $outra = $this->pessoa('Bia Teste');
        $this->s->cpf->guardar($outra, self::cpf('000000001'), 'manual');
        $this->usuarioCom('admin', 'platform_admin', ScopeNode::platform());
        $saida = '';
        $comando = new ExcluirPessoaComando($this->s, function (string $t) use (&$saida): void { $saida .= $t; }, fn() => "ana191@exemplo.invalid\n");
        $this->assertSame(Comando::OK, $comando->rodar(['--pedido=LGPD-1', '--autor=zzrbac_admin']));
        $this->assertStringContainsString($this->codigo($ana), $saida);
        $this->assertStringNotContainsString($this->codigo($outra), $saida);
    }

    /** Ana connected her account, and only later became a user here. The account's number says that the login is hers, whatever its name. */
    public function testTheLoginOfTheConnectedAccountCounts(): void
    {
        $this->usuarioCom('outro_nome', 'platform_admin', ScopeNode::platform());
        $ana = $this->pessoa('Ana Teste');
        $this->assertFalse($this->s->exclusao->plano($this->codigo($ana))['tem_login']);
        $this->banco->executar('UPDATE pessoa SET forum_user_id = (SELECT forum_user_id FROM user WHERE username = ?) WHERE pessoa_id = ?', ['zzrbac_outro_nome', $ana]);
        $plano = $this->s->exclusao->plano($this->codigo($ana));
        $this->assertSame([true, 1], [$plano['tem_login'], $plano['papeis']]);
        $this->recusa(Recusado::TEM_PAPEIS, fn() => $this->s->exclusao->excluir($this->codigo($ana), 'LGPD-1', null));
    }

    /** Somebody who never connected an account has only the name they wrote. When a login has that name, the command says so. */
    public function testWarnsAboutALoginWithTheSameName(): void
    {
        $this->usuarioCom('admin', 'platform_admin', ScopeNode::platform());
        $this->user('ana');
        $ana = $this->s->pessoas->criar(['nome' => 'Ana Teste', 'usuario_forum' => 'zzrbac_ana'], 'manual');
        $this->assertTrue($this->s->exclusao->plano($this->codigo($ana))['login_de_mesmo_nome']);
        $this->assertFalse($this->s->exclusao->plano($this->codigo($this->pessoa('Bia Teste')))['login_de_mesmo_nome']);
    }
}
