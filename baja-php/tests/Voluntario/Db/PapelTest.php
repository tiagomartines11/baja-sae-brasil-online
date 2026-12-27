<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * "Comitê" at one event, and the rank (BAJAAPP-135).
 *
 * WHY IT MATTERS
 *
 * Juiz is a rank: somebody has it until they get another. Comitê is an
 * appointment, with a first and a last day, and somebody may have both. At an
 * event of the committee's own program, people see "Comitê" in the place of
 * the rank. If the two were mixed up, a member of the national committee
 * would look like one at a regional event, and the rank would be lost.
 *
 * The made-up people, signed up for a competition whose first day is
 * 18 March 2099:
 *
 *     Ana     Juiz
 *     Bia     Comissário
 *     Caio    no rank
 *
 * ZZEXEMPLO is the national program here, and ZZSUB is a regional one under it.
 */
#[Group('voluntarios')]
final class PapelTest extends InscricaoDbTestCase
{
    private const COMITE = ['codigo' => 'comite', 'nome' => 'Comitê'];
    private const JUIZ = ['codigo' => 'juiz', 'nome' => 'Juiz'];

    private User $rh;
    /** @var array<string, int> */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->con->exec("INSERT INTO programa (programa_id, nome, parent_id) VALUES ('ZZSUB', 'Regional de teste', 'ZZEXEMPLO')");
        $this->rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->s->cadastros->salvar('comite', 'ZZSUB', 'zz-regional', ['nome' => 'Comitê regional', 'abrangencia' => 'regional'], null);
        foreach (['Ana' => 'juiz', 'Bia' => 'comissario', 'Caio' => null] as $nome => $cargo) {
            $this->ids[$nome] = $id = $this->novata("$nome Teste");
            $this->inscrever($id);
            if ($cargo !== null) {
                $this->s->ficha->darCargo($id, $this->s->cadastros->idDoCodigo('cargo', 'ZZEXEMPLO', $cargo), '2099-01-01', 'Teste', null);
            }
        }
    }

    /** A seat in the national committee, or in the regional one. */
    private function assento(int $pessoa, string $inicio = '2099-01-01', ?string $fim = null, bool $regional = false): void
    {
        $c = $this->s->cadastros;
        $comite = $regional ? $c->idDoCodigo('comite', 'ZZSUB', 'zz-regional') : $c->idDoCodigo('comite', 'ZZEXEMPLO', 'nacional');
        $this->s->ficha->darAssento($pessoa, $comite, $c->idDoCodigo('comite_funcao', null, 'coordenador'), $inicio, $fim, null);
    }

    /** The competition is now an event of this program. */
    private function eventoDe(string $programa): void
    {
        $this->con->exec("UPDATE evento SET programa_id = '$programa' WHERE evento_id = '96ZX'");
    }

    /** @return array<string, array{0: ?string, 1: ?string}> first name => what they are at the event, and their rank */
    private function lista(array $filtros = []): array
    {
        $lista = [];
        foreach ($this->s->analiseInscricoes->listar($this->campanha, $filtros, $this->rh)->itens as $i) {
            $this->assertSame($i['papel'], $i['rodadas'][0]['papel'], 'There is one round, so both say the same.');
            $lista[strtok($i['nome'], ' ')] = [$i['papel']['codigo'] ?? null, $i['cargo']['codigo'] ?? null];
        }
        return $lista;
    }

    /** Ana and Caio have a seat. Both are Comitê at the event. Ana is still a Juiz, and Caio still has no rank. */
    public function testComiteTakesThePlaceOfTheRankAndTheRankIsStillThere(): void
    {
        $this->assertSame(['Ana' => ['juiz', 'juiz'], 'Bia' => ['comissario', 'comissario'], 'Caio' => [null, null]], $this->lista());
        $this->assento($this->ids['Ana']);
        $this->assento($this->ids['Caio']);
        $this->assertSame(['Ana' => ['comite', 'juiz'], 'Bia' => ['comissario', 'comissario'], 'Caio' => ['comite', null]], $this->lista());

        $ana = $this->s->analiseInscricoes->listar($this->campanha, ['texto' => 'Ana'], $this->rh)->itens[0];
        $this->assertSame([self::COMITE, self::JUIZ], [$ana['papel'], $ana['cargo']]);
    }

    /** Only the first day of the round counts, 18 March. */
    public function testTheFirstDayOfTheRoundDecides(): void
    {
        foreach ([
            'it ended the day before' => ['2099-01-01', '2099-03-17', 'juiz'],
            'it ends on the first day' => ['2099-01-01', '2099-03-18', 'comite'],
            'it begins on the first day' => ['2099-03-18', null, 'comite'],
            'it begins on the second day' => ['2099-03-19', null, 'juiz'],
        ] as $caso => [$inicio, $fim, $esperado]) {
            $this->banco->executar('DELETE FROM pessoa_comite WHERE pessoa_id = ?', [$this->ids['Ana']]);
            $this->assento($this->ids['Ana'], $inicio, $fim);
            $this->assertSame([$esperado, 'juiz'], $this->lista()['Ana'], $caso);
        }
    }

    /**
     * Ana sits in the national committee and Bia in the regional one. At the
     * national event only Ana is Comitê; at the regional event, only Bia.
     */
    public function testNationalAndRegionalEventsHaveTheirOwnCommittees(): void
    {
        $this->assento($this->ids['Ana']);
        $this->assento($this->ids['Bia'], regional: true);
        $this->assertSame(['comite', 'comissario'], [$this->lista()['Ana'][0], $this->lista()['Bia'][0]]);
        $this->eventoDe('ZZSUB');
        $this->assertSame(['juiz', 'comite'], [$this->lista()['Ana'][0], $this->lista()['Bia'][0]]);
    }

    /** Sign-up opens before the event is created. Until then, the program of the campaign decides. */
    public function testARoundWithNoEventYet(): void
    {
        $this->banco->executar('UPDATE voluntario_atividade SET evento_id = NULL WHERE rodada_id = ?', [$this->rodada]);
        $this->banco->executar('UPDATE voluntario_rodada SET evento_id = NULL WHERE rodada_id = ?', [$this->rodada]);
        $this->assento($this->ids['Ana']);
        $this->assento($this->ids['Bia'], regional: true);
        $this->assertSame(['comite', 'comissario'], [$this->lista()['Ana'][0], $this->lista()['Bia'][0]]);
    }

    /** Ana had two records and HR joined them. The seat is on the old one, and she is Comitê once, although she has two seats. */
    public function testTheSeatOfAJoinedRecord(): void
    {
        $antiga = $this->pessoa('Ana Teste');
        $this->assento($antiga);
        $this->assento($antiga, '2099-02-01', regional: true);
        $this->assento($this->ids['Ana'], '2099-02-01');
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$this->ids['Ana'], $antiga]);
        $this->assertSame(['Ana' => ['comite', 'juiz'], 'Bia' => ['comissario', 'comissario'], 'Caio' => [null, null]], $this->lista());
        $this->assertSame(3, $this->s->analiseInscricoes->totais($this->campanha, $this->rh)[0]['pessoas']);
    }

    /** "papel" looks for what they are at the event, and "cargo" for the rank. */
    public function testTheFilters(): void
    {
        $this->assento($this->ids['Ana']);
        foreach ([
            [['papel' => 'comite'], ['Ana']], [['papel' => 'juiz'], []], [['cargo' => 'juiz'], ['Ana']], [['cargo' => 'comite'], []],
            [['papel' => 'comissario'], ['Bia']], [['papel' => 'sem'], ['Caio']], [['papel' => 'comite', 'cargo' => 'juiz', 'rodada' => 'presencial'], ['Ana']],
        ] as [$filtros, $esperadas]) {
            $this->assertSame($esperadas, array_keys($this->lista($filtros)), json_encode($filtros));
        }
        $this->assento($this->ids['Caio']);
        $this->assertSame(['Ana', 'Caio'], array_keys($this->lista(['papel' => 'comite'])));
        $this->assertSame([], $this->lista(['papel' => 'sem']));
        $this->assertSame(['Caio'], array_keys($this->lista(['cargo' => 'sem'])), 'She still has no rank.');
    }

    /** The totals count both ways, for the round and for each day. */
    public function testTheTotals(): void
    {
        $this->assento($this->ids['Ana']);
        $this->assento($this->ids['Caio']);
        [$rodada] = $this->s->analiseInscricoes->totais($this->campanha, $this->rh);
        $dia = array_column($rodada['dias'], null, 'dia')['2099-03-20'];
        foreach ([$rodada, $dia] as $t) {
            $this->assertSame(3, $t['pessoas']);
            $this->assertSame(['comissario' => 1, 'comite' => 2], array_column($t['por_papel'], 'pessoas', 'codigo'));
            $this->assertSame(['comissario' => 1, 'juiz' => 1, '' => 1], array_column($t['por_cargo'], 'pessoas', 'codigo'));
        }
    }

    /** Her own page and HR's record show both: what she is, and where she sits today. A seat that ended is no longer there. */
    public function testTheProfileAndHrsRecordShowBoth(): void
    {
        $this->assento($this->ids['Ana']);
        $this->assento($this->ids['Ana'], '2098-01-01', '2098-12-31', regional: true);
        $this->assertSame(['Juiz', 'Comitê nacional (Coordenador)'], $this->s->perfil->ler($this->ids['Ana'], 'ZZEXEMPLO')['topo']['papeis']);

        $ficha = $this->s->analiseCadastros->ler((int) $this->cadastroDe($this->ids['Ana'])['cadastro_id'], $this->rh);
        $this->assertSame(self::JUIZ, $ficha['cargo']);
        $this->assertSame([['comite' => 'Comitê nacional', 'funcao' => 'Coordenador', 'programa_id' => 'ZZEXEMPLO', 'abrangencia' => 'nacional', 'inicio' => '2099-01-01', 'fim' => null]], $ficha['comites']);
    }

    /** Nobody can add "Comitê" to the ranks again, by its code or by its name. */
    public function testItIsNotARankAnyMore(): void
    {
        foreach (['comite' => 'Membro', 'outro' => 'Comitê', 'outro-2' => ' COMITE '] as $codigo => $nome) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->cadastros->salvar('cargo', 'ZZEXEMPLO', $codigo, ['nome' => $nome], null));
        }
        $this->assertGreaterThan(0, $this->s->cadastros->salvar('cargo', 'ZZEXEMPLO', 'zz-comissao', ['nome' => 'Comissão'], null));
    }
}
