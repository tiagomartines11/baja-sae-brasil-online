<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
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

    /** Somebody who sent their registration. @return array{0: int, 1: int} the person and the registration */
    private function cadastrada(string $nome, array $mudar = []): array
    {
        $pessoa = $this->novata($nome);
        return [$pessoa, $this->cadastrar($pessoa, $mudar)['cadastro_id']];
    }

    /** @return string[] the names in the list, in order */
    private function nomes(array $filtros = [], ?User $leitor = null): array
    {
        return array_column($this->s->analiseCadastros->listar('ZZEXEMPLO', $filtros, $leitor ?? $this->rh)->itens, 'nome');
    }

    /**
     * Ana graduated, so Assessor Técnico is suggested. HR accepts. She gets
     * the rank from that day, and an e-mail that says only that there is
     * news. Who, when and why stay written down.
     */
    public function testApproving(): void
    {
        [$ana, $id] = $this->cadastrada('Ana Teste', ['tem-cpf' => true, 'cpf' => self::cpf('123123123')]);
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
        $deOutro = $this->s->cadastros->salvar('cargo', 'AERO', 'zz-piloto', ['nome' => 'Piloto']);
        $parado = $this->s->cadastros->salvar('cargo', 'ZZEXEMPLO', 'antigo', ['nome' => 'Antigo', 'ativo' => 0]);
        foreach ([null, $deOutro, $parado, 999999999] as $cargo) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->analiseCadastros->aprovar($id, $cargo, $this->rh, semCpf: true));
        }
        $this->assertSame(['em_analise', null], [$this->s->cadastroVoluntario->ler('ZZEXEMPLO', $ana)['estado'], $this->cargoDe($ana)]);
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
     * Who may do what. A manager sees and prepares, and does not decide.
     * Somebody of another program sees nothing, and is told the same as for
     * a registration that does not exist.
     */
    public function testWhoMayDoWhat(): void
    {
        [$ana, $id] = $this->cadastrada('Ana Teste');
        $cargo = $this->cargo('assessor');
        $ver = [fn(User $u) => $this->s->analiseCadastros->listar('ZZEXEMPLO', [], $u), fn(User $u) => $this->s->analiseCadastros->ler($id, $u), fn(User $u) => $this->s->analiseCadastros->promocoesSugeridas('ZZEXEMPLO', $u)];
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
        $deFora = $this->usuarioCom('fora', 'volunteer_hr', ScopeNode::programa('AERO'));
        foreach ([...$ver, ...$decidir] as $f) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $f($deFora));
        }
        $alheio = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->analiseCadastros->ler($id, $deFora));
        $inexistente = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->analiseCadastros->ler(999999999, $this->rh));
        $this->assertSame($inexistente->getMessage(), $alheio->getMessage());
        $this->assertSame('em_analise', $this->s->cadastroVoluntario->ler('ZZEXEMPLO', $ana)['estado']);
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
            ['rascunho', 'em_analise', 'pessoa', null, null, null, '2099-01-10 10:00:00'],
            ['em_analise', 'recusado', 'rh', 'Interno', 'Para a pessoa', 'zzrbac_rh', '2099-01-10 10:00:00'],
            ['recusado', 'em_analise', 'rh', 'Engano', null, 'zzrbac_rh', '2099-01-11 10:00:00'],
        ], array_map('array_values', $this->s->analiseCadastros->ler($id, $this->rh)['mudancas']));
    }

    /**
     * The list, filtered. Who sent first comes first, and whoever only an
     * import put there comes last. A draft is not HR's business yet.
     */
    public function testTheListAndItsFilters(): void
    {
        [$ana, $idAna] = $this->cadastrada('Ana Teste', ['tem-cpf' => true, 'cpf' => self::cpf('123123123')]);
        $this->clock->moveTo('2099-01-09 10:00:00');
        $this->cadastrada('Zeca 100% Teste');
        $antiga = $this->pessoa('Bia Teste');
        $this->s->pessoas->adicionarEmail($antiga, 'bia.antiga@exemplo.invalid');
        $this->s->registroCadastro->criar('ZZEXEMPLO', $antiga, EstadoCadastro::EM_ANALISE, 'importacao');
        $this->s->cadastroVoluntario->salvarRascunho('ZZEXEMPLO', $this->novata('Rascunho Teste'), [], null);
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
        $estudante = ['formado' => false, 'ano-formatura' => null];
        [$ana, $idAna] = $this->cadastrada('Ana Teste', $estudante);
        [, $idBia] = $this->cadastrada('Bia Teste', $estudante);
        [$caio, $idCaio] = $this->cadastrada('Caio Teste');
        $this->assertSame('comissario', $this->s->analiseCadastros->ler($idAna, $this->rh)['cargo_sugerido']['codigo']);
        foreach ([[$idAna, 'comissario'], [$idBia, 'comissario'], [$idCaio, 'juiz']] as [$id, $cargo]) {
            $this->s->analiseCadastros->aprovar($id, $this->cargo($cargo), $this->rh, semCpf: true);
        }
        $lista = fn() => $this->s->analiseCadastros->promocoesSugeridas('ZZEXEMPLO', $this->rh);
        $this->assertSame(0, $lista()->total);

        $this->clock->moveTo('2099-01-15 10:00:00');
        $this->cadastrar($ana, ['formado' => true, 'ano-formatura' => 2098]);
        $this->assertSame([['Ana Teste', 'assessor']], array_map(static fn(array $i) => [$i['nome'], $i['sugerido']['codigo']], $lista()->itens));
        $this->assertSame(['comissario', 'aprovado'], [$this->cargoDe($ana), $this->s->cadastroVoluntario->ler('ZZEXEMPLO', $ana)['estado']]);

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
}
