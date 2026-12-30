<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR looks at who signed up (BAJAAPP-119). The made-up people:
 *
 *     Ana     junior judge     the whole of 20 March (Saturday)
 *     Bia     student          only the afternoon of 20 March, and all of 21 March
 *     Caio    no rank yet      21 March
 */
#[Group('voluntarios')]
final class AnaliseInscricoesTest extends InscricaoDbTestCase
{
    private User $gerente;
    /** @var array<string, int> */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gerente = $this->usuarioCom('gerente', 'volunteer_manager', ScopeNode::programa('ZZEXEMPLO'));
        foreach (['Ana' => ['assessor', [['2099-03-20 00:00', '2099-03-21 00:00']]], 'Bia' => ['comissario', [['2099-03-20 13:00', '2099-03-20 18:00'], ['2099-03-21 00:00', '2099-03-22 00:00']]], 'Caio' => [null, [['2099-03-21 00:00', '2099-03-22 00:00']]]] as $nome => [$cargo, $periodos]) {
            $this->ids[$nome] = $id = $this->novata("$nome Teste");
            $this->inscrever($id, ['quando' => ['periodos' => array_map(static fn(array $p) => ['inicio' => $p[0], 'fim' => $p[1]], $periodos)]]);
            if ($cargo !== null) {
                $this->s->ficha->darCargo($id, $this->s->cadastros->idDoCodigo('cargo', 'ZZEXEMPLO', $cargo), '2099-01-01', 'Teste', null);
            }
        }
    }

    /** @return string[] first names, in the order of the list */
    private function nomes(array $filtros): array
    {
        return array_map(static fn(array $i) => strtok($i['nome'], ' '), $this->s->analiseInscricoes->listar($this->campanha, $filtros, $this->gerente)->itens);
    }

    /** Everything HR needs about one person is in the list, so the page asks nothing more. */
    public function testTheList(): void
    {
        $lista = $this->s->analiseInscricoes->listar($this->campanha, [], $this->gerente);
        $this->assertSame([3, 1], [$lista->total, $lista->paginas()]);
        $bia = $lista->itens[1];
        $this->assertSame(['Bia Teste', 'enviada', self::ABERTA, 'em_analise', 'comissario'], [$bia['nome'], $bia['estado'], $bia['enviada_em'], $bia['cadastro'], $bia['cargo']['codigo']]);
        [$rodada] = $bia['rodadas'];
        $this->assertSame(['presencial', 'inscrito'], [$rodada['codigo'], $rodada['estado']]);
        $this->assertSame(['2099-03-20 13:00:00', '2099-03-21 00:00:00'], array_column($rodada['disponibilidade'], 'inicio'));
        $this->assertSame(['Projeto', 'Final'], $rodada['preferencias']);
        $this->assertNull($lista->itens[2]['cargo']);
    }

    public function testTheFilters(): void
    {
        $this->s->inscricoes->cancelar($this->campanha, $this->ids['Caio']);
        foreach ([
            [['estado' => 'enviada'], ['Ana', 'Bia']], [['estado' => 'cancelada'], ['Caio']], [['texto' => 'bia@'], ['Bia']], [['texto' => '%'], []],
            [['cargo' => 'assessor'], ['Ana']], [['cargo' => 'sem'], ['Caio']], [['cadastro' => 'em_analise'], ['Ana', 'Bia', 'Caio']], [['cadastro' => 'aprovado'], []],
            [['dia' => '2099-03-20'], ['Ana', 'Bia']], [['dia' => '2099-03-21'], ['Bia']], [['dia' => '2099-03-19'], []],
            [['rodada' => 'presencial'], ['Ana', 'Bia']], [['rodada' => 'outra'], []], [['candidatura' => 'desistiu'], ['Caio']], [['candidatura' => 'desistiu', 'dia' => '2099-03-21'], ['Caio']],
            [['rodada' => 'presencial', 'dia' => '2099-03-21', 'cargo' => 'comissario', 'texto' => ''], ['Bia']],
        ] as [$filtros, $esperadas]) {
            $this->assertSame($esperadas, $this->nomes($filtros), json_encode($filtros));
        }
        foreach ([['estado' => 'rascunho'], ['dia' => '20/03'], ['candidatura' => 'x'], ['cadastro' => 'x'], ['cpf' => '1'], ['texto' => ['a']]] as $ruim) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->nomes($ruim));
        }
    }

    /**
     * HR clicks on a header, and the whole list is sorted, not only the page
     * on the screen. Ana is a junior judge, Bia a student, which is a lower
     * rank, and Caio has no rank yet: he is at the end both ways. Caio signed
     * up a day later than the two, and Bia's registration was approved.
     */
    public function testTheOrderOfTheList(): void
    {
        $this->banco->executar('UPDATE voluntario_inscricao SET enviada_em = ? WHERE pessoa_id = ?', ['2099-01-20 10:00:00', $this->ids['Caio']]);
        $this->banco->executar("UPDATE voluntario_cadastro SET estado = 'aprovado' WHERE pessoa_id = ?", [$this->ids['Bia']]);
        $ordem = fn(string $qual): string => implode(' ', array_map(static fn(array $i) => strtok($i['nome'], ' '), $this->s->analiseInscricoes->listar($this->campanha, [], $this->gerente, ordem: $qual)->itens));
        foreach ([
            '' => 'Ana Bia Caio', 'nome' => 'Ana Bia Caio', '-nome' => 'Caio Bia Ana', 'papel' => 'Bia Ana Caio', '-papel' => 'Ana Bia Caio',
            'enviada' => 'Ana Bia Caio', '-enviada' => 'Caio Ana Bia', 'cadastro' => 'Ana Caio Bia', '-cadastro' => 'Bia Ana Caio',
        ] as $qual => $esperada) {
            $this->assertSame($esperada, $ordem((string) $qual), (string) $qual);
        }
        // What comes from the browser never gets into the query as it is.
        foreach (['cor', '--nome', '-', 'nome DESC'] as $errada) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $ordem($errada));
        }
    }

    /**
     * Saturday has Ana and Bia (only the afternoon, but she counts), Sunday
     * has Bia and Caio. Then Caio leaves and Ana is refused.
     */
    public function testTotalsByDayAndRank(): void
    {
        $ler = function (): array {
            [$r] = $this->s->analiseInscricoes->totais($this->campanha, $this->gerente);
            $curto = static fn(array $t) => [$t['pessoas'], array_column($t['por_cargo'], 'pessoas', 'codigo')];
            return [$curto($r), ...array_map($curto, array_column($r['dias'], null, 'dia'))];
        };
        $this->assertSame([
            [3, ['comissario' => 1, 'assessor' => 1, '' => 1]],
            '2099-03-18' => [0, []], '2099-03-19' => [0, []],
            '2099-03-20' => [2, ['comissario' => 1, 'assessor' => 1]],
            '2099-03-21' => [2, ['comissario' => 1, '' => 1]],
        ], $ler());
        $this->s->inscricoes->cancelar($this->campanha, $this->ids['Caio']);
        $this->s->candidaturas->mudar($this->candidatura($this->ids['Ana']), EstadoCandidatura::RECUSADO, 'rh', 'Teste', $this->user('rh'));
        $this->assertSame([[1, ['comissario' => 1]], [1, ['comissario' => 1]]], [$ler()[0], $ler()['2099-03-20']]);
    }

    /** Ana signed up with two accounts, and HR joined them. She is one person in the list and in the totals. */
    public function testJoinedRecordsCountOnce(): void
    {
        $outra = $this->novata('Ana Teste');
        $this->inscrever($outra);
        $this->assertSame(4, $this->s->analiseInscricoes->listar($this->campanha, [], $this->gerente)->total);
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$this->ids['Ana'], $outra]);
        $this->assertSame(3, $this->s->analiseInscricoes->listar($this->campanha, [], $rh)->total);
        $this->assertCount(1, $this->s->analiseInscricoes->listar($this->campanha, ['texto' => 'Ana'], $rh)->itens[0]['rodadas']);
        $this->assertSame(3, $this->s->analiseInscricoes->totais($this->campanha, $rh)[0]['pessoas']);
        $this->assertSame(3, $this->s->analiseInscricoes->resumo($this->campanha, $rh)['inscritas']);
    }

    /**
     * Duda is known from the past and was invited. Eva began and did not
     * send. Fabio is only here because a report round was imported. The queue
     * has not been sent for an hour, which HR has to notice.
     */
    public function testTheCampaignInNumbers(): void
    {
        $this->s->inscricoes->cancelar($this->campanha, $this->ids['Caio']);
        $this->s->inscricoes->salvarRascunho($this->campanha, $this->novata('Eva Teste'), [], null);
        $this->s->candidaturas->importar($this->pessoa('Fabio Teste'), $this->rodada, EstadoCandidatura::INSCRITO, null);
        $duda = $this->pessoa('Duda Teste');
        $this->s->pessoas->adicionarEmail($duda, 'duda@exemplo.invalid');
        $this->s->candidaturas->importar($duda, $this->s->rodadas->idDaRodada('exemplo-2098', 'presencial'), EstadoCandidatura::NAO_SELECIONADO, null);
        $this->s->convites->convidar($this->campanha, true);

        $r = $this->s->analiseInscricoes->resumo($this->campanha, $this->gerente);
        $this->assertSame([1, 2, 1, 1, 1], [$r['convidadas'], $r['inscritas'], $r['canceladas'], $r['em_rascunho'], $r['so_importadas']]);
        $this->assertSame(['pendente' => 1], $r['emails']['convite']);
        // HR counts Eva, but does not read what she has not sent.
        $this->assertSame(['Ana', 'Bia', 'Caio', 'Fabio'], $this->nomes([]));
        $fila = $this->s->analiseInscricoes->resumo($this->campanha, $this->gerente)['fila'];
        $this->assertSame(['pendente' => $this->quantas('voluntario_email'), 'servico' => ['situacao' => 'parado', 'desde' => null]], $fila, 'the service that sends was never started here');
        $this->enviarFila();
        $r = $this->s->analiseInscricoes->resumo($this->campanha, $this->gerente);
        $this->assertSame([['enviado' => 1], 0], [$r['emails']['convite'], $r['fila']['pendente']]);
    }

    /** Only who manages volunteers of this program. A campaign that does not exist gets the same answer. */
    public function testWhoMaySee(): void
    {
        $outro = $this->usuarioCom('outro', 'volunteer_manager', ScopeNode::programa('AERO'));
        $a = $this->s->analiseInscricoes;
        foreach ([$a->listar(...), fn(int $c, array $f, User $u) => $a->totais($c, $u), fn(int $c, array $f, User $u) => $a->resumo($c, $u)] as $ver) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $ver($this->campanha, [], $outro));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $ver(999999999, [], $this->gerente));
        }
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $a->campanhas('ZZEXEMPLO', $outro));
        $this->assertContains('exemplo-2099', array_column($a->campanhas('ZZEXEMPLO', $this->gerente), 'codigo'));
    }

    /** 60 people are two pages, and a page costs the same number of queries as a short list. */
    public function testPages(): void
    {
        $consultas = function (): int {
            $ler = fn() => (int) $this->banco->linha("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
            $antes = $ler();
            $this->nomes([]);
            return $ler() - $antes;
        };
        $this->nomes([]); // The first one also reads the permissions.
        $poucas = $consultas();
        for ($i = 1; $i <= 57; $i++) {
            $inscricao = $this->banco->inserir('voluntario_inscricao', ['campanha_id' => $this->campanha, 'pessoa_id' => $this->pessoa("Pessoa $i"), 'estado' => 'enviada', 'origem' => 'inscricao', 'enviada_em' => self::ABERTA, 'criado_em' => self::ABERTA]);
            $this->s->candidaturas->inscrever($inscricao, $this->rodada);
        }
        $this->assertSame($poucas, $consultas());
        $segunda = $this->s->analiseInscricoes->listar($this->campanha, [], $this->gerente, 2);
        $this->assertSame([60, 2, 10], [$segunda->total, $segunda->paginas(), count($segunda->itens)]);
        // Sorted the other way round, the first page has the last names of all 60, and not those that were on it.
        $this->assertSame('Pessoa 9', $this->s->analiseInscricoes->listar($this->campanha, [], $this->gerente, ordem: '-nome')->itens[0]['nome']);
        // 57 have no rank, so they are equal. Still nobody is on two pages.
        $duas = array_merge(...array_map(fn(int $p) => array_column($this->s->analiseInscricoes->listar($this->campanha, [], $this->gerente, $p, 'papel')->itens, 'inscricao_id'), [1, 2]));
        $this->assertCount(60, array_unique($duas));
    }

    /**
     * For the spreadsheet, HR needs how to reach everybody in the list it is
     * looking at, of all its pages. One line in the log for each person says
     * who read, when and why. The numbers are personal, so the list itself
     * does not have them.
     */
    public function testContactsForTheSpreadsheet(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio] = $this->ids;
        // Bia has a second record, joined to hers, with one more address. Caio left no phone.
        $outra = $this->s->pessoas->criar(['nome' => 'Bia Teste', 'telefone' => '11 90000-0000'], 'importacao');
        $this->s->pessoas->adicionarEmail($outra, 'antigo@exemplo.invalid');
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$bia, $outra]);
        $this->banco->executar('UPDATE pessoa SET telefone = NULL WHERE pessoa_id = ?', [$caio]);

        $lidos = $this->s->analiseInscricoes->contatos($this->campanha, ['dia' => '2099-03-21'], $this->gerente, 'Planilha de inscritos');
        $this->assertSame([$bia => ['email' => 'bia@exemplo.invalid', 'telefone' => '+5511911111111'], $caio => ['email' => 'caio@exemplo.invalid', 'telefone' => null]], $lidos);
        $this->assertSame([
            [$bia, 'contato', 'Planilha de inscritos', $this->gerente->getUserId(), self::ABERTA], [$caio, 'contato', 'Planilha de inscritos', $this->gerente->getUserId(), self::ABERTA],
        ], array_map('array_values', $this->banco->linhas('SELECT pessoa_id, tipo, finalidade, autor_id, criado_em FROM pessoa_acesso_restrito ORDER BY pessoa_id')));
        foreach ($lidos as $id => $contato) {
            $this->assertSame([$this->s->pessoas->emailPrincipal($id)['email'], $this->s->pessoas->dados($id)['telefone']], array_values($contato), 'the same as on the page of one person');
        }

        $this->assertCount(3, $this->s->analiseInscricoes->contatos($this->campanha, [], $this->gerente, 'Planilha'));
        $this->assertSame([], $this->s->analiseInscricoes->contatos($this->campanha, ['texto' => 'zzz'], $this->gerente, 'Planilha'));
        $antes = $this->quantas('pessoa_acesso_restrito');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->analiseInscricoes->contatos($this->campanha, [], $this->gerente, ' '));
        $outro = $this->usuarioCom('outro', 'volunteer_manager', ScopeNode::programa('AERO'));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->analiseInscricoes->contatos($this->campanha, [], $outro, 'Planilha'));
        $this->assertSame($antes, $this->quantas('pessoa_acesso_restrito'));
        $this->assertStringNotContainsString('exemplo.invalid', json_encode($this->s->analiseInscricoes->listar($this->campanha, [], $this->gerente)->itens));
    }

    /** The log of a long list is written in parts, and still has everybody, once. */
    public function testContactsOfALongList(): void
    {
        $this->banco->executar("INSERT INTO pessoa (codigo, nome, origem, criado_em) WITH RECURSIVE n AS (SELECT 1 AS i UNION ALL SELECT i + 1 FROM n WHERE i < 700) SELECT CONCAT('zz', LPAD(i, 20, '0')), CONCAT('Pessoa ', i), 'manual', ? FROM n", [self::ABERTA]);
        $this->banco->executar("INSERT INTO voluntario_inscricao (campanha_id, pessoa_id, estado, origem, enviada_em, criado_em) SELECT ?, pessoa_id, 'enviada', 'inscricao', ?, ? FROM pessoa WHERE nome LIKE 'Pessoa %'", [$this->campanha, self::ABERTA, self::ABERTA]);
        $this->assertCount(703, $this->s->analiseInscricoes->contatos($this->campanha, [], $this->gerente, 'Planilha'));
        $this->assertSame([703, 703], [$this->quantas('pessoa_acesso_restrito'), (int) $this->banco->valor('SELECT COUNT(DISTINCT pessoa_id) FROM pessoa_acesso_restrito')]);
    }

    /** One person's sign-ups, for HR's page about them: internal states, whether there is a sensitive answer but not which, and no draft. */
    public function testTheSignUpsOfOnePerson(): void
    {
        $bia = $this->ids['Bia'];
        $a = $this->s->analiseInscricoes;
        $this->s->candidaturas->importar($bia, $this->s->rodadas->idDaRodada('exemplo-2098', 'presencial'), EstadoCandidatura::NAO_SELECIONADO, null);
        $lista = $a->daPessoa($bia, 'ZZEXEMPLO', $this->gerente);
        $porNome = array_column($lista, null, 'campanha_id');
        $this->assertCount(2, $lista);
        $this->assertSame(['enviada', self::ABERTA, false, [['candidatura_id' => $this->candidatura($bia), 'codigo' => 'presencial', 'nome' => 'Competição', 'estado' => 'inscrito', 'falta_publicar' => false]]], array_values(array_slice($porNome[$this->campanha], 3)));
        $this->assertGreaterThan($lista[1]['campanha_id'], $lista[0]['campanha_id'], 'the newest first');
        $this->assertContains('nao_selecionado', array_merge(...array_map(static fn(array $i) => array_column($i['rodadas'], 'estado'), $lista)));
        $this->assertNotContains(true, array_merge(...array_map(static fn(array $i) => array_column($i['rodadas'], 'falta_publicar'), $lista)), 'last season is over, although nobody pressed "Publicar" here');

        $eva = $this->novata('Eva Teste');
        $this->s->inscricoes->salvarRascunho($this->campanha, $eva, [], null);
        $this->assertSame([], $a->daPessoa($eva, 'ZZEXEMPLO', $this->gerente));
        $outro = $this->usuarioCom('outro', 'volunteer_manager', ScopeNode::programa('AERO'));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $a->daPessoa($bia, 'ZZEXEMPLO', $outro));
        $this->assertSame([], $a->daPessoa($bia, 'AERO', $outro), 'a program only sees its own');
    }
}
