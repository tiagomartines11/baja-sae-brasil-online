<?php
declare(strict_types=1);

namespace Baja\Tests\Pessoa\Db;

use Baja\Pessoa\Links;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Voluntario\Db\VoluntarioDbTestCase;
use Baja\Voluntario\Cli\Comando;
use Baja\Voluntario\Cli\ExcluirPessoaComando;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Formulario\Dono;
use Baja\Voluntario\Formulario\Formularios;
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
    /** Fills a row about this person in every table that can have one: testErasing... checks that none was forgotten. */
    private function comTudo(string $nome, string $noveDigitos): int
    {
        $s = $this->s;
        $id = $this->pessoa($nome);
        $s->pessoas->adicionarEmail($id, "p$noveDigitos@exemplo.invalid");
        $s->cpf->guardar($id, self::cpf($noveDigitos), 'manual');
        $atividade = $this->atividade('projeto');
        $fato = $s->historico->registrar($id, ['atividade_catalogo_id' => $atividade, 'certeza' => 'alocado', 'evento_id' => '96BR', 'ano' => 2099], null);
        $s->historico->corrigir($fato, ['ano' => 2098], 'motivo', null);
        $s->ficha->mudarSituacao($id, 'BAJA', 'observacao', '2099-01-01', 'Motivo inventado', null);
        $s->ficha->declararParticipacoes($id, 'BAJA', 3, '2099-01-01');
        $s->ficha->registrarFormacao($id, 'graduacao', 'Engenharia', 'Escola Inventada', 2090, true);
        $campanha = $s->rodadas->salvarCampanha('BAJA', 'zz-2099', 'Campanha', null, null, null);
        $rodada = $s->rodadas->salvarRodada($campanha, 'presencial', ['nome' => 'R', 'conclusao' => 'presenca', 'inicio' => '2099-03-10', 'fim' => '2099-03-12']);
        $naRodada = $s->rodadas->salvarAtividade($rodada, $atividade);
        [$candidatura] = $s->candidaturas->importar($id, $rodada, EstadoCandidatura::INSCRITO, null);
        $s->candidaturas->importarDias($candidatura, ['2099-03-10']);
        $s->candidaturas->importarPreferencias($candidatura, [$naRodada => 1]);
        $s->rodadas->definirLideres($naRodada, [...$s->rodadas->lideres($naRodada), $id]);
        $s->ficha->darCargo($id, $s->cadastros->salvar('cargo', 'BAJA', 'zz-juiz', ['nome' => 'Juiz']), '2099-01-01', 'motivo', null);
        $s->ficha->darCredencial($id, $s->cadastros->salvar('tipo_credencial', 'BAJA', 'zz-local', ['nome' => 'Local']), '2099-01-01', null, null);
        $comite = $s->cadastros->salvar('comite', 'BAJA', 'zz-nacional', ['nome' => 'Nacional', 'abrangencia' => 'nacional']);
        $s->ficha->darAssento($id, $comite, $s->cadastros->salvar('comite_funcao', null, 'zz-membro', ['nome' => 'Membro']), '2099-01-01', null, null);
        $s->ficha->registrarVinculo($id, $s->cadastros->salvar('tipo_vinculo', null, 'zz-ex', ['nome' => 'Ex-membro']), 'BAJA', ['equipe' => 'Equipe Inventada'], 'manual');
        if ($this->banco->valor("SELECT 1 FROM area_atuacao WHERE nome = 'ZZ Area'") === null) {
            $this->banco->inserir('area_atuacao', ['nome' => 'ZZ Area']);
        }
        $s->ficha->adicionarArea($id, 'ZZ Area');
        $s->acesso->registrarLeitura($id, 'cpf', 'teste', null);
        $relacao = $this->banco->inserir('pessoa_relacao_equipe', ['pessoa_id' => $id, 'programa_id' => 'BAJA', 'texto' => 'Fui da Equipe Inventada', 'criado_em' => '2099-03-01 10:00:00']);
        $avaliacao = $this->banco->inserir('pessoa_relacao_avaliacao', ['relacao_id' => $relacao, 'resultado' => 'restrito', 'motivo' => 'teste', 'criado_em' => '2099-03-01 10:00:00']);
        $this->banco->inserir('pessoa_relacao_restricao', ['avaliacao_id' => $avaliacao, 'equipe' => 'Equipe Inventada']);
        $this->inscricaoDe($id, $campanha, $rodada, $candidatura);
        $this->selecaoDe($id, $rodada, $naRodada, $candidatura);
        return $id;
    }

    /** The person's part in the tables of sign-up: account, link, e-mail, consent, one normal and one sensitive answer, an item and its reminder. */
    private function inscricaoDe(int $id, int $campanha, int $rodada, int $candidatura): void
    {
        $s = $this->s;
        $s->links->criar($id, (int) $s->pessoas->emailPrincipal($id)['email_id'], Links::CONTA, $campanha);
        $this->banco->inserir('pessoa_conta_mudanca', ['pessoa_id' => $id, 'acao' => 'conectada', 'meio' => 'rh', 'forum_user_id' => 900000, 'motivo' => 'teste', 'criado_em' => '2099-03-01 10:00:00']);
        $s->modelos->salvar('ZZEXEMPLO', 'conta_ligada', 'Assunto', 'Corpo', null);
        $s->fila->colocar("zz:$id", 'conta_ligada', 'ZZEXEMPLO', $id);
        $texto = $s->textos->salvar('BAJA', 'zz-texto', '1', ['titulo' => 'T', 'corpo' => 'T'], null);
        $cadastro = $this->banco->inserir('voluntario_cadastro', ['pessoa_id' => $id, 'programa_id' => 'BAJA', 'estado' => 'aprovado', 'origem' => 'importacao', 'criado_em' => '2099-03-01 10:00:00']);
        $this->banco->inserir('voluntario_cadastro_mudanca', ['cadastro_id' => $cadastro, 'para' => 'aprovado', 'origem' => 'importacao', 'motivo' => 'teste', 'criado_em' => '2099-03-01 10:00:00']);
        $this->banco->inserir('voluntario_sigilosa_guardada', ['pessoa_id' => $id, 'programa_id' => 'BAJA', 'pergunta_codigo' => 'b', 'texto_id' => $texto, 'valor_cifrado' => 'x', 'criado_em' => '2099-03-01 10:00:00']);
        $opcoes = [['codigo' => 'x', 'rotulo' => 'X']];
        $versao = $s->formularios->salvar('BAJA', 'zz-form', 'F', [['titulo' => 'S', 'perguntas' => [
            ['codigo' => 'a', 'tipo' => 'escolha', 'enunciado' => 'A?', 'opcoes' => $opcoes], ['codigo' => 'b', 'tipo' => 'texto_curto', 'enunciado' => 'B?', 'sensivel' => true, 'texto' => 'zz-texto'],
        ]]], null);
        $s->formularios->publicar($versao);
        $item = $s->itens->salvar($rodada, 'zz-item', ['nome' => 'I', 'tipo' => 'perguntas', 'formulario' => 'zz-form']);
        $inscricao = (int) $this->banco->valor('SELECT inscricao_id FROM voluntario_candidatura WHERE candidatura_id = ?', [$candidatura]);
        $s->envios->gravar(Dono::cadastro($cadastro), $versao, [], [], rascunho: false);
        $s->envios->gravar(Dono::item($inscricao, $item, $candidatura), $versao, Formularios::perguntas($s->formularios->montar($versao, $campanha)), ['a' => $opcoes[0], 'b' => 'segredo'], rascunho: false);
        $this->banco->inserir('voluntario_item_pessoa', ['item_id' => $item, 'candidatura_id' => $candidatura, 'estado' => 'feito', 'atualizado_em' => '2099-03-01 10:00:00']);
        $this->banco->inserir('voluntario_lembrete', ['item_id' => $item, 'candidatura_id' => $candidatura, 'prazo' => '2099-03-05', 'dias' => 1, 'criado_em' => '2099-03-01 10:00:00']);
    }

    /** The person's part in a selection: what was copied about them, a decision, a line of the demand, and a head judge's request. */
    private function selecaoDe(int $id, int $rodada, int $atividade, int $candidatura): void
    {
        $em = ['criado_em' => '2099-03-01 10:00:00'];
        $sha = str_repeat('0', 64);
        $regras = $this->banco->valor('SELECT versao_id FROM voluntario_regra_versao WHERE rodada_id = ?', [$rodada])
            ?? $this->banco->inserir('voluntario_regra_versao', ['rodada_id' => $rodada, 'numero' => 1, 'definicao' => '{}', 'atualizado_em' => '2099-03-01 10:00:00'] + $em);
        $selecao = $this->banco->inserir('voluntario_selecao', [
            'rodada_id' => $rodada, 'estado' => 'proposta', 'algoritmo' => 1, 'semente' => 'x', 'regra_versao_id' => $regras, 'configuracao' => '{}', 'configuracao_sha256' => $sha, 'entrada_sha256' => $sha, 'resultado_sha256' => $sha,
        ] + $em);
        $this->banco->inserir('voluntario_selecao_candidato', ['selecao_id' => $selecao, 'candidatura_id' => $candidatura, 'dados' => '{}', 'resultado' => 'selecionado', 'motivo' => 'teste']);
        $this->banco->inserir('voluntario_selecao_alteracao', ['selecao_id' => $selecao, 'candidatura_id' => $candidatura, 'decisao' => 'espera', 'motivo' => 'teste'] + $em);
        $demanda = $this->banco->inserir('voluntario_demanda', ['rodada_id' => $rodada, 'dia' => '2099-03-10', 'quantidade' => 1] + $em);
        $this->banco->inserir('voluntario_demanda_atividade', ['demanda_id' => $demanda, 'ordem' => 1, 'atividade_id' => $atividade]);
        $this->banco->inserir('voluntario_alocacao', ['candidatura_id' => $candidatura, 'demanda_id' => $demanda, 'origem' => 'selecao'] + $em);
        $this->banco->inserir('voluntario_pedido_chefe', ['rodada_id' => $rodada, 'pessoa_id' => $id, 'solicitante' => 'Chefe de teste', 'motivo' => 'teste'] + $em);
    }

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
        $this->assertSame([], array_diff(
            $this->banco->coluna("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'pessoa_id'"),
            array_keys($deBia)
        ), 'A table about people that comTudo() does not fill, so this test says nothing about it.');
        $soltas = ['voluntario_selecao_candidato', 'voluntario_selecao_alteracao', 'voluntario_alocacao', 'voluntario_candidatura', 'voluntario_candidatura_mudanca', 'voluntario_disponibilidade', 'voluntario_preferencia', 'voluntario_resposta', 'voluntario_resposta_item', 'voluntario_resposta_sigilosa', 'voluntario_item_pessoa', 'voluntario_lembrete', 'voluntario_cadastro_mudanca'];
        $antes = array_map(fn($t) => $this->quantas($t), $soltas);
        $formularios = $this->quantas('voluntario_envio');
        $this->s->pessoas->apontarDuplicata($ana, $bia, ['nome']);

        // Asked with the code of the REPEATED record: the whole person goes.
        $this->assertSame($codigos, $this->s->exclusao->excluir($codigos[1], 'LGPD-TESTE-1', null));

        $this->assertSame([], $this->rastros($ana, $repetida));
        $this->assertSame($deBia, $this->rastros($bia));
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

    /** Nothing connects people to logins yet. When a login has the same name as the person's forum username, the command says so. */
    public function testWarnsAboutALoginWithTheSameName(): void
    {
        $this->usuarioCom('admin', 'platform_admin', ScopeNode::platform());
        $this->user('ana');
        $ana = $this->s->pessoas->criar(['nome' => 'Ana Teste', 'usuario_forum' => 'zzrbac_ana'], 'manual');
        $this->assertTrue($this->s->exclusao->plano($this->codigo($ana))['login_de_mesmo_nome']);
        $this->assertFalse($this->s->exclusao->plano($this->codigo($this->pessoa('Bia Teste')))['login_de_mesmo_nome']);
    }
}
