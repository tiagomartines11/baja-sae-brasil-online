<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\ContaForum;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\CadastroBase;
use Baja\Voluntario\Cli\CadastroBaseComando;
use Baja\Voluntario\Cli\Comando;
use Baja\Voluntario\Cli\ImportarComando;
use Baja\Voluntario\Historico;
use PHPUnit\Framework\Attributes\Group;

/**
 * Importing spreadsheets of volunteers (BAJAAPP-119), as João does on the
 * server: with the two commands and three files.
 *
 * It uses the example files of scripts/voluntarios-exemplos, so the examples
 * the documentation points at are known to work. The spreadsheet is written
 * here, and everyone in it is invented:
 *
 *     row 1, 2   the two header rows
 *     row 3      Ana Clara Exemplo    judge, two years of allocation, delivered a report; one of her areas is not in our list
 *     row 4      José Antônio Teste   applied, not selected; wrote his CPF with dots
 *     row 5      (empty)
 *     row 6      a journalist: out of scope
 *     row 7      Zé Só Nome           neither CPF, e-mail nor username
 *
 * WHY IT MATTERS
 *
 * This runs once, on the real database, with the data of hundreds of people.
 * History cannot be edited afterwards, and mixing up two people is hard to
 * undo. So: the simulation must tell the truth, doubts must wait for a
 * person, and a second run must change nothing.
 */
#[Group('voluntarios')]
final class ImportacaoTest extends VoluntarioDbTestCase
{
    private const EXEMPLOS = __DIR__ . '/../../../scripts/voluntarios-exemplos/';

    private const CABECALHO = [
        ['Nome completo', 'Apelido', 'CPF', 'E-mail', 'Usuário do fórum', 'Sócio SAE', 'Tipo', 'Cargo 2026', 'Curso', 'Escola', 'Ano de formatura', 'Áreas', 'Equipe', 'Particips',
            'Alocação 2026', '', 'Alocação 2024', '', 'Relatório 1', 'Seleção', 'Disponibilidade', '', 'Preferência', ''],
        ['', '', '', '', '', '', '', '', '', '', '', '', '', '', '5ª', 'Sáb', '5ª', 'Sáb', '', '', '5ª', 'Sáb', 'SEG', 'PROJ'],
    ];
    private const VAZIA = ['nome' => '', 'apelido' => '', 'cpf' => '', 'email' => '', 'forum' => '', 'sae' => '', 'tipo' => '', 'cargo' => '', 'curso' => '', 'escola' => '', 'ano' => '',
        'areas' => '', 'equipe' => '', 'particips' => '', 'a26_5' => '', 'a26_s' => '', 'a25_5' => '', 'a25_s' => '', 'relatorio' => '', 'selecao' => '', 'd5' => '', 'ds' => '', 'pseg' => '', 'pproj' => ''];

    private string $pasta;
    private string $saida = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->pasta = sys_get_temp_dir() . '/voluntarios-' . bin2hex(random_bytes(6));
        mkdir($this->pasta, 0700);
        $this->usuarioCom('admin', 'platform_admin', ScopeNode::platform());
        $this->assertSame(Comando::OK, $this->cadastroBase('--gravar'), $this->saida);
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
     * Somebody asked to be erased, and João imports an old spreadsheet that
     * may still have them. The system cannot recognise them: it kept nothing.
     * So a simulation that would create people says how many erasures there
     * were and when the last one was. With no erasures, or with nobody to
     * create, it says nothing.
     */
    public function testAReminderAboutErasuresBeforeCreatingPeople(): void
    {
        if ($this->s->exclusao->resumo()['quantas'] > 0) {
            $this->markTestSkipped('This database has real erasures, so their number is not ours to choose.');
        }
        $planilha = $this->planilha();
        $this->importar($planilha);
        $this->assertStringNotContainsString('exclusão', $this->saida);

        foreach (['LGPD-1' => '2099-01-05 09:00:00', 'LGPD-2' => '2099-02-20 09:00:00'] as $pedido => $quando) {
            $id = $this->pessoa('Pessoa Que Saiu');
            $codigo = (string) $this->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$id]);
            $this->s->exclusao->excluir($codigo, $pedido, null);
            $this->banco->executar('UPDATE exclusao_pessoa SET criado_em = ? WHERE pedido = ?', [$quando, $pedido]);
        }
        $this->importar($planilha);
        $this->assertStringContainsString('já atendeu 2 pedido(s) de exclusão, o último em 20/02/2099', $this->saida);

        $this->gravar($planilha);
        $this->importar($this->planilha([['nome' => 'Ana Clara Exemplo', 'email' => 'ana@exemplo.invalid']]));
        $this->assertStringNotContainsString('exclusão', $this->saida);
    }

    /**
     * Why nobody may register before the program is ready.
     *
     * WHAT WOULD GO WRONG. Ana volunteered for years, and is in the old
     * spreadsheet. She finds the page before João has imported it, says "É
     * minha primeira vez", and the import then creates her again: two Anas.
     *
     * WHAT HAPPENS INSTEAD, in the order of the real thing:
     *
     *     1. before    the program has its activities and nothing about
     *                  registering (setUp). Ana is refused, and no person is
     *                  created: not even half of one.
     *     2. import    João imports the spreadsheet. Ana is there, once. The
     *                  import alone does not open anything: Bia, who is new,
     *                  is still refused.
     *     3. after     João loads the file with "cadastro". Ana logs in and is
     *                  found by her address, without registering. Bia registers.
     */
    public function testNobodyRegistersBeforeTheImport(): void
    {
        $conta = static fn(int $id, string $usuario): ContaForum => new ContaForum($id, $usuario, "$usuario@exemplo.invalid", true, '2099-01-02');
        [$ana, $bia] = [$conta(900101, 'ana'), $conta(900102, 'bia')];
        $criar = fn(ContaForum $quem, string $nome): int => $this->s->contas->criar($quem, $nome, 'ZZEXEMPLO');
        $pessoas = $this->quantas('pessoa');

        // 1. Before.
        $this->assertFalse($this->s->programas->cadastroAberto('ZZEXEMPLO'));
        $this->recusa(Recusado::ESTADO, fn() => $criar($ana, 'Ana Clara Exemplo'));
        $this->assertSame([$pessoas, 0], [$this->quantas('pessoa'), $this->quantas('pessoa_conta_mudanca', 'forum_user_id = 900101')]);

        // 2. The import: Ana and José.
        $this->assertSame(Comando::OK, $this->gravar($this->planilha()), $this->saida);
        $this->assertSame($pessoas + 2, $this->quantas('pessoa'));
        $this->recusa(Recusado::ESTADO, fn() => $criar($bia, 'Bia Teste'));
        $this->assertSame($pessoas + 2, $this->quantas('pessoa'));

        // 3. After.
        $arquivo = json_decode((string) file_get_contents($this->exemplo('inscricao.json')), true, 32, JSON_THROW_ON_ERROR);
        (new CadastroBase($this->s))->carregar($arquivo, null);
        $this->assertTrue($this->s->programas->cadastroAberto('ZZEXEMPLO'));
        $this->assertSame(['pessoa_id' => $this->quem('ana@exemplo.invalid'), 'conectada_agora' => true], $this->s->contas->entrar($ana, 'ZZEXEMPLO'));
        $this->assertNull($this->s->contas->entrar($bia, 'ZZEXEMPLO'), 'nobody on file has this address, so the page asks');
        $criar($bia, 'Bia Teste');
        $this->assertSame($pessoas + 3, $this->quantas('pessoa'), 'Ana, José and Bia, each of them once');
    }

    /**
     * THE 20 WHO WERE MISSING.
     *
     * Last year's spreadsheet has who could not come, too: they answered
     * "Não" when asked whether they would take part, so there was nothing to
     * choose about them and the column "Seleção" is empty. The import creates
     * the person and a registration that waits for HR, and nothing else: no
     * history, because they never worked, and no sign-up.
     *
     * They may well want to come this year. Here there are 20 of them, and
     * Ana and José, who were in the selection of last year: 22 to invite.
     */
    public function testWhoAnsweredNoLastYearIsInvitedThisYear(): void
    {
        $quantos = 20;
        $linhas = [
            ['nome' => 'Ana Clara Exemplo', 'email' => 'ana@exemplo.invalid', 'a26_5' => 'SEG', 'selecao' => 'Sim'],
            ['nome' => 'José Antônio Teste', 'email' => 'jose@exemplo.invalid', 'selecao' => 'Não'],
        ];
        for ($i = 1; $i <= $quantos; $i++) {
            $linhas[] = ['nome' => "Pessoa Inventada $i", 'email' => "inventada$i@exemplo.invalid"];
        }
        $this->assertSame(Comando::OK, $this->gravar($this->planilha($linhas)), $this->saida);

        $dosVinte = "pessoa_id IN (SELECT pessoa_id FROM pessoa_email WHERE email LIKE 'inventada%')";
        $this->assertSame([0, 0, $quantos], [$this->quantas('voluntario_historico', $dosVinte), $this->quantas('voluntario_inscricao', $dosVinte), $this->quantas('voluntario_cadastro', "estado = 'em_analise' AND $dosVinte")]);

        // This year's event, and a day on which its sign-up is open.
        (new CadastroBase($this->s))->carregar(json_decode((string) file_get_contents($this->exemplo('inscricao.json')), true, 32, JSON_THROW_ON_ERROR), null);
        $this->clock->moveTo('2027-01-10 10:00:00');
        $campanha = $this->s->campanhas->id('exemplo-2027');
        $this->assertSame($quantos + 2, $this->s->convites->convidar($campanha, false)['convidar']);

        // One of them signs up by themselves, and one asks to be left alone: they are not invited.
        $this->s->convites->pararDe($this->quem('inventada1@exemplo.invalid'));
        $this->banco->inserir('voluntario_inscricao', ['campanha_id' => $campanha, 'pessoa_id' => $this->quem('inventada2@exemplo.invalid'), 'estado' => 'enviada', 'origem' => 'site', 'criado_em' => '2027-01-09 10:00:00', 'enviada_em' => '2027-01-09 10:00:00']);
        $this->assertSame($quantos, $this->s->convites->convidar($campanha, true)['convidar']);
        $this->assertSame($quantos, $this->quantas('voluntario_email', "chave LIKE 'convite:%'"));
    }

    /** A copy of the example file, for the tests' own program: a developer may have loaded the example into a program called EXEMPLO. */
    private function exemplo(string $arquivo): string
    {
        $copia = $this->pasta . '/' . $arquivo;
        file_put_contents($copia, str_replace('"EXEMPLO"', '"ZZEXEMPLO"', (string) file_get_contents(self::EXEMPLOS . $arquivo), $trocas));
        $this->assertSame(1, $trocas);
        return $copia;
    }

    private function dizer(): callable
    {
        $this->saida = '';
        return function (string $texto): void {
            $this->saida .= $texto;
        };
    }

    private function cadastroBase(string ...$mais): int
    {
        return (new CadastroBaseComando($this->s, $this->dizer()))->rodar(['--arquivo=' . $this->exemplo('cadastro-base.json'), '--autor=zzrbac_admin', ...$mais]);
    }

    /** The spreadsheet described above, or one with other rows. */
    private function planilha(?array $linhas = null): string
    {
        $linhas ??= [
            ['nome' => 'Ana Clara Exemplo', 'apelido' => 'Aninha', 'cpf' => self::cpf('123123123'), 'email' => 'Ana@Exemplo.invalid', 'sae' => 'Sim', 'cargo' => 'Juiz', 'curso' => 'Engenharia', 'escola' => 'Escola Inventada',
                'ano' => '2015', 'areas' => 'Eletrônica, Projeto mecânico, Solda', 'equipe' => 'Equipe Inventada', 'particips' => '7', 'a26_5' => 'SEG(1)', 'a26_s' => 'FIN/Proj (Sus)', 'a25_5' => 'ND', 'a25_s' => 'SEG', 'relatorio' => 'Entregue', 'selecao' => 'Sim', 'd5' => '1', 'ds' => '1', 'pseg' => '3', 'pproj' => '1'],
            ['nome' => 'José Antônio Teste', 'cpf' => preg_replace('/(...)(...)(...)(..)/', '$1.$2.$3-$4', self::cpf('321321321')), 'email' => 'jose@exemplo.invalid', 'cargo' => 'Assessor Técnico', 'selecao' => 'Não', 'd5' => '0', 'ds' => '1'],
            [],
            ['nome' => 'Jornalista Inventado', 'tipo' => 'imprensa', 'email' => 'jornal@exemplo.invalid'],
            ['nome' => 'Zé Só Nome', 'cargo' => 'Comissário'],
        ];
        $caminho = $this->pasta . '/planilha-' . bin2hex(random_bytes(4)) . '.csv';
        $arquivo = fopen($caminho, 'w');
        foreach ([...self::CABECALHO, ...array_map(fn($l) => array_values(array_replace(self::VAZIA, $l)), $linhas)] as $l) {
            fputcsv($arquivo, $l, ';', '"', '');
        }
        fclose($arquivo);
        return $caminho;
    }

    private function importar(string $planilha, string ...$mais): int
    {
        return (new ImportarComando($this->s, $this->dizer(), dirname(self::EXEMPLOS, 2)))->rodar(
            ['--mapa=' . $this->exemplo('mapa.json'), "--arquivo=$planilha", '--detalhes=' . $this->novosDetalhes(), ...$mais]
        );
    }

    private string $detalhes = '';

    private function novosDetalhes(): string
    {
        return $this->detalhes = $this->pasta . '/detalhes-' . bin2hex(random_bytes(4)) . '.csv';
    }

    private function gravar(string $planilha, string ...$mais): int
    {
        return $this->importar($planilha, '--gravar', '--autor=zzrbac_admin', ...$mais);
    }

    /** @return array<string, int> how many rows every table this feature writes to has */
    private function contagens(): array
    {
        $contagens = [];
        foreach ($this->banco->coluna("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND (TABLE_NAME LIKE 'pessoa%' OR TABLE_NAME LIKE 'voluntario%')") as $tabela) {
            $contagens[$tabela] = $this->quantas($tabela);
        }
        return $contagens;
    }

    private function quem(string $email): int
    {
        $ids = $this->s->pessoas->porEmail($email);
        $this->assertCount(1, $ids, $email);
        return $ids[0];
    }

    /** What the catalogue calls the activities of this person's history. */
    private function historicoDe(int $id): array
    {
        $nomes = array_column($this->banco->linhas('SELECT atividade_catalogo_id, codigo FROM atividade_catalogo'), 'codigo', 'atividade_catalogo_id');
        return array_map(static fn($h) => "{$h['ano']} {$h['dia']} {$nomes[$h['atividade_catalogo_id']]} {$h['certeza']}", $this->s->historico->vigentes($id, Historico::CERTEZAS));
    }

    // ------------------------------------------------------------------

    /** The simulation says what would happen, and leaves every table as it was. Then the real run does what it said. */
    public function testASimulationWritesNothingAndTellsTheTruth(): void
    {
        $planilha = $this->planilha();
        $antes = $this->contagens();
        $this->assertSame(Comando::OK, $this->importar($planilha), $this->saida);
        $this->assertSame($antes, $this->contagens());
        $simulado = $this->saida;
        $this->assertStringContainsString('SIMULAÇÃO', $simulado);

        $this->assertSame(Comando::OK, $this->gravar($planilha), $this->saida);
        $numeros = static fn(string $texto) => preg_replace('/^.*?linhas lidas/s', '', str_replace('Seria gravado', 'Gravado', $texto));
        $this->assertSame($numeros($simulado), $numeros($this->saida));
        $this->assertSame(2, $this->quantas('pessoa', "criado_em >= '2099-01-01'"), 'Ana and José: not the journalist, not the one with only a name.');
    }

    /** Ana's row, column by column. Note SEG(1) is Tenda 1, "FIN/Proj (Sus)" is two activities on one day, ND is nothing, and the block headed 2024 is 2025, as the mapping says. */
    public function testWhatARowBecomes(): void
    {
        $this->gravar($this->planilha());
        $ana = $this->quem('ana@exemplo.invalid');
        $this->assertSame([$ana], $this->s->cpf->buscar(self::cpf('123123123')));
        $this->assertSame(
            ['nome' => 'Ana Clara Exemplo', 'apelido' => 'Aninha', 'user_id' => null, 'forum_user_id' => null],
            $this->banco->linha('SELECT nome, apelido, user_id, forum_user_id FROM pessoa WHERE pessoa_id = ?', [$ana])
        );
        $this->assertSame('juiz', $this->s->ficha->cargoEm($ana, 'ZZEXEMPLO', '2026-06-01')['codigo']);
        $this->assertSame('regular', $this->s->ficha->situacaoEm($ana, 'ZZEXEMPLO', '2026-06-01'));
        $this->assertEqualsCanonicalizing([
            '2025 2025-03-15 seguranca alocado',
            '2026 2026-03-05 seguranca-1 alocado',
            '2026 2026-03-07 final alocado',
            '2026 2026-03-07 projeto-suspensao alocado',
            '2026  relatorio alocado',
        ], $this->historicoDe($ana));
        $this->assertSame(7, (int) $this->banco->valor('SELECT quantidade FROM pessoa_participacoes WHERE pessoa_id = ?', [$ana]), 'A number she stated: it makes no history.');
        $this->assertSame([2, 1, 1], [$this->quantas('pessoa_area', "pessoa_id = $ana"), $this->quantas('pessoa_formacao', "pessoa_id = $ana"), $this->quantas('pessoa_vinculo', "pessoa_id = $ana")]);
        $this->assertSame('Solda', $this->outrasAreas('ana@exemplo.invalid'), 'Not in the list: in her own words.');
        $this->assertSame(0, $this->quantas('area_atuacao', "nome = 'Solda'"), 'The list stays as João made it.');
        $this->assertSame(['3', '1'], array_map('strval', $this->banco->coluna(
            'SELECT p.ordem FROM voluntario_preferencia p JOIN voluntario_atividade a USING (atividade_id) JOIN atividade_catalogo c USING (atividade_catalogo_id)
             JOIN voluntario_candidatura USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id = ? ORDER BY c.codigo DESC',
            [$ana]
        )), 'Segurança is her third choice, Projeto the first. The gap (no second) is accepted.');

        // José was not selected, which next year's "left out last time" depends on; and only Saturday is free.
        $jose = $this->quem('jose@exemplo.invalid');
        $this->assertSame([['estado' => 'nao_selecionado', 'inicio' => '2026-03-07 00:00:00', 'fim' => '2026-03-08 00:00:00']], $this->banco->linhas(
            'SELECT c.estado, d.inicio, d.fim FROM voluntario_inscricao i JOIN voluntario_candidatura c USING (inscricao_id) JOIN voluntario_disponibilidade d USING (candidatura_id) WHERE i.pessoa_id = ?',
            [$jose]
        ));
        $this->assertSame('José Antônio Teste', $this->s->pessoas->nome($jose), 'Accents survive.');
    }

    /**
     * Ana was imported, and then signed up as somebody new, with another
     * address. HR joined the two records, and the new one stayed. João imports
     * the same spreadsheet again: Ana's facts are on the record that went, and
     * the import must find them there and not write them a second time.
     */
    public function testImportingAgainAfterTwoRecordsWereJoined(): void
    {
        $planilha = $this->planilha();
        $this->gravar($planilha);
        $importada = $this->quem('ana@exemplo.invalid');
        $nova = $this->s->pessoas->criar(['nome' => 'Ana C. Exemplo', 'telefone' => '11 91111-1111'], 'inscricao');
        $this->s->pessoas->adicionarEmail($nova, 'ana.nova@exemplo.invalid');
        $this->s->pessoas->apontarDuplicata($importada, $nova, ['nome']);
        [$par] = $this->s->pessoas->paresEntre([$importada], [$nova]);
        $codigo = (string) $this->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$nova]);
        $admin = \Baja\Model\UserQuery::create()->findOneByUsername('zzrbac_admin');
        [$r] = $this->s->duplicatas->decidir([['par' => $par, 'decisao' => 'mesma', 'fica' => $codigo]], $admin, true);
        $this->assertTrue($r['feito'], $r['texto']);

        $antes = $this->contagens();
        $this->assertSame(Comando::OK, $this->gravar($planilha), $this->saida);
        $this->assertStringContainsString('nada: tudo já estava no sistema', $this->saida);
        $this->assertSame($antes, $this->contagens());
        $this->assertSame($nova, $this->quem('ana@exemplo.invalid'));
    }

    /** The same file twice: the second run finds everyone and writes nothing, not even a line saying it ran. The same for the base data. */
    public function testRunningTwiceChangesNothing(): void
    {
        $planilha = $this->planilha();
        $this->gravar($planilha);
        $antes = $this->contagens();
        $this->assertSame(Comando::OK, $this->gravar($planilha), $this->saida);
        $this->assertStringContainsString('tudo já estava no sistema', $this->saida);
        $this->assertSame(Comando::OK, $this->cadastroBase('--gravar'), $this->saida);
        $antes['voluntario_registro']++; // That the file with the lists was loaded again, by whom, and nothing under it.
        $this->assertSame($antes, $this->contagens());
    }

    /**
     * A fact that was imported and then corrected by hand stays corrected: importing
     * again does not bring the wrong one back.
     */
    public function testImportingAgainDoesNotUndoACorrection(): void
    {
        $planilha = $this->planilha();
        $this->gravar($planilha);
        $ana = $this->quem('ana@exemplo.invalid');
        $primeiro = (int) $this->s->historico->vigentes($ana, Historico::CERTEZAS)[0]['historico_id'];
        $this->s->historico->anular($primeiro, 'Não foi ela', null);
        $depois = $this->historicoDe($ana);
        $this->gravar($planilha);
        $this->assertSame($depois, $this->historicoDe($ana));
    }

    /**
     * What is printed can be pasted in a chat or stay in a log. So it has
     * numbers and row numbers, and nothing from any cell. The names are in
     * the details file, which only its owner can read, and which is refused
     * inside the project folder (from where it could be committed).
     */
    public function testNothingPersonalIsPrinted(): void
    {
        $planilha = $this->planilha([
            ['nome' => 'Zé Só Nome'],
            ['nome' => 'Erra Cpf', 'cpf' => '111.222.333-44', 'email' => 'erra@@exemplo', 'forum' => 'erra_forum', 'a26_5' => 'CODIGOESTRANHO'],
        ]);
        $this->importar($planilha);
        foreach (['Zé', 'Só Nome', 'Erra Cpf', 'erra@', 'erra_forum', '111', 'ESTRANHO', 'exemplo.invalid'] as $pessoal) {
            // Whatever the capitals: the code itself lowers some values.
            $this->assertStringNotContainsStringIgnoringCase($pessoal, $this->saida);
        }
        $this->assertStringContainsString('linhas 3', $this->saida, 'The row number is there.');
        $this->assertStringContainsString('Zé Só Nome', (string) file_get_contents($this->detalhes));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->detalhes)), -4));

        $dentro = dirname(self::EXEMPLOS, 2) . '/detalhes-de-teste.csv';
        $codigo = (new ImportarComando($this->s, $this->dizer(), dirname(self::EXEMPLOS, 2)))->rodar(['--mapa=' . $this->exemplo('mapa.json'), "--arquivo=$planilha", "--detalhes=$dentro"]);
        $this->assertSame(Comando::FALHOU, $codigo);
        $this->assertFileDoesNotExist($dentro);
    }

    /** One code nobody explained, in one cell, stops the whole import from writing. A guess would become history, which cannot be edited. */
    public function testAnUnknownCodeStopsEverything(): void
    {
        $antes = $this->contagens();
        $planilha = $this->planilha([
            ['nome' => 'Ana Clara Exemplo', 'email' => 'ana@exemplo.invalid', 'a26_5' => 'SEG'],
            ['nome' => 'José Antônio Teste', 'email' => 'jose@exemplo.invalid', 'a26_5' => 'SEG/XYZ'],
        ]);
        $this->assertSame(Comando::FALHOU, $this->gravar($planilha));
        $this->assertSame($antes, $this->contagens());
        $this->assertMatchesRegularExpression('/código desconhecido\s+1\s+linhas 4/', $this->saida);
        $this->assertStringContainsString('xyz', (string) file_get_contents($this->detalhes));
    }

    private function outrasAreas(string $email): ?string
    {
        return $this->s->pessoas->dados($this->quem($email))['outras_areas'];
    }

    /**
     * The old form let people write an area that was not in its list. Each
     * cell, and what becomes of it:
     *
     *     Ana     Eletrônica, Solda, Robótica, SOLDA    one from the list, and "Solda, Robótica" in her words
     *     Bia     Nenhuma, Pintura                      the mapping says that "Nenhuma" means nothing: only "Pintura"
     *     Caio    <b>Solda</b>                          only letters like any others
     *     Duda    Projeto mecânico                      nothing of her own
     *
     * It is not a code that João must explain, so the import goes on. The
     * second time there is nothing left to write.
     */
    public function testAreasInTheirOwnWords(): void
    {
        $linha = static fn(string $nome, string $areas): array => ['nome' => "$nome Teste", 'email' => strtolower($nome) . '@exemplo.invalid', 'areas' => $areas];
        $planilha = $this->planilha([$linha('Ana', 'Eletrônica, Solda, Robótica, SOLDA'), $linha('Bia', 'Nenhuma, Pintura'), $linha('Caio', '<b>Solda</b>'), $linha('Duda', 'Projeto mecânico')]);
        $this->assertSame(Comando::OK, $this->gravar($planilha), $this->saida);

        $this->assertMatchesRegularExpression('/código desconhecido\s+0\s/', $this->saida);
        $this->assertMatchesRegularExpression('/\n\s+outras áreas\s+3\n/', $this->saida);
        $this->assertMatchesRegularExpression('/\n\s+áreas\s+2\n/', $this->saida);
        $this->assertStringNotContainsStringIgnoringCase('solda', $this->saida, 'What people wrote is not on the screen.');
        $quem = ['ana@exemplo.invalid', 'bia@exemplo.invalid', 'caio@exemplo.invalid', 'duda@exemplo.invalid'];
        $this->assertSame(['Solda, Robótica', 'Pintura', '<b>Solda</b>', null], array_map($this->outrasAreas(...), $quem));

        $antes = $this->contagens();
        $this->assertSame(Comando::OK, $this->gravar($planilha), $this->saida);
        $this->assertStringContainsString('nada: tudo já estava no sistema', $this->saida);
        $this->assertMatchesRegularExpression('/aviso\s+0\s/', $this->saida);
        $this->assertSame($antes, $this->contagens());
        $this->assertSame(['Solda, Robótica', 'Pintura', '<b>Solda</b>', null], array_map($this->outrasAreas(...), $quem));
    }

    /** Ana already wrote her areas on her profile. An old spreadsheet says something else: hers stay, and João is told. */
    public function testTheAreasAPersonWroteStay(): void
    {
        $ana = $this->pessoa('Ana Teste');
        $this->s->pessoas->adicionarEmail($ana, 'ana@exemplo.invalid');
        $this->s->pessoas->definir($ana, ['outras_areas' => 'Solda de tubos']);

        $this->assertSame(Comando::OK, $this->gravar($this->planilha([['nome' => 'Ana Teste', 'email' => 'ana@exemplo.invalid', 'areas' => 'Pintura']])), $this->saida);
        $this->assertSame('Solda de tubos', $this->outrasAreas('ana@exemplo.invalid'));
        $this->assertMatchesRegularExpression('/aviso\s+1\s+linhas 3/', $this->saida);
        $this->assertStringContainsString('foi mantido: outras áreas.', (string) file_get_contents($this->detalhes));
    }

    /** Ana wrote more than the 200 letters there are. What fits is kept, whole areas only, and João is told. The second time it is the same text, so nothing is written. */
    public function testAreasThatDoNotFit(): void
    {
        $planilha = $this->planilha([['nome' => 'Ana Teste', 'email' => 'ana@exemplo.invalid', 'areas' => 'Solda, ' . str_repeat('a', 190) . ', Pintura']]);
        $this->assertSame(Comando::OK, $this->gravar($planilha), $this->saida);
        $this->assertSame('Solda, ' . str_repeat('a', 190), $this->outrasAreas('ana@exemplo.invalid'));
        $this->assertMatchesRegularExpression('/aviso\s+1\s+linhas 3/', $this->saida);
        $this->assertStringContainsString('só entrou o que coube', (string) file_get_contents($this->detalhes));

        $this->assertSame(Comando::OK, $this->gravar($planilha), $this->saida);
        $this->assertStringContainsString('nada: tudo já estava no sistema', $this->saida);
    }

    /** Only the areas are free. A rank nobody explained still stops everything, also with a free area in the same row. */
    public function testAnUnknownRankStillStopsEverything(): void
    {
        $antes = $this->contagens();
        $this->assertSame(Comando::FALHOU, $this->gravar($this->planilha([['nome' => 'Ana Teste', 'email' => 'ana@exemplo.invalid', 'cargo' => 'Astronauta', 'areas' => 'Solda']])));
        $this->assertSame($antes, $this->contagens());
        $this->assertStringNotContainsString('Solda', (string) file_get_contents($this->detalhes), 'Only the rank has to be explained.');
    }

    /**
     * A bad row does not spoil the others. Row 3 has a course name too long to
     * store, which is only noticed after the person, the e-mail and the CPF
     * were written: all of it is undone, and the row is not counted as a
     * person. Row 4 has an invalid CPF and a silly
     * year: the person is imported without them. Row 5 is fine.
     */
    public function testBadRows(): void
    {
        $planilha = $this->planilha([
            ['nome' => 'Curso Comprido', 'email' => 'comprido@exemplo.invalid', 'cpf' => self::cpf('123123123'), 'curso' => str_repeat('x', 121)],
            ['nome' => 'Bia Teste', 'email' => 'bia@exemplo.invalid', 'cpf' => '12345678900', 'curso' => 'Engenharia', 'ano' => 'faz tempo'],
            ['nome' => 'Caio Teste', 'email' => 'caio@exemplo.invalid'],
        ]);
        $this->assertSame(Comando::OK, $this->gravar($planilha), $this->saida);
        $this->assertMatchesRegularExpression('/erro\s+1\s+linhas 3/', $this->saida);
        $this->assertMatchesRegularExpression('/aviso\s+1\s+linhas 4/', $this->saida);
        $this->assertMatchesRegularExpression('/pessoa nova\s+2\b/', $this->saida);
        $this->assertSame([], $this->s->pessoas->porEmail('comprido@exemplo.invalid'));
        $this->assertSame([], $this->s->cpf->buscar(self::cpf('123123123')));
        $this->assertSame([2, 2], [$this->quantas('pessoa', "criado_em >= '2099-01-01'"), (int) $this->banco->valor("SELECT importadas FROM voluntario_importacao WHERE criado_em >= '2099-01-01'")]);
        $this->assertFalse($this->s->cpf->tem($this->quem('bia@exemplo.invalid')));
        $this->quem('caio@exemplo.invalid');
    }

    /**
     * WHO IS WHO. Ana is in the system, with CPF and e-mail. Then these rows
     * arrive:
     *
     *   3  her CPF and name, a new e-mail           she is Ana, and the e-mail waits for a decision
     *   4  her e-mail, no CPF, "Ana Exemplo"        she is Ana
     *   5  her e-mail, but another CPF              doubt: waits
     *   6  her e-mail, but the name Carlos Outro    doubt (a shared e-mail?): waits
     *   7  José's CPF with Ana's e-mail             doubt: waits
     *   8  same name, another CPF and e-mail        someone new, listed as a possible duplicate
     *   9  her forum username and name              she is Ana
     *  10  her forum username, other person's data  someone new, listed as a possible duplicate
     *  11  her CPF, but the name Carlos Outro       doubt (a CPF typed wrong?): waits
     */
    public function testMatchingPeople(): void
    {
        $ana = $this->s->pessoas->criar(['nome' => 'Ana Clara Exemplo', 'usuario_forum' => 'anaclara'], 'manual');
        $jose = $this->pessoa('José Antônio Teste');
        $this->s->pessoas->adicionarEmail($ana, 'ana@exemplo.invalid');
        $this->s->cpf->guardar($ana, self::cpf('123123123'), 'manual');
        $this->s->cpf->guardar($jose, self::cpf('321321321'), 'manual');

        $this->gravar($this->planilha([
            ['nome' => 'Ana Clara Exemplo', 'cpf' => self::cpf('123123123'), 'email' => 'ana.nova@exemplo.invalid'],
            ['nome' => 'Ana Exemplo', 'email' => 'ANA@exemplo.invalid'],
            ['nome' => 'Ana Clara Exemplo', 'cpf' => self::cpf('231231231'), 'email' => 'ana@exemplo.invalid'],
            ['nome' => 'Carlos Outro', 'email' => 'ana@exemplo.invalid'],
            ['nome' => 'José Antônio Teste', 'cpf' => self::cpf('321321321'), 'email' => 'ana@exemplo.invalid'],
            ['nome' => 'ANA CLARA EXEMPLO', 'cpf' => self::cpf('456456456'), 'email' => 'homonima@exemplo.invalid'],
            ['nome' => 'Ana Clara Exemplo', 'forum' => 'AnaClara'],
            ['nome' => 'Davi Outro', 'email' => 'davi@exemplo.invalid', 'forum' => 'anaclara'],
            ['nome' => 'Carlos Outro', 'cpf' => self::cpf('123123123')],
        ]));

        $this->assertMatchesRegularExpression('/já cadastrada\s+3\b/', $this->saida);
        $this->assertMatchesRegularExpression('/pessoa nova\s+2\b/', $this->saida);
        $this->assertMatchesRegularExpression('/pendente\s+4\s+linhas 5, 6, 7, 11/', $this->saida);
        $this->assertMatchesRegularExpression('/e-mail a conferir\s+1\s+linhas 3\n/', $this->saida);
        $this->assertSame([], $this->s->pessoas->porEmail('ana.nova@exemplo.invalid'));
        $pares = $this->banco->linhas('SELECT pessoa_a_id AS a, pessoa_b_id AS b, sinais FROM pessoa_duplicata WHERE pessoa_a_id = ? ORDER BY pessoa_b_id', [$ana]);
        $this->assertSame([
            [$this->quem('homonima@exemplo.invalid'), 'nome'],
            [$this->quem('davi@exemplo.invalid'), 'usuario_forum'],
        ], array_map(static fn($p) => [(int) $p['b'], $p['sinais']], $pares));
    }

    /** Ana and Bia both typed this CPF, and nobody checked whose it is. The row waits: the import does not choose between them. */
    public function testACpfThatTwoPeopleTypedWaitsForADecision(): void
    {
        foreach (['Ana Clara Exemplo', 'Bia Teste'] as $nome) {
            $this->s->cpf->guardar($this->pessoa($nome), self::cpf('123123123'), 'manual');
        }
        $this->gravar($this->planilha([['nome' => 'Ana Clara Exemplo', 'cpf' => self::cpf('123123123'), 'email' => 'ana@exemplo.invalid']]));
        $this->assertMatchesRegularExpression('/pendente\s+1\s+linhas 3/', $this->saida);
        $this->assertStringContainsString('Mais de uma pessoa escreveu este CPF.', (string) file_get_contents($this->detalhes));
        $this->assertSame([], $this->s->pessoas->porEmail('ana@exemplo.invalid'));
    }

    /**
     * Ana and Bia are in the system. The spreadsheet has something about each
     * of them that the system cannot be sure of:
     *
     *   row 3  Ana's CPF and Ana's name, and an address she does not have.
     *          The row goes in (her nickname), the address does not.
     *   row 4  Bia's CPF with the name Caio Teste. A digit typed wrong, or a
     *          name Bia no longer uses? Nothing of the row goes in.
     *
     * WHY IT MATTERS. An address on file is a key: its owner may be connected
     * to that record. So a person decides about each new one.
     *
     * Then João looks, writes each person's code in the column "decisao", and
     * the same spreadsheet goes in whole.
     *
     * THE CODES. A person's code is 22 letters, digits, "-" or "_", made by
     * chance. When it starts with "-", the details file has a ' before it:
     * without it, a program such as Excel would read the cell as a formula.
     * João copies the cell as it is, with the ', and the import takes it away.
     *
     * Few codes start with "-". So this test does not wait for one: it writes
     * the two codes itself, and both kinds are tried every time.
     */
    public function testAnAddressAndAnotherNameWaitForADecision(): void
    {
        [$ana, $bia] = [$this->pessoa('Ana Clara Exemplo'), $this->pessoa('Bia Teste')];
        [$comTraco, $comum] = ['-CodigoDeTeste-da-Ana_', 'CodigoDeTeste-da-Bia_1'];
        foreach ([[$ana, $comTraco], [$bia, $comum]] as [$id, $codigo]) {
            $this->banco->executar('UPDATE pessoa SET codigo = ? WHERE pessoa_id = ?', [$codigo, $id]);
        }
        $this->s->cpf->guardar($ana, self::cpf('123123123'), 'manual');
        $this->s->cpf->guardar($bia, self::cpf('321321321'), 'manual');
        $apelido = fn(int $id) => $this->banco->valor('SELECT apelido FROM pessoa WHERE pessoa_id = ?', [$id]);
        $planilha = $this->planilha([
            ['nome' => 'Ana Clara Exemplo', 'cpf' => self::cpf('123123123'), 'email' => 'ana@exemplo.invalid', 'apelido' => 'Aninha'],
            ['nome' => 'Caio Teste', 'cpf' => self::cpf('321321321'), 'email' => 'bia@exemplo.invalid', 'apelido' => 'Bibi'],
        ]);

        // Without a decision, as many times as he likes.
        for ($vez = 1; $vez <= 2; $vez++) {
            $this->assertSame(Comando::OK, $this->gravar($planilha), $this->saida);
            $this->assertMatchesRegularExpression('/pendente\s+1\s+linhas 4\n/', $this->saida);
            $this->assertMatchesRegularExpression('/aviso\s+0\n\s+e-mail a conferir\s+1\s+linhas 3\n/', $this->saida, 'It has a count of its own, so that it is not lost among the warnings.');
            $this->assertSame([[], []], [$this->s->pessoas->porEmail('ana@exemplo.invalid'), $this->s->pessoas->porEmail('bia@exemplo.invalid')]);
            $this->assertSame(['Aninha', null], [$apelido($ana), $apelido($bia)]);
        }
        $this->assertStringContainsString('nada: tudo já estava no sistema', $this->saida, 'An address that waits is not something that was written.');
        $this->assertStringNotContainsString('exemplo.invalid', $this->saida, 'The address is in the details file only.');
        $detalhes = (string) file_get_contents($this->detalhes);
        $this->assertStringContainsString('ana@exemplo.invalid', $detalhes);
        $this->assertStringContainsString('O CPF é de uma pessoa com outro nome.', $detalhes);

        // The column "pessoas": Ana's code has the ', Bia's does not.
        $this->assertStringContainsString(";'$comTraco;", $detalhes);
        $this->assertStringContainsString(";$comum;", $detalhes);

        // João copies the column "pessoas" to the column "decisao", in the two lines.
        // The pattern reads the end of a line: ";", a code (with its ', if there is
        // one: that is the "'?"), ";" and nothing more, because "decisao" is empty.
        // It writes the code again after the last ";".
        $decisoes = $this->pasta . '/decisoes.csv';
        file_put_contents($decisoes, preg_replace("/;('?[A-Za-z0-9_-]{22});(\\r?)$/m", ';$1;$1$2', $detalhes, -1, $trocas));
        $this->assertSame(2, $trocas, $detalhes);
        $this->assertSame(Comando::OK, $this->gravar($planilha, "--decisoes=$decisoes"), $this->saida);
        $this->assertSame([$ana, $bia], [$this->quem('ana@exemplo.invalid'), $this->quem('bia@exemplo.invalid')]);
        $this->assertSame('Bibi', $apelido($bia));
        $this->assertMatchesRegularExpression('/pendente\s+0\n/', $this->saida);
        $this->assertMatchesRegularExpression('/e-mail a conferir\s+0\n/', $this->saida);
    }

    /**
     * The same care when the row says who it is by the forum username, or by
     * one address and brings a second one. "Já cadastrada" is about the
     * person, "a conferir" about the address.
     */
    public function testASecondAddressAlsoWaits(): void
    {
        $ana = $this->s->pessoas->criar(['nome' => 'Ana Clara Exemplo', 'usuario_forum' => 'anaclara'], 'manual');
        $this->gravar($this->planilha([['nome' => 'Ana Clara Exemplo', 'forum' => 'anaclara', 'email' => 'ana@exemplo.invalid']]));
        $this->assertMatchesRegularExpression('/já cadastrada\s+1\n/', $this->saida);
        $this->assertMatchesRegularExpression('/e-mail a conferir\s+1\s+linhas 3\n/', $this->saida);
        $this->assertSame([], $this->s->pessoas->porEmail('ana@exemplo.invalid'));

        // Two columns with addresses: one she has, one she does not.
        $this->s->pessoas->adicionarEmail($ana, 'ana@exemplo.invalid');
        [$mapa, $arquivo] = [$this->pasta . '/dois.json', $this->pasta . '/dois.csv'];
        file_put_contents($mapa, json_encode(['tipo' => 'dois', 'programa' => 'ZZEXEMPLO', 'pessoa' => ['nome' => 'Nome', 'emails' => ['E-mail', 'Outro e-mail']]]));
        file_put_contents($arquivo, "Nome;E-mail;Outro e-mail\nAna Clara Exemplo;ana@exemplo.invalid;outra@exemplo.invalid\nBia Teste;bia@exemplo.invalid;bia.outra@exemplo.invalid\n");
        $codigo = (new ImportarComando($this->s, $this->dizer(), dirname(self::EXEMPLOS, 2)))->rodar(["--mapa=$mapa", "--arquivo=$arquivo", '--detalhes=' . $this->novosDetalhes(), '--gravar', '--autor=zzrbac_admin']);
        $this->assertSame(Comando::OK, $codigo, $this->saida);
        $this->assertMatchesRegularExpression('/e-mail a conferir\s+1\s+linhas 2\n/', $this->saida);
        $this->assertSame([], $this->s->pessoas->porEmail('outra@exemplo.invalid'));
        $this->assertSame($this->quem('bia@exemplo.invalid'), $this->quem('bia.outra@exemplo.invalid'), 'Bia is new: everything about her comes from this row.');
    }

    /**
     * João decides about the three pending rows, in the "decisao" column of
     * the details file: one is a new person, one is Ana (her code), one is to
     * be ignored. After that, importing again without the decisions does not
     * create the new person twice. And decisions made for a row that changed
     * since then are refused: they were about something else.
     */
    public function testDecidingAboutPendingRows(): void
    {
        $ana = $this->pessoa('Ana Clara Exemplo');
        $codigo = (string) $this->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$ana]);
        $linhas = [['nome' => 'Zé Só Nome'], ['nome' => 'Ana C.', 'apelido' => 'Aninha'], ['nome' => 'Teste Teste']];
        $planilha = $this->planilha($linhas);
        $this->importar($planilha);

        $decisoes = $this->pasta . '/decisoes.csv';
        $texto = (string) file_get_contents($this->detalhes);
        foreach (['Zé Só Nome' => 'nova', 'Ana C.' => $codigo, 'Teste Teste' => 'ignorar'] as $nome => $decisao) {
            $texto = preg_replace('/^(.*;"?' . preg_quote($nome, '/') . '"?;.*;)(\r?)$/mu', '${1}' . $decisao . '$2', $texto, 1, $trocas);
            $this->assertSame(1, $trocas, $nome);
        }
        file_put_contents($decisoes, $texto);

        $this->assertSame(Comando::OK, $this->gravar($planilha, "--decisoes=$decisoes"), $this->saida);
        $this->assertCount(1, $this->s->pessoas->comNome('Zé Só Nome'));
        $this->assertSame('Aninha', $this->banco->valor('SELECT apelido FROM pessoa WHERE pessoa_id = ?', [$ana]));
        $this->assertSame([], $this->s->pessoas->comNome('Teste Teste'));

        $antes = $this->contagens();
        $this->assertSame(Comando::OK, $this->gravar($planilha), $this->saida);
        $this->assertSame($antes, $this->contagens());

        $linhas[0]['apelido'] = 'mudou';
        $this->assertSame(Comando::FALHOU, $this->gravar($this->planilha($linhas), "--decisoes=$decisoes"));
        $this->assertSame($antes, $this->contagens());
    }

    /** Without the encryption key, or with a wrong one, everybody would look new. The import stops before reading a row. */
    public function testWithoutTheKeyTheImportStops(): void
    {
        $this->gravar($this->planilha());
        $antes = $this->contagens();
        foreach ([null, 'b'] as $chave) {
            self::usarChave($chave);
            $this->novaRequisicao();
            $this->assertSame(Comando::FALHOU, $this->gravar($this->planilha()));
            $this->assertStringContainsString('STORAGE_ENCRYPTION_KEY', $this->saida);
        }
        $this->assertSame($antes, $this->contagens());
    }

    /** Only who manages the volunteers of that program writes. A manager of AERO does not write in ZZEXEMPLO, nor does a name nobody has. */
    public function testWhoMayImport(): void
    {
        $this->usuarioCom('aero', 'volunteer_manager', ScopeNode::programa('AERO'));
        $this->usuarioCom('exemplo', 'volunteer_manager', ScopeNode::programa('ZZEXEMPLO'));
        $planilha = $this->planilha();
        $this->assertSame(Comando::FALHOU, $this->importar($planilha, '--gravar', '--autor=zzrbac_aero'));
        $this->assertSame(Comando::FALHOU, $this->importar($planilha, '--gravar', '--autor=zzrbac_ninguem'));
        $this->assertSame(Comando::USO, $this->importar($planilha, '--gravar'));
        $this->assertSame(0, $this->quantas('pessoa', "criado_em >= '2099-01-01'"));
        $this->assertSame(Comando::OK, $this->importar($planilha, '--gravar', '--autor=zzrbac_exemplo'), $this->saida);
    }

    /** The small file of committee seats: person, committee, role, start, end. */
    public function testCommitteeSeats(): void
    {
        $this->gravar($this->planilha());
        $mapa = $this->pasta . '/comites.json';
        file_put_contents($mapa, json_encode(['tipo' => 'comites', 'programa' => 'ZZEXEMPLO', 'pessoa' => ['nome' => 'Nome', 'emails' => ['E-mail']],
            'comite' => ['comite' => 'Comitê', 'funcao' => 'Função', 'inicio' => 'Início', 'fim' => 'Fim']]));
        $arquivo = $this->pasta . '/comites.csv';
        file_put_contents($arquivo, "Nome;E-mail;Comitê;Função;Início;Fim\nAna Clara Exemplo;ana@exemplo.invalid;nacional-regras;membro;01/02/2025;\n");
        for ($vez = 1; $vez <= 2; $vez++) {
            $codigo = (new ImportarComando($this->s, $this->dizer(), dirname(self::EXEMPLOS, 2)))->rodar(["--mapa=$mapa", "--arquivo=$arquivo", '--detalhes=' . $this->novosDetalhes(), '--gravar', '--autor=zzrbac_admin']);
            $this->assertSame(Comando::OK, $codigo, $this->saida);
        }
        $this->assertSame([['codigo' => 'nacional-regras', 'inicio' => '2025-02-01', 'fim' => null]], $this->banco->linhas(
            'SELECT c.codigo, p.inicio, p.fim FROM pessoa_comite p JOIN comite c USING (comite_id) WHERE p.pessoa_id = ?',
            [$this->quem('ana@exemplo.invalid')]
        ));
    }

    /**
     * The old spreadsheets have "Comitê" in the column of the rank. It is not
     * one, so nobody gets a rank from it, and HR chooses. The example's
     * mapping says to suggest Juiz.
     *
     *     Bia    worked, and says Comitê    waits for HR although she worked
     *     Caio   was Juiz before            keeps his rank, and nobody waits
     */
    public function testComiteInTheColumnOfTheRank(): void
    {
        $bia = ['nome' => 'Bia Teste', 'email' => 'bia@exemplo.invalid', 'a26_5' => 'SEG'];
        $caio = ['nome' => 'Caio Teste', 'email' => 'caio@exemplo.invalid', 'a26_5' => 'SEG'];
        $this->gravar($this->planilha([['cargo' => 'Juiz'] + $caio]));
        for ($vez = 1; $vez <= 2; $vez++) {
            $this->assertSame(Comando::OK, $this->gravar($this->planilha([['cargo' => 'Comitê'] + $bia, ['cargo' => 'comite'] + $caio])), $this->saida);
            $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
            $lista = array_column($this->s->analiseCadastros->listar('ZZEXEMPLO', [], $rh)->itens, null, 'nome');
            $this->assertSame(['em_analise', null, 'juiz'], [$lista['Bia Teste']['estado'], $lista['Bia Teste']['cargo'], $lista['Bia Teste']['cargo_sugerido']['codigo']]);
            $this->assertSame(['aprovado', 'juiz', null], [$lista['Caio Teste']['estado'], $lista['Caio Teste']['cargo']['codigo'], $lista['Caio Teste']['cargo_sugerido']]);
            $this->assertSame(2, $this->quantas('voluntario_cadastro_mudanca'), 'Importing again changes nothing.');
        }
    }

    /**
     * The order of the spreadsheets does not matter. An older one, with no
     * column to say Comitê, had approved Bia because she worked. Then comes
     * one that says Comitê, and she waits for HR. After HR has decided, no
     * import changes it.
     */
    public function testComiteInALaterSpreadsheet(): void
    {
        $bia = ['nome' => 'Bia Teste', 'email' => 'bia@exemplo.invalid', 'a26_5' => 'SEG'];
        $estado = fn() => $this->banco->linha("SELECT c.cadastro_id, c.estado, k.codigo FROM voluntario_cadastro c LEFT JOIN cargo k ON k.cargo_id = c.cargo_sugerido_id WHERE c.pessoa_id = ?", [$this->quem('bia@exemplo.invalid')]);
        $this->gravar($this->planilha([$bia]));
        $this->assertSame(['aprovado', null], array_slice(array_values($estado()), 1));
        $this->gravar($this->planilha([['cargo' => 'Comitê'] + $bia]));
        $this->assertStringContainsString('cargos sugeridos ao RH', $this->saida);
        $this->assertSame(['em_analise', 'juiz'], array_slice(array_values($estado()), 1));
        $this->gravar($this->planilha([$bia]));
        $this->assertSame('em_analise', $estado()['estado'], 'The older one again: she still waits.');

        $this->s->registroCadastro->mudar((int) $estado()['cadastro_id'], \Baja\Voluntario\EstadoCadastro::APROVADO, 'rh', 'teste');
        $this->gravar($this->planilha([['cargo' => 'Comitê'] + $bia]));
        $this->assertSame('aprovado', $estado()['estado']);
    }

    /** A mapping that makes Comitê a rank stops before anything is written, and says how to do it. */
    public function testAMappingThatMakesComiteARank(): void
    {
        $mapa = $this->pasta . '/mapa-antigo.json';
        file_put_contents($mapa, str_replace('{"sugerir": "juiz"}', '"juiz"', (string) file_get_contents($this->exemplo('mapa.json')), $trocas));
        $this->assertSame(1, $trocas);
        $codigo = (new ImportarComando($this->s, $this->dizer(), dirname(self::EXEMPLOS, 2)))->rodar(["--mapa=$mapa", '--arquivo=' . $this->planilha(), '--detalhes=' . $this->novosDetalhes(), '--gravar', '--autor=zzrbac_admin']);
        $this->assertSame(Comando::FALHOU, $codigo);
        $this->assertStringContainsString('sugerir', $this->saida);
        $this->assertSame(0, $this->quantas('pessoa', "criado_em >= '2099-01-01'"));
    }

    /** The base data: a simulation leaves nothing; the 2027 round got last year's activities, and has no event yet. */
    public function testTheBaseData(): void
    {
        $r = $this->s->rodadas;
        $de2027 = $r->idDaRodada('exemplo-2027', 'presencial');
        $this->assertNull($r->rodada($de2027)['evento_id']);
        $this->assertCount(5, $r->atividades($de2027));

        $arquivo = $this->pasta . '/novo.json';
        file_put_contents($arquivo, '{"programa": "ZZEXEMPLO", "atividades": [{"codigo": "nova", "nome": "Nova"}]}');
        $this->assertSame(Comando::OK, (new CadastroBaseComando($this->s, $this->dizer()))->rodar(["--arquivo=$arquivo", '--autor=zzrbac_admin']));
        $this->assertSame(0, $this->quantas('atividade_catalogo', "codigo = 'nova'"));

        // A mistyped word is pointed at, not ignored.
        file_put_contents($arquivo, '{"programa": "ZZEXEMPLO", "atividade": []}');
        $this->assertSame(Comando::FALHOU, (new CadastroBaseComando($this->s, $this->dizer()))->rodar(["--arquivo=$arquivo", '--autor=zzrbac_admin']));
        $this->assertStringContainsString('não conheço atividade', $this->saida);
    }

    /**
     * "Não tenho" is what many people type when asked for a forum username.
     * It must not join two of them, not even with the same name. And two
     * people with the same name and the same REAL-looking username, but
     * different e-mails, may or may not be one: that waits for João.
     */
    public function testAMadeUpUsernameJoinsNobody(): void
    {
        $this->gravar($this->planilha([
            ['nome' => 'Ana Teste Silva', 'email' => 'um@exemplo.invalid', 'forum' => 'não tenho'],
            ['nome' => 'Ana Teste Silva', 'email' => 'dois@exemplo.invalid', 'forum' => 'Nao Tenho'],
            ['nome' => 'Caio Teste', 'email' => 'tres@exemplo.invalid', 'forum' => 'baja123'],
            ['nome' => 'Caio Teste', 'email' => 'quatro@exemplo.invalid', 'forum' => 'baja123'],
            ['nome' => 'Davi Outro', 'email' => 'cinco@exemplo.invalid', 'forum' => 'baja123'],
            ['nome' => 'Eva Outra', 'email' => 'seis@exemplo.invalid', 'forum' => 'baja123'],
        ]));
        $this->assertNotSame($this->quem('um@exemplo.invalid'), $this->quem('dois@exemplo.invalid'));
        $this->assertMatchesRegularExpression('/pendente\s+1\s+linhas 6/', $this->saida);
        $this->quem('cinco@exemplo.invalid');
        $this->quem('seis@exemplo.invalid'); // Two people already typed baja123: a third does not have to wait because of it.
        $this->assertNull($this->banco->valor('SELECT usuario_forum FROM pessoa WHERE pessoa_id = ?', [$this->quem('um@exemplo.invalid')]));
    }

    /**
     * Everybody is new, and Carlos wrote Ana's e-mail (they share it). The
     * simulation created Ana and undid it, so the details file points at
     * Ana's ROW, not at a code that no longer exists. João copies that to
     * the decision: it is the same person after all. It works in the real run.
     */
    public function testADecisionCanPointAtAPersonOfTheSameSpreadsheet(): void
    {
        $planilha = $this->planilha([
            ['nome' => 'Ana Teste', 'email' => 'casal@exemplo.invalid'],
            ['nome' => 'Carlos Outro', 'email' => 'casal@exemplo.invalid', 'apelido' => 'Aninha'],
        ]);
        $this->importar($planilha);
        $this->assertSame(1, preg_match('/;(L[0-9a-f]{19});pendente;.*;(L[0-9a-f]{19});/', (string) file_get_contents($this->detalhes), $p), 'The pending row points at Ana\'s.');
        $decisoes = $this->pasta . '/decisoes.csv';
        file_put_contents($decisoes, "chave;decisao\n{$p[1]};'{$p[2]}\n"); // With the ' that the details file puts before some values.
        $this->assertSame(Comando::OK, $this->gravar($planilha, "--decisoes=$decisoes"), $this->saida);
        $this->assertMatchesRegularExpression('/erro\s+0/', $this->saida);
        $this->assertSame('Aninha', $this->banco->valor('SELECT apelido FROM pessoa WHERE pessoa_id = ?', [$this->quem('casal@exemplo.invalid')]));
    }

    /** João writes "nova" on a row that was only a warning, about someone already imported. She is not created a second time. */
    public function testNovaDoesNotCreateSomeoneWhoIsAlreadyThere(): void
    {
        $planilha = $this->planilha([['nome' => 'Ana Teste', 'email' => 'ana@exemplo.invalid', 'cpf' => '12345678900']]);
        $this->gravar($planilha);
        preg_match('/(L[0-9a-f]{19})/', (string) file_get_contents($this->detalhes), $p);
        file_put_contents($this->pasta . '/decisoes.csv', "chave;decisao\n{$p[1]};nova\n");
        $this->gravar($planilha, "--decisoes={$this->pasta}/decisoes.csv");
        $this->quem('ana@exemplo.invalid');
        $this->assertSame(1, $this->quantas('pessoa', "criado_em >= '2099-01-01'"));
    }

    /**
     * The spreadsheet was corrected after the import: another rank, another
     * result, another state, other days, another order of preference. What
     * is in the system stays, because a person may have changed it since.
     * But João is told, for each one, instead of reading "nothing to do".
     */
    public function testADifferentValueIsKeptAndSaid(): void
    {
        $linha = ['nome' => 'Ana Teste', 'email' => 'ana@exemplo.invalid', 'cargo' => 'Juiz', 'relatorio' => 'Não entregue', 'selecao' => 'Não', 'd5' => '1', 'pseg' => '1'];
        $this->gravar($this->planilha([$linha]));
        $this->gravar($this->planilha([['cargo' => 'Assessor Técnico', 'relatorio' => 'Entregue', 'selecao' => 'Sim', 'd5' => '0', 'ds' => '1', 'pseg' => '2'] + $linha]));
        $this->assertMatchesRegularExpression('/aviso\s+1\s+linhas 3/', $this->saida);
        $detalhes = (string) file_get_contents($this->detalhes);
        foreach (['cargos', 'histórico', 'candidaturas', 'disponibilidades', 'preferências'] as $o) {
            $this->assertStringContainsString("foi mantido: $o.", $detalhes);
        }
        $this->assertSame('juiz', $this->s->ficha->cargoEm($this->quem('ana@exemplo.invalid'), 'ZZEXEMPLO', '2026-06-01')['codigo']);
    }

    /**
     * In last year's spreadsheet only who was selected has "Sim"; the others
     * are blank. The mapping may say what blank means. If it does not, the
     * days and preferences of that row cannot be kept, and João is told.
     */
    public function testAnEmptyCellCanHaveAMeaning(): void
    {
        $planilha = $this->planilha([['nome' => 'Ana Teste', 'email' => 'ana@exemplo.invalid', 'selecao' => '', 'd5' => '1']]);
        $this->importar($planilha);
        $this->assertMatchesRegularExpression('/aviso\s+1\s+linhas 3/', $this->saida);

        $mapa = json_decode((string) file_get_contents($this->exemplo('mapa.json')), true);
        $mapa['candidatura']['valores'][''] = 'nao_selecionado';
        file_put_contents($this->pasta . '/mapa-vazio.json', json_encode($mapa));
        $codigo = (new ImportarComando($this->s, $this->dizer(), dirname(self::EXEMPLOS, 2)))->rodar(
            ["--mapa={$this->pasta}/mapa-vazio.json", "--arquivo=$planilha", '--detalhes=' . $this->novosDetalhes(), '--gravar', '--autor=zzrbac_admin']
        );
        $this->assertSame(Comando::OK, $codigo, $this->saida);
        $this->assertSame(['nao_selecionado'], $this->banco->coluna(
            'SELECT c.estado FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id = ?',
            [$this->quem('ana@exemplo.invalid')]
        ));
    }

    /** "Sim, sou associado" and "Não sou associado" are answers. "Talvez" is not, and is pointed at. */
    public function testYesAndNoAsPeopleWriteThem(): void
    {
        $this->gravar($this->planilha([
            ['nome' => 'Ana Teste', 'email' => 'um@exemplo.invalid', 'sae' => 'Sim, sou associado'],
            ['nome' => 'Bia Teste', 'email' => 'dois@exemplo.invalid', 'sae' => 'Não sou associado'],
            ['nome' => 'Caio Teste', 'email' => 'tres@exemplo.invalid', 'sae' => 'Talvez'],
        ]));
        $this->assertEquals([1, 0, null], array_map(fn($e) => $this->banco->valor('SELECT sae_associado FROM pessoa WHERE pessoa_id = ?', [$this->quem("$e@exemplo.invalid")]), ['um', 'dois', 'tres']));
        $this->assertMatchesRegularExpression('/aviso\s+1\s+linhas 5/', $this->saida);
    }

    /**
     * The registrations an import leaves. Ana has worked, so she is approved
     * at once; José has a rank, so he is too, although he was not selected;
     * Bia and Caio only applied, so HR looks at them. Importing again
     * changes nothing. A later spreadsheet shows that Bia and Caio worked: Caio
     * is approved, but not Bia, whom HR has already refused.
     */
    public function testTheRegistrationsAnImportLeaves(): void
    {
        $this->gravar($this->planilha());
        $estados = fn() => array_column($this->banco->linhas("SELECT p.nome, c.estado FROM voluntario_cadastro c JOIN pessoa p USING (pessoa_id) WHERE c.programa_id = 'ZZEXEMPLO' ORDER BY p.nome"), 'estado', 'nome');
        $this->assertSame(['Ana Clara Exemplo' => 'aprovado', 'José Antônio Teste' => 'aprovado'], $estados());
        $this->assertSame(2, $this->quantas('voluntario_cadastro_mudanca'));
        $this->gravar($this->planilha());
        $this->assertSame(2, $this->quantas('voluntario_cadastro_mudanca'));

        $bia = ['nome' => 'Bia Teste', 'email' => 'bia@exemplo.invalid'];
        $caio = ['nome' => 'Caio Teste', 'email' => 'caio@exemplo.invalid'];
        $this->gravar($this->planilha([$bia, $caio]));
        $this->assertSame(['em_analise', 'em_analise'], array_values(array_slice($estados(), 1, 2)));
        $id = (int) $this->banco->valor("SELECT cadastro_id FROM voluntario_cadastro JOIN pessoa USING (pessoa_id) WHERE nome = 'Bia Teste'");
        $this->s->registroCadastro->mudar($id, \Baja\Voluntario\EstadoCadastro::RECUSADO, 'rh', 'teste');
        $this->gravar($this->planilha([$bia + ['a26_5' => 'SEG'], $caio + ['a26_5' => 'SEG']]));
        $this->assertSame(['Ana Clara Exemplo' => 'aprovado', 'Bia Teste' => 'recusado', 'Caio Teste' => 'aprovado', 'José Antônio Teste' => 'aprovado'], $estados());
    }
}
