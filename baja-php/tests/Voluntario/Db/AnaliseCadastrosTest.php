<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Api\App\Hr\RegistrationView;
use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\AnaliseCadastros;
use Baja\Voluntario\EstadoCadastro;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR and the registrations (BAJAAPP-119).
 *
 * HR here is a made-up user with the role "RH de voluntários" on the tests'
 * program. The ranks are the example's: Comissário is the first one of a
 * student, Assessor Técnico of a graduate, and Juiz comes later.
 */
#[Group('voluntarios')]
final class AnaliseCadastrosTest extends InscricaoDbTestCase
{
    private User $rh;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
    }

    private function cargo(string $codigo): int
    {
        return $this->s->cadastros->idDoCodigo('cargo', 'ZZEXEMPLO', $codigo);
    }

    private function cargoDe(int $pessoa): ?string
    {
        return $this->s->ficha->cargoEm($pessoa, 'ZZEXEMPLO', $this->clock->now()->format('Y-m-d'))['codigo'] ?? null;
    }

    /** Somebody who asked to be a volunteer. $mudar as in cartoes(). @return array{0: int, 1: int} the person and the registration */
    private function cadastrada(string $nome, array $mudar = []): array
    {
        $pessoa = $this->novata($nome);
        $this->pedirParaSer($pessoa, $mudar);
        return [$pessoa, (int) $this->cadastroDe($pessoa)['cadastro_id']];
    }

    /** @return string[] the names in the list, in order */
    private function nomes(array $filtros = [], ?User $leitor = null): array
    {
        return array_column($this->s->analiseCadastros->listar('ZZEXEMPLO', $filtros, $leitor ?? $this->rh)->itens, 'nome');
    }

    /**
     * HR chooses the order of the list. Four people, made so that every order
     * is different. Caio only came in an old spreadsheet, so he has no date and
     * is always at the end of that order. Duda has no rank, the same.
     */
    public function testTheOrderOfTheList(): void
    {
        [, $bia] = $this->cadastrada('Bia Teste', ['equipes' => ['tem_vinculo' => true, 'texto' => 'Oriento uma']]);
        $this->clock->moveTo('2099-01-11 10:00:00');
        [, $ana] = $this->cadastrada('Ana Teste', ['identificacao' => ['cpf' => self::cpf('123123123')]]);
        $this->clock->moveTo('2099-01-12 10:00:00');
        [, $duda] = $this->cadastrada('Duda Teste');
        $caio = $this->pessoa('Caio Teste');
        $this->s->registroCadastro->completarImportados('ZZEXEMPLO', [$caio], null); // Waits for HR: the spreadsheet had no rank for him.
        $this->s->analiseCadastros->aprovar($ana, $this->cargo('juiz'), $this->rh);
        $this->s->analiseCadastros->aprovar($bia, $this->cargo('comissario'), $this->rh, semCpf: true);
        $this->s->analiseCadastros->pedirInformacao($duda, 'Falta algo', $this->rh);
        $this->s->ficha->darCargo($caio, $this->cargo('assessor'), '2099-01-01', 'Veio da planilha', null);

        $ordem = function (string $qual): string {
            $itens = $this->s->analiseCadastros->listar('ZZEXEMPLO', [], $this->rh, ordem: $qual)->itens;
            return implode(' ', array_map(static fn(array $i) => strtok($i['nome'], ' '), $itens));
        };
        $this->assertSame([
            '' => 'Bia Ana Duda Caio', 'nome' => 'Ana Bia Caio Duda', '-nome' => 'Duda Caio Bia Ana', 'enviado' => 'Bia Ana Duda Caio', '-enviado' => 'Duda Ana Bia Caio',
            'cargo' => 'Bia Caio Ana Duda', '-cargo' => 'Ana Caio Bia Duda', 'estado' => 'Caio Duda Ana Bia', '-estado' => 'Ana Bia Duda Caio',
        ], array_combine($quais = ['', 'nome', '-nome', 'enviado', '-enviado', 'cargo', '-cargo', 'estado', '-estado'], array_map($ordem, $quais)));
        foreach (['cor', '--nome', '-', 'nome DESC', 'cadastro_id'] as $errada) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $ordem($errada));
        }
    }

    /**
     * "A conferir" is how many things HR has to look at before approving. The
     * page shows them one by one (RegistrationView::toCheck), so the number
     * must be the same: here it is compared for people with nothing, one,
     * two and three things.
     */
    public function testHowManyThingsToCheck(): void
    {
        $this->cadastrada('Ana Teste', ['identificacao' => ['cpf' => self::cpf('123123123')]]);
        $this->cadastrada('Bia Teste', ['identificacao' => ['cpf' => self::cpf('321321321')], 'equipes' => ['tem_vinculo' => true, 'texto' => 'Oriento uma']]);
        $this->cadastrada('Caio Teste', ['equipes' => ['tem_vinculo' => true, 'texto' => 'Oriento uma']]);
        $this->s->registroCadastro->completarImportados('ZZEXEMPLO', [$this->pessoa('Duda Teste')], null);
        $lista = fn(string $ordem): array => $this->s->analiseCadastros->listar('ZZEXEMPLO', [], $this->rh, ordem: $ordem)->itens;
        $itens = $lista('a_conferir');
        $this->assertSame(['Ana Teste' => 0, 'Bia Teste' => 1, 'Caio Teste' => 2, 'Duda Teste' => 3], array_column($itens, 'a_conferir', 'nome'));
        $this->assertSame(array_reverse(array_column($itens, 'nome')), array_column($lista('-a_conferir'), 'nome'));
        foreach ($itens as $i) {
            $this->assertCount($i['a_conferir'], RegistrationView::toCheck($i, false), $i['nome']);
        }
        // With no first rank for a graduate, there is nothing to suggest to Ana: one more thing.
        $this->banco->executar("UPDATE cargo SET inicial_para = NULL WHERE programa_id = 'ZZEXEMPLO' AND inicial_para = 'formado'");
        $itens = $lista('nome');
        $this->assertSame([1, ['no_rank']], [$itens[0]['a_conferir'], RegistrationView::toCheck($itens[0], false)]);
    }

    /** Six people with the same name on the same day: with any order, two pages of the list never show one of them twice, because the number of the registration decides. */
    public function testEqualOnesHaveAFixedOrder(): void
    {
        $ids = array_map(fn(int $i): int => $this->cadastrada('Ana Teste')[1], range(1, 6));
        foreach (['', ...array_keys(AnaliseCadastros::ORDENS), '-nome', '-cargo'] as $ordem) {
            $this->assertSame($ids, array_column($this->s->analiseCadastros->listar('ZZEXEMPLO', [], $this->rh, ordem: $ordem)->itens, 'cadastro_id'), $ordem);
        }
    }

    /**
     * Ana graduated, so Assessor Técnico is suggested. HR accepts. She gets
     * the rank from that day, and an e-mail that says only that there is
     * news. Who, when and why stay written down.
     */
    public function testApproving(): void
    {
        [$ana, $id] = $this->cadastrada('Ana Teste', ['identificacao' => ['cpf' => self::cpf('123123123')]]);
        $ficha = $this->s->analiseCadastros->ler($id, $this->rh);
        $this->assertSame(['assessor', true, 'informado', null], [$ficha['cargo_sugerido']['codigo'], $ficha['formado'], $ficha['cpf'], $ficha['cargo']]);
        $this->assertStringNotContainsString(self::cpf('123123123'), json_encode($ficha));

        $this->s->analiseCadastros->aprovar($id, $ficha['cargo_sugerido']['cargo_id'], $this->rh, motivo: 'Conferi com o comitê');
        $this->assertSame('assessor', $this->cargoDe($ana));
        $this->assertSame(['enviado' => 1], $this->enviarFila());
        $this->assertSame('Novidade no seu cadastro de voluntário', $this->carteiro->enviados[0]['assunto']);
        $this->assertStringNotContainsString('comitê', $this->carteiro->enviados[0]['corpo']);
        $ultima = $this->s->analiseCadastros->ler($id, $this->rh)['mudancas'][1];
        $this->assertSame(['em_analise', 'aprovado', 'rh', 'Conferi com o comitê', null, 'zzrbac_rh', '2099-01-10 10:00:00'], array_values($ultima));
    }

    /** No rank, a rank of another program, or one no longer used: refused, and nothing is approved by halves. */
    public function testApprovingNeedsARank(): void
    {
        [$ana, $id] = $this->cadastrada('Ana Teste');
        $deOutro = $this->s->cadastros->salvar('cargo', 'AERO', 'zz-piloto', ['nome' => 'Piloto'], null);
        $parado = $this->s->cadastros->salvar('cargo', 'ZZEXEMPLO', 'antigo', ['nome' => 'Antigo', 'ativo' => 0], null);
        foreach ([null, $deOutro, $parado, 999999999] as $cargo) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->analiseCadastros->aprovar($id, $cargo, $this->rh, semCpf: true));
        }
        $this->assertSame(['em_analise', null], [$this->cadastroDe($ana)['estado'], $this->cargoDe($ana)]);
        $this->assertSame([], $this->enviarFila());

        // Somebody who already has one keeps it.
        $this->s->ficha->darCargo($ana, $this->cargo('juiz'), '2099-01-01', 'Já era', null);
        $this->s->analiseCadastros->aprovar($id, null, $this->rh, semCpf: true);
        $this->assertSame('juiz', $this->cargoDe($ana));
    }

    /** A foreigner without a CPF: HR has to say that it knows. */
    public function testApprovingSomebodyWithoutACpf(): void
    {
        [, $id] = $this->cadastrada('Ana Teste');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->analiseCadastros->aprovar($id, $this->cargo('assessor'), $this->rh));
        $this->s->analiseCadastros->aprovar($id, $this->cargo('assessor'), $this->rh, semCpf: true);
        $this->assertSame('nao_tem', $this->s->analiseCadastros->ler($id, $this->rh)['cpf']);
    }

    /**
     * Caio and Bia typed the same CPF: one of them made a mistake. HR sees the
     * two together, and may approve Caio without waiting for it.
     */
    public function testTheApprovalDoesNotWaitForANumberThatTwoPeopleTyped(): void
    {
        $this->s->cpf->guardar($this->pessoa('Bia Teste'), self::cpf('123123123'), 'manual');
        [$caio, $id] = $this->cadastrada('Caio Teste', ['identificacao' => ['cpf' => self::cpf('123123123')]]);
        $ficha = $this->s->analiseCadastros->ler($id, $this->rh);
        $this->assertSame(['informado', 1], [$ficha['cpf'], $ficha['duplicatas']['de_outros'] + count($ficha['duplicatas']['pares'])]);
        $this->s->analiseCadastros->aprovar($id, $this->cargo('assessor'), $this->rh);
        $this->assertSame('aprovado', $this->cadastroDe($caio)['estado']);
    }

    /**
     * Caio types the CPF that HR checked with Bia: a typing mistake, or a
     * second record of his own. His page says nothing (PerfilTest). HR sees
     * the conflict, and cannot approve him until he types his own.
     */
    public function testACpfThatIsOnAnotherRecord(): void
    {
        $bia = $this->pessoa('Bia Teste');
        $this->s->cpf->guardar($bia, self::cpf('123123123'), 'manual');
        $this->s->cpf->conferirIdentidade($bia, 'gov.br', $this->rh->getUserId());
        [$caio, $id] = $this->cadastrada('Caio Teste', ['identificacao' => ['cpf' => self::cpf('123123123')]]);
        $ficha = $this->s->analiseCadastros->ler($id, $this->rh);
        $this->assertSame(['em_conflito', 1], [$ficha['cpf'], $ficha['duplicatas']['de_outros'] + count($ficha['duplicatas']['pares'])]);
        foreach ([true, false] as $semCpf) {
            $this->recusa(Recusado::EM_USO, fn() => $this->s->analiseCadastros->aprovar($id, $this->cargo('assessor'), $this->rh, semCpf: $semCpf));
        }

        $this->salvarCartao($caio, 'identificacao', ['cpf' => self::cpf('231231231')]);
        $this->s->analiseCadastros->aprovar($id, $this->cargo('assessor'), $this->rh);
        $this->assertSame('aprovado', $this->cadastroDe($caio)['estado']);
    }

    /**
     * aprovar() reads the CPF's state of one person, and the list reads
     * everybody's. If the two ever differed, HR would see "sem CPF" in the
     * list and be told something else when approving. So here is somebody in
     * every state, and in the cases where a state is easy to get wrong:
     *
     *     Duda   has a CPF, then typed Bia's           em_conflito
     *     Edu    the same, and HR said "two people"    informado: his own is still there
     *     Fabi   typed one that is on an old record,
     *            which was then joined to Gil's        em_conflito, with Gil
     *     Hugo   the CPF is on his own old record      informado
     *     Mia    typed Otto's, and then HR checked
     *            it with Otto                          de_novo: approved without waiting
     */
    public function testTheListAndTheApprovalAgreeAboutTheCpf(): void
    {
        [$deBia, $deGil] = [self::cpf('123123123'), self::cpf('321321321')];
        [$bia, $velhaDeGil, $otto] = [$this->pessoa('Bia Teste'), $this->pessoa('Gil Antigo'), $this->pessoa('Otto Teste')];
        $this->s->cpf->guardar($bia, $deBia, 'manual');
        $this->s->cpf->guardar($velhaDeGil, $deGil, 'manual');
        $this->s->cpf->guardar($otto, self::cpf('777888999'), 'manual');
        foreach ([$bia, $velhaDeGil] as $pessoa) {
            $this->s->cpf->conferirIdentidade($pessoa, 'gov.br', $this->rh->getUserId());
        }
        $com = fn(string $cpf) => ['identificacao' => ['cpf' => $cpf]];
        $ids = [];
        [, $ids['Ana']] = $this->cadastrada('Ana Teste', $com(self::cpf('111222333')));
        [, $ids['Nina']] = $this->cadastrada('Nina Teste');
        [, $ids['Caio']] = $this->cadastrada('Caio Teste', $com($deBia));
        [$duda, $ids['Duda']] = $this->cadastrada('Duda Teste', $com(self::cpf('222333444')));
        [$edu, $ids['Edu']] = $this->cadastrada('Edu Teste', $com(self::cpf('333444555')));
        foreach ([$duda, $edu] as $pessoa) {
            $this->salvarCartao($pessoa, 'identificacao', ['cpf' => $deBia]);
        }
        $this->banco->executar("UPDATE pessoa_duplicata SET decisao = 'diferente' WHERE ? IN (pessoa_a_id, pessoa_b_id)", [$edu]);
        [$fabi, $ids['Fabi']] = $this->cadastrada('Fabi Teste', $com(self::cpf('444555666')));
        $this->salvarCartao($fabi, 'identificacao', ['cpf' => $deGil]);
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$this->pessoa('Gil Teste'), $velhaDeGil]);
        [$hugo, $ids['Hugo']] = $this->cadastrada('Hugo Teste');
        $velhoDeHugo = $this->pessoa('Hugo Antigo');
        $this->s->cpf->guardar($velhoDeHugo, self::cpf('555666777'), 'importacao');
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$hugo, $velhoDeHugo]);
        $ids['Iara'] = $this->s->registroCadastro->criar('ZZEXEMPLO', $this->pessoa('Iara Teste'), EstadoCadastro::EM_ANALISE, 'importacao');
        [$leo, $ids['Leo']] = $this->cadastrada('Leo Teste');
        self::usarChave(null); // The server lost its encryption key, and Leo's CPF cannot be stored.
        $this->novaRequisicao();
        $this->salvarCartao($leo, 'identificacao', ['cpf' => self::cpf('666777888')]);
        self::usarChave('a');
        $this->novaRequisicao();

        [, $ids['Mia']] = $this->cadastrada('Mia Teste', $com(self::cpf('777888999')));
        $this->s->cpf->conferirIdentidade($otto, 'gov.br', $this->rh->getUserId());

        $a = $this->s->analiseCadastros;
        $lista = array_column($a->listar('ZZEXEMPLO', [], $this->rh)->itens, null, 'cadastro_id');
        $esperados = [
            'Ana' => 'informado', 'Nina' => 'nao_tem', 'Caio' => 'em_conflito', 'Duda' => 'em_conflito', 'Edu' => 'informado',
            'Fabi' => 'em_conflito', 'Hugo' => 'informado', 'Iara' => 'nao_informado', 'Leo' => 'nao_guardado', 'Mia' => 'de_novo',
        ];
        $this->assertEqualsCanonicalizing($a::CPF, array_values(array_unique($esperados)), 'every state is here');
        $soDela = new \ReflectionMethod($a, 'estadoDoCpf');
        foreach ($esperados as $nome => $estado) {
            $naLista = $lista[$ids[$nome]];
            $this->assertSame($estado, $naLista['cpf'], "$nome, in the list");
            $this->assertSame($estado, $soDela->invoke($a, $this->s->pessoas->registros($naLista['pessoa_id'])), "$nome, alone");
            $this->assertSame($naLista, $a->item($ids[$nome], $this->rh), "$nome: item() is the line of the list");
            $aprovar = fn() => $a->aprovar($ids[$nome], $this->cargo('assessor'), $this->rh);
            match ($estado) {
                'informado', 'de_novo' => $aprovar(),
                'em_conflito' => $this->recusa(Recusado::EM_USO, $aprovar),
                default => $this->recusa(Recusado::VALOR_INVALIDO, $aprovar),
            };
            $this->assertSame(in_array($estado, ['informado', 'de_novo'], true) ? 'aprovado' : 'em_analise', $a->item($ids[$nome], $this->rh)['estado'], $nome);
        }
    }

    /**
     * HR approves a page of 50 at once, so approving one person must not
     * read everybody. MySQL counts the rows it reads ("Handler_read_..."):
     * with 100 more people in the program, about as many as before.
     */
    public function testDecidingAboutOnePersonDoesNotReadEverybody(): void
    {
        $a = $this->s->analiseCadastros;
        $lidas = function (callable $acao): int {
            $conta = fn() => array_sum(array_column($this->banco->linhas("SHOW SESSION STATUS LIKE 'Handler_read%'"), 'Value'));
            $antes = $conta();
            $acao();
            return $conta() - $antes;
        };
        $umaPessoa = function (string $nome) use ($a, $lidas): array {
            [, $id] = $this->cadastrada($nome);
            return [$lidas(fn() => $a->item($id, $this->rh)), $lidas(fn() => $a->aprovar($id, $this->cargo('assessor'), $this->rh, semCpf: true))];
        };
        $umaPessoa('Ana Teste'); // The permissions are read once per request.
        $antes = $umaPessoa('Bia Teste');
        foreach (range(1, 100) as $n) {
            $this->s->registroCadastro->criar('ZZEXEMPLO', $this->pessoa(sprintf('Pessoa %03d', $n)), EstadoCadastro::EM_ANALISE, 'importacao');
        }
        $depois = $umaPessoa('Caio Teste');
        foreach (['item', 'aprovar'] as $i => $qual) {
            $this->assertLessThan($antes[$i] + 100, $depois[$i], "$qual: {$antes[$i]} rows read with few people");
        }
    }

    /**
     * Who may do what. A manager sees and prepares, and does not decide.
     * Somebody of another program sees nothing, and is told the same as for
     * a registration that does not exist.
     */
    public function testWhoMayDoWhat(): void
    {
        [$ana, $id] = $this->cadastrada('Ana Teste');
        $cargo = $this->cargo('assessor');
        $ver = [fn(User $u) => $this->s->analiseCadastros->listar('ZZEXEMPLO', [], $u), fn(User $u) => $this->s->analiseCadastros->ler($id, $u), fn(User $u) => $this->s->analiseCadastros->item($id, $u), fn(User $u) => $this->s->analiseCadastros->promocoesSugeridas('ZZEXEMPLO', $u)];
        $decidir = [
            fn(User $u) => $this->s->analiseCadastros->pedirInformacao($id, 'x', $u), fn(User $u) => $this->s->analiseCadastros->aprovar($id, $cargo, $u, semCpf: true),
            fn(User $u) => $this->s->analiseCadastros->recusar($id, 'x', 'x', $u), fn(User $u) => $this->s->analiseCadastros->reabrir($id, 'x', $u), fn(User $u) => $this->s->analiseCadastros->promover($ana, $cargo, 'x', $u),
        ];
        foreach (['volunteer_manager', 'program_manager'] as $papel) {
            $gerente = $this->usuarioCom($papel, $papel, ScopeNode::programa('ZZEXEMPLO'));
            array_map(static fn(callable $f) => $f($gerente), $ver);
            foreach ($decidir as $f) {
                $this->recusa(Recusado::SEM_PERMISSAO, fn() => $f($gerente));
            }
        }
        // SAE's staff see the registrations and decide nothing. The suggested promotions are work for HR, not something to consult.
        $consulta = $this->usuarioCom('consulta', 'volunteer_reader', ScopeNode::programa('ZZEXEMPLO'));
        array_map(static fn(callable $f) => $f($consulta), array_slice($ver, 0, 3));
        foreach ([$ver[3], ...$decidir] as $f) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $f($consulta));
        }
        $deFora = $this->usuarioCom('fora', 'volunteer_hr', ScopeNode::programa('AERO'));
        foreach ([...$ver, ...$decidir] as $f) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $f($deFora));
        }
        $alheio = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->analiseCadastros->ler($id, $deFora));
        $inexistente = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->analiseCadastros->ler(999999999, $this->rh));
        $this->assertSame($inexistente->getMessage(), $alheio->getMessage());
        $this->assertSame('em_analise', $this->cadastroDe($ana)['estado']);
    }

    /** Refusing needs both texts. Everything said and done is in the history of the registration, with who and when. */
    public function testRefusingAndReopening(): void
    {
        [, $id] = $this->cadastrada('Ana Teste');
        foreach ([['', 'Texto'], ['Motivo', ' ']] as [$motivo, $mensagem]) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->analiseCadastros->recusar($id, $motivo, $mensagem, $this->rh));
        }
        $this->recusa(Recusado::ESTADO, fn() => $this->s->analiseCadastros->reabrir($id, 'Nada a reabrir', $this->rh));
        $this->s->analiseCadastros->recusar($id, 'Interno', 'Para a pessoa', $this->rh);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->analiseCadastros->recusar($id, 'Outra vez', 'Outra vez', $this->rh));
        $this->esvaziarFila();
        $this->clock->moveTo('2099-01-11 10:00:00');
        $this->s->analiseCadastros->reabrir($id, 'Engano', $this->rh);
        $this->assertSame([], $this->enviarFila(), 'nothing for the person to read yet');
        $this->assertSame([
            [null, 'em_analise', 'inscricao', null, null, null, '2099-01-10 10:00:00'],
            ['em_analise', 'recusado', 'rh', 'Interno', 'Para a pessoa', 'zzrbac_rh', '2099-01-10 10:00:00'],
            ['recusado', 'em_analise', 'rh', 'Engano', null, 'zzrbac_rh', '2099-01-11 10:00:00'],
        ], array_map('array_values', $this->s->analiseCadastros->ler($id, $this->rh)['mudancas']));
    }

    /**
     * The list, filtered. Who sent first comes first, and whoever only an
     * import put there comes last. Somebody who only ticked
     * "Nunca participei", and never asked, is not HR's business yet.
     */
    public function testTheListAndItsFilters(): void
    {
        [$ana, $idAna] = $this->cadastrada('Ana Teste', ['identificacao' => ['cpf' => self::cpf('123123123')]]);
        $this->clock->moveTo('2099-01-09 10:00:00');
        [$zeca] = $this->cadastrada('Zeca Teste');
        $this->s->pessoas->definir($zeca, ['nome' => 'Zeca 100% Teste']); // As an import may bring it: "%" has a meaning of its own in a search.
        $antiga = $this->pessoa('Bia Teste');
        $this->s->pessoas->adicionarEmail($antiga, 'bia.antiga@exemplo.invalid');
        $this->s->registroCadastro->criar('ZZEXEMPLO', $antiga, EstadoCadastro::EM_ANALISE, 'importacao');
        $this->s->historicoProprio->nuncaParticipei($this->novata('Rascunho Teste'), 'ZZEXEMPLO', true);
        $this->s->analiseCadastros->aprovar($idAna, $this->cargo('assessor'), $this->rh);
        $this->s->cpf->conferirIdentidade($ana, 'gov.br', $this->rh->getUserId());

        $this->assertSame(['Zeca 100% Teste', 'Ana Teste', 'Bia Teste'], $this->nomes());
        foreach ([
            [['estado' => 'aprovado'], ['Ana Teste']], [['estado' => 'em_analise'], ['Zeca 100% Teste', 'Bia Teste']], [['estado' => 'recusado'], []],
            [['texto' => 'BIA.antiga'], ['Bia Teste']], [['texto' => 'ána'], ['Ana Teste']], [['texto' => '0%'], ['Zeca 100% Teste']], [['texto' => '%'], ['Zeca 100% Teste']],
            [['cargo' => 'assessor'], ['Ana Teste']], [['cargo' => 'sem'], ['Zeca 100% Teste', 'Bia Teste']],
            [['identidade' => 'conferida'], ['Ana Teste']], [['identidade' => 'nao_conferida', 'estado' => ''], ['Zeca 100% Teste', 'Bia Teste']],
            [['cpf' => 'informado'], ['Ana Teste']], [['cpf' => 'nao_tem'], ['Zeca 100% Teste']], [['cpf' => 'nao_informado'], ['Bia Teste']],
        ] as [$filtros, $esperados]) {
            $this->assertSame($esperados, $this->nomes($filtros), json_encode($filtros));
        }
        foreach ([['estado' => 'feliz'], ['idade' => '30'], ['cpf' => self::cpf('123123123')], ['texto' => ['x']]] as $errado) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->nomes($errado));
        }
    }

    /** Two records of Ana were joined: she is in the list once, with the registration that counts and everything either record has. */
    public function testJoinedRecordsAppearOnce(): void
    {
        [$nova, $idNova] = $this->cadastrada('Ana Teste');
        $velha = $this->pessoa('Ana T. Antiga');
        $this->s->cpf->guardar($velha, self::cpf('123123123'), 'importacao');
        $this->s->ficha->darCargo($velha, $this->cargo('juiz'), '2099-01-01', 'teste', null);
        $idVelha = $this->s->registroCadastro->criar('ZZEXEMPLO', $velha, EstadoCadastro::APROVADO, 'importacao');
        $this->assertCount(2, $this->nomes());
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$nova, $velha]);

        [$item] = $this->s->analiseCadastros->listar('ZZEXEMPLO', [], $this->rh)->itens;
        $this->assertSame([$idVelha, $nova, 'Ana Teste', 'aprovado', 'informado', 'juiz'], [$item['cadastro_id'], $item['pessoa_id'], $item['nome'], $item['estado'], $item['cpf'], $item['cargo']['codigo']]);
        $this->assertSame(['Ana Teste'], $this->nomes(['texto' => 'antiga']), 'found by the name on the other record');
        $this->recusa(Recusado::ESTADO, fn() => $this->s->analiseCadastros->recusar($idNova, 'x', 'x', $this->rh));
    }

    /**
     * 120 people: three pages. Reading a page takes as many questions to the
     * database as with 3 people, however long the list is.
     */
    public function testPagesAndTheNumberOfQueries(): void
    {
        $criar = function (int $de, int $ate): void {
            foreach (range($de, $ate) as $n) {
                $id = $this->pessoa(sprintf('Pessoa %03d', $n));
                $this->s->registroCadastro->criar('ZZEXEMPLO', $id, EstadoCadastro::EM_ANALISE, 'importacao');
            }
        };
        $consultas = function (int $pagina): int {
            $conta = fn() => (int) $this->banco->linha("SHOW SESSION STATUS LIKE 'Questions'")['Value'];
            $antes = $conta();
            $this->s->analiseCadastros->listar('ZZEXEMPLO', [], $this->rh, $pagina);
            return $conta() - $antes;
        };
        $criar(1, 3);
        $this->nomes(); // The permissions are read once per request.
        $comTres = $consultas(1);
        $criar(4, 120);
        $this->assertSame($comTres, $consultas(1));

        $paginas = array_map(fn(int $p) => $this->s->analiseCadastros->listar('ZZEXEMPLO', [], $this->rh, $p), [1, 2, 3, 4]);
        $this->assertSame([50, 50, 20, 0], array_map(static fn($p) => count($p->itens), $paginas));
        $this->assertSame([120, 3], [$paginas[0]->total, $paginas[0]->paginas()]);
        $this->assertCount(120, array_unique(array_merge(...array_map(static fn($p) => array_column($p->itens, 'pessoa_id'), $paginas))));
    }

    /**
     * Ana was approved as a student, Comissário. A year later she says that
     * she graduated: she goes on the list of suggested promotions, and keeps
     * her rank until HR decides. Bia is still studying, and Caio graduated
     * and is already Juiz: neither is on it.
     */
    public function testSuggestedPromotions(): void
    {
        [$ana, $idAna] = $this->cadastrada('Ana Teste', self::naGraduacao());
        [, $idBia] = $this->cadastrada('Bia Teste', self::naGraduacao());
        [$caio, $idCaio] = $this->cadastrada('Caio Teste');
        $this->assertSame('comissario', $this->s->analiseCadastros->ler($idAna, $this->rh)['cargo_sugerido']['codigo']);
        foreach ([[$idAna, 'comissario'], [$idBia, 'comissario'], [$idCaio, 'juiz']] as [$id, $cargo]) {
            $this->s->analiseCadastros->aprovar($id, $this->cargo($cargo), $this->rh, semCpf: true);
        }
        $lista = fn() => $this->s->analiseCadastros->promocoesSugeridas('ZZEXEMPLO', $this->rh);
        $this->assertSame(0, $lista()->total);

        $this->clock->moveTo('2099-01-15 10:00:00');
        $this->salvarCartao($ana, 'formacao', ['formacoes' => [['nivel' => 'graduacao', 'curso' => 'Engenharia', 'escola' => 'Universidade Exemplo', 'concluida' => true, 'ano' => 2098]]]);
        $this->assertSame([['Ana Teste', 'assessor']], array_map(static fn(array $i) => [$i['nome'], $i['sugerido']['codigo']], $lista()->itens));
        $this->assertSame(['comissario', 'aprovado'], [$this->cargoDe($ana), $this->cadastroDe($ana)['estado']]);

        $this->s->analiseCadastros->promover($ana, $lista()->itens[0]['sugerido']['cargo_id'], 'Formou-se', $this->rh);
        $this->assertSame(['assessor', 0], [$this->cargoDe($ana), $lista()->total]);
    }

    /** With only a year on file: last year's graduate has graduated, and this year's has not yet. */
    public function testGraduatedOrNotFromTheYearAlone(): void
    {
        foreach ([['graduacao', 2098, null, true], ['graduacao', 2099, null, false], ['graduacao', 2090, false, false], ['graduacao', null, null, null], ['mestrado', null, false, true], ['tecnico', 2090, true, false]] as [$nivel, $ano, $concluida, $formado]) {
            $id = $this->pessoa('Ana Teste');
            $this->s->ficha->registrarFormacao($id, $nivel, null, null, $ano, $concluida);
            $cadastro = $this->s->registroCadastro->criar('ZZEXEMPLO', $id, EstadoCadastro::EM_ANALISE, 'importacao');
            $this->assertSame($formado, $this->s->analiseCadastros->ler($cadastro, $this->rh)['formado'], "$nivel, $ano");
        }
    }

    /**
     * The programs on HR's first page. BAJA keeps the registrations of its
     * regionals too. Whoever manages BAJA sees one line for all of them. A
     * regional is a line of its own only for somebody who manages it and not
     * BAJA. It works with the registrations BAJA keeps, and says so.
     */
    public function testTheProgramsIManage(): void
    {
        $programas = fn(User $quem): array => array_column($this->s->analiseCadastros->programas($quem), null, 'programa_id');
        $meu = $programas($this->rh);
        $this->assertSame(['ZZEXEMPLO'], array_keys($meu));
        $this->assertSame(['Programa de teste', true, true, false, false], [$meu['ZZEXEMPLO']['nome'], $meu['ZZEXEMPLO']['guarda_cadastros'], $meu['ZZEXEMPLO']['pode_decidir'], $meu['ZZEXEMPLO']['pode_ler_cpf'], $meu['ZZEXEMPLO']['pode_ler_sigilosas']]);
        $this->assertSame(['cargo_id' => $this->cargo('comissario'), 'codigo' => 'comissario', 'nome' => 'Comissário'], $meu['ZZEXEMPLO']['cargos'][0]);

        $this->con->exec("INSERT INTO programa (programa_id, nome, parent_id) VALUES ('ZZSUB', 'Regional de teste', 'ZZEXEMPLO')");
        $doRegional = $this->usuarioCom('regional', 'volunteer_manager', ScopeNode::programa('ZZSUB'));
        $this->assertSame(['ZZSUB'], array_keys($programas($doRegional)), 'also before its first campaign: people who worked there have a registration');
        $this->assertSame([['programa_id' => 'ZZEXEMPLO', 'nome' => 'Programa de teste'], null], [$programas($doRegional)['ZZSUB']['cadastros_de'], $meu['ZZEXEMPLO']['cadastros_de']]);
        $this->s->rodadas->salvarCampanha('ZZSUB', 'zz-regional', 'Regional', null, null, null);
        $this->assertSame([false, false], [$programas($doRegional)['ZZSUB']['guarda_cadastros'], $programas($doRegional)['ZZSUB']['pode_decidir']]);
        $this->assertContains('comissario', array_column($programas($doRegional)['ZZSUB']['cargos'], 'codigo'), 'the ranks of the program above serve here');
        $this->assertSame(['ZZEXEMPLO'], array_keys($programas($this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO')))));
        $this->assertSame([], $programas($this->usuarioCom('fora', 'volunteer_hr', ScopeNode::programa('BAJA_SE'))));

        // Who only reads the whole program, and prepares its regional: a line for each, because they may do more in the second.
        $this->assertSame(['ZZEXEMPLO' => false], array_column($programas($this->usuarioCom('consulta', 'volunteer_reader', ScopeNode::programa('ZZEXEMPLO'))), 'pode_preparar', 'programa_id'));
        $this->usuarioCom('dosdois', 'volunteer_reader', ScopeNode::programa('ZZEXEMPLO'));
        $dosDois = $this->usuarioCom('dosdois', 'volunteer_manager', ScopeNode::programa('ZZSUB'));
        $this->assertSame(['ZZEXEMPLO' => false, 'ZZSUB' => true], array_column($programas($dosDois), 'pode_preparar', 'programa_id'));
    }

    /** From people to their registrations, for the links of a list. Whoever has none, or only a draft, is left out. */
    public function testTheRegistrationsOfSomePeople(): void
    {
        [$ana, $id] = $this->cadastrada('Ana Teste');
        $bia = $this->novata('Bia Teste');
        $this->s->historicoProprio->nuncaParticipei($bia, 'ZZEXEMPLO', true);
        $a = $this->s->analiseCadastros;
        $this->assertSame([$ana => $id], $a->cadastrosDe([$ana, $bia, 999999999, $ana], 'ZZEXEMPLO', $this->rh));
        $this->assertSame([], $a->cadastrosDe([], 'ZZEXEMPLO', $this->rh));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $a->cadastrosDe([$ana], 'AERO', $this->rh));
    }

    /** The standing in force today, and until when, without the reason. A person or a program that is not HR's is refused. */
    public function testTheStandingToday(): void
    {
        [$ana] = $this->cadastrada('Ana Teste');
        $a = $this->s->analiseCadastros;
        $this->assertNull($a->situacao($ana, 'ZZEXEMPLO', $this->rh));
        $this->s->ficha->mudarSituacao($ana, 'ZZEXEMPLO', 'suspenso', '2099-01-05', 'Motivo sigiloso', null, '2099-01-31');
        $s = $a->situacao($ana, 'ZZEXEMPLO', $this->rh);
        $this->assertSame(['suspenso', '2099-01-05', '2099-01-31'], array_values(array_diff_key($s, ['situacao_id' => 0, 'programa_id' => 0])));
        $this->assertStringNotContainsString('sigiloso', json_encode($s));
        $this->clock->moveTo('2099-02-01 10:00:00');
        $this->assertNull($a->situacao($ana, 'ZZEXEMPLO', $this->rh));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $a->situacao($ana, 'AERO', $this->rh));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $a->situacao($this->pessoa('Caio Teste'), 'ZZEXEMPLO', $this->rh));
    }
}
