<?php
declare(strict_types=1);

namespace Baja\Tests\Pessoa\Db;

use Baja\Model\User;
use Baja\Pessoa\ExportacaoPessoa;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Voluntario\Db\PessoaCompleta;
use Baja\Tests\Voluntario\Db\VoluntarioDbTestCase;
use Baja\Voluntario\Cli\Comando;
use Baja\Voluntario\Cli\ExportarPessoaComando;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * Giving a person a copy of their data (BAJAAPP-119).
 *
 * WHY IT MATTERS
 *
 * Brazilian law lets a person ask what we hold about them. The answer must be
 * complete: a table forgotten here is a wrong answer. It must also be only
 * about them. And the file is the most sensitive thing the system can make,
 * so few people can make it, and it is written down that they did.
 */
#[Group('voluntarios')]
final class ExportacaoPessoaTest extends VoluntarioDbTestCase
{
    use PessoaCompleta;

    private User $admin;
    private string $pasta;
    private string $saida = '';
    /** @var array<string, list<array<string, string>>> the last copy made */
    private array $copia = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->usuarioCom('admin', 'platform_admin', ScopeNode::platform());
        $this->pasta = sys_get_temp_dir() . '/exportar-' . bin2hex(random_bytes(6));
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

    /**
     * Ana has something in every table. Every part of the copy has something
     * in it, in words and not in codes, with her CPF and her sensitive answer
     * in full. Whoever made it asked for the notes of HR too.
     */
    public function testTheCopyHasEverything(): void
    {
        $ana = $this->comTudo('Ana Teste', '123123123');
        $this->semResultado($ana);
        $copia = $this->s->exportacao->montar($ana, $this->admin, 'LGPD-1', comAnotacoes: true);

        // Some parts are only there before the result is out, and others only after it.
        $this->banco->executar("UPDATE voluntario_rodada SET resultado_publicado_em = '2099-03-01 09:00:00'");
        $copia += $this->s->exportacao->montar($ana, $this->admin, 'LGPD-1', comAnotacoes: true);
        $secoes = array_keys((new \ReflectionClassConstant(ExportacaoPessoa::class, 'SECOES'))->getValue());
        $this->assertSame([], array_diff([...$secoes, 'CPF', 'Situação', 'Formulário 1: F, Campanha', 'Formulário 2: F, Campanha', 'Guardado para o próximo evento, a seu pedido'], array_keys($copia)), 'Parts that came out empty.');
        $this->assertSame('Ana Teste', $copia['Cadastro'][0]['Nome']);
        $this->assertSame('Solda inventada', $copia['Cadastro'][0]['Outras áreas']);
        $this->assertSame([['CPF' => self::cpf('123123123')]], $copia['CPF']);
        $this->assertSame('p123123123@exemplo.invalid', $copia['E-mails'][0]['E-mail']);
        $this->assertSame(['Situação' => 'Em observação', 'Motivo' => 'Motivo inventado'], array_intersect_key($copia['Situação'][0], ['Situação' => 0, 'Motivo' => 0]));
        $this->assertSame([['Pergunta' => 'A?', 'Resposta' => 'X'], ['Pergunta' => 'B?', 'Resposta' => 'segredo']], array_slice($copia['Formulário 2: F, Campanha'], 1));
        $this->assertSame(['Pergunta' => 'B?', 'Resposta' => 'guardado', 'Guardado em' => '01/03/2099 10:00'], $copia['Guardado para o próximo evento, a seu pedido'][0]);
        $this->assertSame(['Resposta' => 'Fui da Equipe Inventada', 'Resultado' => 'Restrito', 'Motivo' => 'teste', 'Avaliado em' => '01/03/2099 10:00', 'Fica fora de' => 'Equipe Inventada'], $copia['Vínculo com equipes: como avaliamos'][0]);
        $this->assertSame(0, ExportacaoPessoa::anotacoesDeFora($copia));
        // Her photo is inside the page itself, so she can open it anywhere.
        $this->assertSame([300, 300], array_slice(getimagesizefromstring(base64_decode(explode(',', $copia['Foto'][0]['Foto'])[1])), 0, 2));
        $this->assertStringContainsString('<img src="data:image/jpeg;base64,', ExportacaoPessoa::pagina($copia, ''));
        // HR took one photo away, and later chose the one she has now. She sent another in the place of the first.
        $this->assertSame([
            ['Quando' => '01/02/2099 10:00', 'O quê' => 'Retirou', 'Motivo' => 'A foto era de um carro', 'Substituída por outra em' => '01/03/2099 10:00'],
            ['Quando' => '01/03/2099 10:00', 'O quê' => 'Trocou por outra', 'Motivo' => 'O rosto estava longe'],
        ], $copia['Fotos que o RH retirou ou trocou']);
        // The wrong fact and its correction, both: nothing is hidden from her.
        $this->assertSame(['2099', '2098'], array_column($copia['Histórico de atividades'], 'Ano'));
        $this->assertSame(['De' => '10/03/2099 00:00', 'Até' => '11/03/2099 00:00'], array_intersect_key($copia['Disponibilidade'][0], ['De' => 0, 'Até' => 0]));
        $this->assertSame('Graduação', $copia['Formação'][0]['Nível']);
        // What she was told she would do, as she read it, and her two answers: on her page, and by telephone. It ended when HR refused her.
        $this->assertSame(['Envio número' => '1', 'Enviado em' => '01/03/2099 10:00', 'Dia' => '10/03/2099', 'De' => '10/03/2099 08:00', 'Até' => '10/03/2099 18:00', 'Atividades' => 'Projeto, Final', 'Deixou de valer em' => '01/03/2099 10:00'], array_slice($copia['Suas atividades no evento'][0], 2));
        $this->assertSame([
            ['Resposta' => 'Disse que não pode', 'Dias em que não pode' => '10/03/2099', 'Comentário' => 'Tenho consulta', 'Por' => 'Você'],
            ['Resposta' => 'Confirmou', 'Por' => 'Equipe de RH', 'O que a equipe anotou' => 'Nota do telefonema'],
        ], array_map(static fn(array $l) => array_slice($l, 4), $copia['Suas atividades: o que você respondeu']));
        $this->assertSame(['Ao dar uma atividade' => 'Nota da alocação', 'Ao tirar uma atividade' => 'Nota da saída'], array_slice($copia['Suas atividades: anotações da equipe'][0], 2));
        // The reads made for this copy are in it: the CPF, the reason, the sensitive answers.
        $leituras = array_column($copia['Quando lemos seu CPF ou seus dados sensíveis'], 'Para quê', 'O quê');
        ksort($leituras);
        $this->assertSame(array_fill_keys(['CPF', 'Motivo de uma situação', 'Respostas sensíveis'], 'Pedido LGPD-1: cópia dos dados'), $leituras);
    }

    /** HR decided something in a round whose result is not out. */
    private function semResultado(int $pessoaId): int
    {
        $candidatura = (int) $this->banco->valor('SELECT c.candidatura_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id = ?', [$pessoaId]);
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::RECUSADO, 'rh', 'Motivo da recusa', (int) $this->admin->getUserId());
        return $candidatura;
    }

    /**
     * HR refused Ana and wrote why, for itself. The result is not out yet.
     *
     *     what she must not learn from the copy      what it says instead
     *     ---------------------------------------------------------------------
     *     that she was refused                       the result is not out yet
     *     why, and any other note of HR              there is a note, not in this copy
     *
     * Once the result is out, the refusal is there, and still not the reason.
     * What HR wrote FOR her is always there. A note that was not copied was
     * not read either, so the log does not say that it was.
     */
    public function testWhatHrWroteForItselfIsNotHandedOverByAccident(): void
    {
        $ana = $this->comTudo('Ana Teste', '123123123');
        // Only a selection that nobody was told about: that alone is enough for the copy to say that a result is on its way.
        $this->assertSame('R', $this->s->exportacao->montar($ana, $this->admin, 'LGPD-1')['Resultados que ainda não saíram'][0]['Etapa']);
        $this->semResultado($ana);
        $this->banco->executar("UPDATE voluntario_cadastro_mudanca m JOIN voluntario_cadastro c USING (cadastro_id) SET m.motivo = 'Nota interna', m.mensagem = 'Falta o seu telefone' WHERE c.pessoa_id = ?", [$ana]);
        $texto = fn(): string => ExportacaoPessoa::pagina($this->copia = $this->s->exportacao->montar($ana, $this->admin, 'LGPD-1'), '01/03/2099 10:00');

        $antes = $texto();
        foreach (['Recusado', 'Selecionado', 'Motivo da recusa', 'Nota interna', 'Motivo inventado'] as $segredo) {
            $this->assertStringNotContainsString($segredo, $antes);
        }
        $this->assertStringContainsString('Falta o seu telefone', $antes);
        $this->assertSame('R', $this->copia['Resultados que ainda não saíram'][0]['Etapa']);
        $this->assertSame(ExportacaoPessoa::ANOTACAO, $this->copia['Situação'][0]['Motivo']);
        $this->assertGreaterThan(3, ExportacaoPessoa::anotacoesDeFora($this->copia));
        $this->assertStringContainsString('responda a quem lhe entregou', $antes);
        $this->assertSame(0, $this->quantas('pessoa_acesso_restrito', "pessoa_id = $ana AND tipo = 'motivo_situacao'"));

        $this->banco->executar("UPDATE voluntario_rodada SET resultado_publicado_em = '2099-03-01 09:00:00'");
        $depois = $texto();
        $this->assertStringContainsString('Recusado', $depois);
        $this->assertStringNotContainsString('Motivo da recusa', $depois);
        foreach (['Chefe de teste', 'Nota da alocação', 'Nota da saída', 'Nota do telefonema'] as $segredo) {
            $this->assertStringNotContainsString($segredo, $depois);
        }
        $this->assertSame(['Selecionado', ExportacaoPessoa::ANOTACAO], [$this->copia['Como a seleção decidiu'][0]['Resultado'], $this->copia['Como a seleção decidiu'][0]['Motivo']]);
        $this->assertArrayNotHasKey('Resultados que ainda não saíram', $this->copia);
    }

    /** Bia typed a CPF that is on another record. Nothing in the copy says so: somebody could be typing numbers to learn who is here. */
    public function testACpfOfAnotherRecordLooksLikeAnyOther(): void
    {
        $bia = $this->pessoa('Bia Teste');
        $this->banco->executar("UPDATE pessoa SET cpf_situacao = 'em_conflito', cpf_final = '909' WHERE pessoa_id = ?", [$bia]);
        $copia = $this->s->exportacao->montar($bia, $this->admin, 'LGPD-1');
        $this->assertSame('Informado', $copia['Cadastro'][0]['O que você disse do CPF']);
        $this->assertStringNotContainsStringIgnoringCase('conflito', ExportacaoPessoa::pagina($copia, ''));
    }

    /** The volunteer's words, not ours: "rodada", "campanha" and "candidatura" are how we organise the work. */
    public function testNoInternalWords(): void
    {
        $ana = $this->comTudo('Ana Teste', '123123123');
        $this->semResultado($ana);
        $titulos = [];
        foreach ($this->s->exportacao->montar($ana, $this->admin, 'LGPD-1') as $secao => $linhas) {
            $titulos = [...$titulos, preg_replace('/^Formulário.*/', '', $secao), ...array_merge(...array_map('array_keys', $linhas))];
        }
        $this->assertSame([], preg_grep('/rodada|campanha|candidatura|alocaç/iu', $titulos));
    }

    /**
     * Somebody adds a column or a table about people next year, and forgets the
     * copy. This test fails, and says which one. It must then go into
     * ExportacaoPessoa, or here with the reason why it does not.
     */
    public function testNoTableOrColumnAboutAPersonIsForgotten(): void
    {
        $foraDaCopia = [
            // Tables. Read by other classes, and checked by value in the test above.
            'pessoa_documento' => '*', 'voluntario_resposta' => '*', 'voluntario_resposta_item' => '*', 'voluntario_resposta_sigilosa' => '*', 'voluntario_cozinha_nome' => '*', 'voluntario_sigilosa_guardada' => '*',
            // It would tell the person about somebody else.
            'pessoa_duplicata' => '*',
            // The facts the selection read are copies of what is in the other parts, and motivo_codigo says shortly what motivo says in words.
            'voluntario_selecao_candidato' => 'dados lugares motivo_codigo',
            // HR's own drafts. What the person was told is in voluntario_alocacao_envio, also what they had already done on a day.
            'voluntario_alocacao' => 'origem criado_em encerrada_em trabalhou_de trabalhou_ate',
            // Only useful to the system: it says whether two versions are the same.
            'voluntario_alocacao_envio' => 'impressao',
            // Who asked is about somebody else.
            'voluntario_pedido_chefe' => 'solicitante',
            // Columns: only useful to the system, or a sign of how the row got here.
            'pessoa' => 'identidade_indice importacao_id chave_importacao cpf_final', // The last: it is only there when the CPF is on somebody else's record.
            'pessoa_link' => 'token_hash',
            'pessoa_email_pendente' => 'token_hash',
            'voluntario_historico' => 'chave_importacao importacao_id',
            'voluntario_email' => 'chave prioridade',
            'voluntario_registro' => 'comando',
            // The state today is where the last change went to.
            'voluntario_candidatura' => 'estado criado_em',
            // The code of the name the person reads next to it, for the system to count by.
            'pessoa_formacao' => 'curso_codigo escola_codigo',
            // Where the picture is. The picture itself is in the copy.
            'pessoa_foto' => 'armazem codigo bytes',
            // Only whether HR still has to read the answer. The answer and HR's decision are in the copy.
            'pessoa_relacao_equipe' => 'precisa_avaliar',
            // Read by FichaPessoa, which writes down that it was read. In the test above.
            'pessoa_situacao' => 'motivo',
        ];
        // About whoever did it, and not about the person.
        $deQuemFez = ['autor_id', 'identidade_conferida_por', 'encerrada_por'];

        $fonte = file_get_contents((new \ReflectionClass(ExportacaoPessoa::class))->getFileName());
        preg_match_all("/'(SELECT (?:[^'\\\\]|\\\\.)*)'/s", $fonte, $consultas);
        $esquecidas = [];
        foreach ($this->tabelasSobrePessoas() as $tabela) {
            if (($foraDaCopia[$tabela] ?? '') === '*') {
                continue;
            }
            $daTabela = implode(' ', preg_grep("/(FROM|JOIN) $tabela\\b/", $consultas[1]));
            $colunas = $this->banco->linhas('SELECT COLUMN_NAME AS c, COLUMN_KEY AS k FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$tabela]);
            foreach (array_column($colunas, 'c') as $c) {
                // An id only joins two tables. What it points at has a table of its own.
                $soLiga = str_ends_with($c, '_id') && !in_array($c, ['forum_user_id', 'evento_id'], true);
                if (!$soLiga && !in_array($c, $deQuemFez, true) && !in_array($c, explode(' ', $foraDaCopia[$tabela] ?? ''), true)
                    && ($daTabela === '' || (preg_match("/\\b$c\\b/", $daTabela) !== 1 && !str_contains($daTabela, 'e.*')))) {
                    $esquecidas[] = "$tabela.$c";
                }
            }
        }
        $this->assertSame([], $esquecidas);
    }

    /** @return string[] every table that hangs from pessoa, directly or through another one */
    private function tabelasSobrePessoas(): array
    {
        $tabelas = ['pessoa'];
        for ($i = 0; $i < count($tabelas); $i++) {
            foreach ($this->banco->coluna(
                "SELECT DISTINCT r.TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS r WHERE r.CONSTRAINT_SCHEMA = DATABASE() AND r.REFERENCED_TABLE_NAME = ? AND r.DELETE_RULE = 'CASCADE'",
                [$tabelas[$i]]
            ) as $t) {
                in_array($t, $tabelas, true) || $tabelas[] = $t;
            }
        }
        $this->assertContains('voluntario_resposta_item', $tabelas);
        return $tabelas;
    }

    /**
     * Ana has two records that were joined: the copy has both. Bia is somebody
     * else whose record looks like Ana's: the copy does not say so. Nor does
     * it say who in the staff wrote about Ana.
     */
    public function testOnlyAboutThemAndAboutAllOfThem(): void
    {
        [$ana, $repetida, $bia] = [$this->comTudo('Ana Teste', '123123123'), $this->pessoa('Ana T.'), $this->comTudo('Bia Teste', '231231231')];
        $this->s->pessoas->adicionarEmail($repetida, 'outro@exemplo.invalid');
        $this->s->pessoas->apontarDuplicata($ana, $bia, ['nome']);
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$ana, $repetida]);
        $this->banco->executar('UPDATE pessoa_situacao SET autor_id = ? WHERE pessoa_id = ?', [$this->admin->getUserId(), $ana]);

        // Asked by the record that went: it is the same person.
        $copia = $this->s->exportacao->montar($repetida, $this->admin, 'LGPD-1');
        $this->assertSame(['Ana Teste', 'Ana T.'], array_column($copia['Cadastro'], 'Nome'));
        $texto = ExportacaoPessoa::pagina($copia, '01/03/2099 10:00');
        $this->assertStringContainsString('outro@exemplo.invalid', $texto);
        foreach (['Bia', 'p231231231', self::cpf('231231231'), 'zzrbac_admin'] as $deOutro) {
            $this->assertStringNotContainsString($deOutro, $texto);
        }
    }

    /**
     * The copy has it all, so it needs all three permissions, in every
     * program. Managing the volunteers is not enough, nor is one of the two
     * readers' roles, nor all three in a single program. These roles are given
     * on programs, so "every program" is one grant on each top-level one.
     */
    public function testWhoMayMakeTheCopy(): void
    {
        $ana = $this->comTudo('Ana Teste', '123123123');
        $todas = ['volunteer_manager', 'volunteer_cpf_reader', 'volunteer_sensitive_reader'];
        $todos = array_map(ScopeNode::programa(...), $this->banco->coluna('SELECT programa_id FROM programa WHERE parent_id IS NULL'));
        $casos = [
            'sem_cpf' => [['volunteer_manager', 'volunteer_sensitive_reader'], $todos, false],
            'sem_sensivel' => [['volunteer_manager', 'volunteer_cpf_reader'], $todos, false],
            'sem_gestao' => [['volunteer_cpf_reader', 'volunteer_sensitive_reader'], $todos, false],
            'um_programa' => [$todas, [ScopeNode::programa('BAJA')], false],
            'tudo' => [$todas, $todos, true],
        ];
        foreach ($casos as $nome => [$papeis, $onde, $pode]) {
            foreach ($papeis as $papel) {
                foreach ($onde as $programa) {
                    $usuario = $this->usuarioCom($nome, $papel, $programa);
                }
            }
            $antes = $this->quantas('pessoa_acesso_restrito');
            if ($pode) {
                $this->assertArrayHasKey('CPF', $this->s->exportacao->montar($ana, $usuario, 'LGPD-1'));
            } else {
                $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->exportacao->montar($ana, $usuario, 'LGPD-1'));
                $this->assertSame($antes, $this->quantas('pessoa_acesso_restrito'), $nome);
            }
        }
    }

    /** A name with HTML in it is shown as it was typed, and so are the areas she wrote: the page runs nothing. */
    public function testThePageRunsNothing(): void
    {
        $ana = $this->pessoa('Ana <script>alert(1)</script>');
        $this->s->pessoas->definir($ana, ['outras_areas' => '<script>alert(2)</script>Solda']);
        $pagina = ExportacaoPessoa::pagina($this->s->exportacao->montar($ana, $this->admin, 'LGPD-1'), '01/03/2099 10:00');
        $this->assertStringNotContainsString('<script', $pagina);
        $this->assertStringContainsString('Ana &lt;script&gt;', $pagina);
        $this->assertStringContainsString('&lt;/script&gt;Solda', $pagina);
    }

    // ------------------------------------------------------------------

    private function rodar(string $digitado, string ...$opcoes): int
    {
        $this->saida = '';
        $comando = new ExportarPessoaComando($this->s, function (string $t): void { $this->saida .= $t; }, static fn() => "$digitado\n", dirname(__DIR__, 3));
        return $comando->rodar($opcoes);
    }

    /**
     * The command, as João runs it. It asks who, writes a file that only he
     * can read, and shows nothing personal on the screen. It never writes over
     * a file, nor inside the project, whose repository is public.
     */
    public function testTheCommand(): void
    {
        $this->comTudo('Ana Teste Exemplo', '123123123');
        $arquivo = $this->pasta . '/copia.html';
        $opcoes = ['--pedido=LGPD-1', '--autor=zzrbac_admin'];

        $this->assertSame(Comando::OK, $this->rodar(self::cpf('123123123'), "--arquivo=$arquivo", ...$opcoes), $this->saida);
        $this->assertSame('600', decoct(fileperms($arquivo) & 0777));
        $this->assertStringContainsString(self::cpf('123123123'), file_get_contents($arquivo));
        $this->assertStringContainsString('A. T. E.', $this->saida);
        $this->assertMatchesRegularExpression('/Ficaram de fora \d+ anotação/', $this->saida);
        $this->assertStringNotContainsString('Motivo inventado', file_get_contents($arquivo));
        $this->assertSame(Comando::OK, $this->rodar(self::cpf('123123123'), "--arquivo=$this->pasta/inteira.html", '--com-anotacoes', ...$opcoes));
        $this->assertStringContainsString('Motivo inventado', file_get_contents($this->pasta . '/inteira.html'));
        $this->assertStringNotContainsString('Ficaram de fora', $this->saida);
        foreach (['Exemplo', 'exemplo.invalid', self::cpf('123123123'), 'segredo'] as $pessoal) {
            $this->assertStringNotContainsString($pessoal, $this->saida);
        }

        $lidos = $this->quantas('pessoa_acesso_restrito');
        $this->assertSame(Comando::FALHOU, $this->rodar(self::cpf('123123123'), "--arquivo=$arquivo", ...$opcoes), 'It already exists.');
        $this->assertSame(Comando::FALHOU, $this->rodar(self::cpf('123123123'), '--arquivo=' . dirname(__DIR__) . '/copia.html', ...$opcoes));
        $this->assertFileDoesNotExist(dirname(__DIR__) . '/copia.html');
        $this->assertSame($lidos, $this->quantas('pessoa_acesso_restrito'), 'Nowhere to write it, so nothing was read.');
    }

    /** Somebody who may not make a copy types an e-mail, to find out who is on file. The answer is the same whether or not it is known. */
    public function testWhoMayNotMakeACopyLearnsNothing(): void
    {
        $this->comTudo('Ana Teste', '123123123');
        $this->usuarioCom('gerente', 'volunteer_manager', ScopeNode::programa('BAJA'));
        $respostas = [];
        foreach (['p123123123@exemplo.invalid', 'ninguem@exemplo.invalid'] as $digitado) {
            $this->assertSame(Comando::FALHOU, $this->rodar($digitado, "--arquivo=$this->pasta/copia.html", '--pedido=LGPD-1', '--autor=zzrbac_gerente'));
            $respostas[] = $this->saida;
        }
        $this->assertSame($respostas[0], $respostas[1]);
        $this->assertStringContainsString('falta a permissão', $respostas[0]);
        $this->assertSame([], glob($this->pasta . '/*'));
    }

    /**
     * The server has the wrong encryption key, so the CPF cannot be read. A
     * copy without it would look complete and not be. There is no copy, and no
     * half-written file.
     */
    public function testNoCopyRatherThanAnIncompleteOne(): void
    {
        $this->comTudo('Ana Teste', '123123123');
        self::usarChave('b');
        $this->novaRequisicao();
        $arquivo = $this->pasta . '/copia.html';
        $this->assertSame(Comando::FALHOU, $this->rodar('p123123123@exemplo.invalid', "--arquivo=$arquivo", '--pedido=LGPD-1', '--autor=zzrbac_admin'));
        $this->assertStringContainsString('STORAGE_ENCRYPTION_KEY', $this->saida);
        $this->assertFileDoesNotExist($arquivo);
    }
}
