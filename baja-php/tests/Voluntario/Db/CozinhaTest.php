<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * What the caterer gets: how many people cannot eat what, on each day
 * (BAJAAPP-119).
 *
 * THE QUESTION, in the item "Restrições alimentares": some options to tick,
 * and "Outra", which opens a line to write in. That line is where the trouble
 * is. Two people write "amendoim" and "Alergia a amendoim", and the caterer
 * would read two things. So HR gives each text a name for the kitchen, and
 * the list counts by these names.
 *
 * WHY IT MATTERS
 *
 *     - an allergy that is not on the list is somebody taken to hospital. So
 *       a text without a name, and a person who said nothing, are always
 *       counted somewhere;
 *     - it is health data. The list has no names of people, few may read it,
 *       and what HR wrote is hidden and deleted as the answer itself.
 *
 * THE USERS
 *
 *     $leitora    may read food answers: gives the names, and sees who
 *     $cozinha    only sees the caterer's list
 *     $rh         HR, which may do neither
 */
#[Group('voluntarios')]
final class CozinhaTest extends AlocacaoDbTestCase
{
    private User $leitora;
    private User $cozinha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->leitora = $this->usuarioCom('leitora', 'volunteer_sensitive_reader', ScopeNode::programa('ZZEXEMPLO'));
        $this->cozinha = $this->usuarioCom('cozinha', 'volunteer_kitchen_reader', ScopeNode::evento('96ZX'));
    }

    /** What somebody ticks, and what they write under "Outra". */
    private static function come(array $opcoes, ?string $outra = null): array
    {
        $respostas = ['restricao' => ['valor' => $outra === null ? $opcoes : [...$opcoes, 'outra'], 'consentimento' => true]];
        return $outra === null ? $respostas : $respostas + ['restricao-outra' => ['valor' => $outra, 'consentimento' => true]];
    }

    private function responder(int $candidatura, array $opcoes, ?string $outra = null): void
    {
        $item = $this->item('alimentacao');
        $versao = $this->s->itens->formulario($item, $candidatura)['versao_id'];
        $this->s->itens->responder($item, $candidatura, $versao, self::come($opcoes, $outra));
    }

    private function lista(bool $soSemNome = false): array
    {
        return $this->s->cozinha->lista($this->rodada, $this->leitora, 'Preparar a lista da cozinha', $soSemNome);
    }

    /** The only text of this person, as HR sees it now. */
    private function texto(int $candidatura): array
    {
        return array_column($this->lista()['pessoas'], 'textos', 'candidatura_id')[$candidatura][0];
    }

    private function nomear(int $candidatura, string ...$nomes): void
    {
        $t = $this->texto($candidatura);
        $this->s->cozinha->nomear($this->rodada, $t['envio_id'], $t['pergunta_id'], $nomes, $this->leitora);
    }

    /** The caterer's list, as name => number of people. */
    private function contas(): array
    {
        return array_map(static fn(array $c) => $c['pessoas'], array_column($this->s->cozinha->totais($this->rodada, $this->cozinha)['linhas'], 'conta', 'nome'));
    }

    // ---------------------------------------------------- the caterer's list

    /**
     * Ana works on Wednesday and Thursday, Bia on Wednesday, and Caio has a
     * place and no work yet. The caterer reads each restriction by name, also
     * when only one person has it, with the number of each day. Nobody is
     * left out: Caio is under "no day yet", and Davi, who said nothing, is
     * counted as such.
     */
    public function testEachRestrictionOnEachDay(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio, 'Davi' => $davi] = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null, 'Davi' => null]);
        $this->por($ana, $this->linha('projeto', self::QUA));
        $this->por($ana, $this->linha('projeto', self::QUI));
        $this->por($bia, $this->linha('final', self::QUA));
        $this->responder($ana, ['vegetariana', 'gluten']);
        $this->responder($bia, ['vegetariana']);
        $this->responder($caio, ['nenhuma']);

        $t = $this->s->cozinha->totais($this->rodada, $this->cozinha);
        $zeros = [self::QUA => 0, self::QUI => 0, self::SEX => 0, self::SAB => 0];
        $this->assertSame([self::QUA, self::QUI, self::SEX, self::SAB], $t['dias']);
        $this->assertSame([
            ['nome' => 'Nenhuma', 'conta' => ['pessoas' => 1, 'dias' => $zeros, 'sem_dia' => 1]],
            ['nome' => 'Sem glúten', 'conta' => ['pessoas' => 1, 'dias' => [self::QUA => 1, self::QUI => 1] + $zeros, 'sem_dia' => 0]],
            ['nome' => 'Vegetariana', 'conta' => ['pessoas' => 2, 'dias' => [self::QUA => 2, self::QUI => 1] + $zeros, 'sem_dia' => 0]],
        ], $t['linhas']);
        $this->assertSame([4, 2, 0, 0, 1], [$t['total']['pessoas'], $t['total']['dias'][self::QUA], $t['sem_nome']['pessoas'], $t['sem_texto']['pessoas'], $t['sem_resposta']['pessoas']]);
        $this->assertStringNotContainsString('Ana', json_encode($t), 'no names of people');
    }

    /** Ana leaves her place at noon and goes home. She ate there on that day, so she still counts. Bia was taken off before it began, and does not. */
    public function testWhoLeftInTheMiddleOfTheDay(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        foreach ([$ana, $bia] as $c) {
            $this->responder($c, ['vegana']);
        }
        [$projeto, $final] = [$this->linha('projeto', self::QUA), $this->linha('final', self::QUA)];
        $this->por($ana, $projeto);
        $this->por($bia, $final);
        $this->s->alocacoes->tirar($bia, $final, Lugar::nenhum(), new Mudanca($this->gerente));
        $this->clock->moveTo(self::QUA . ' 12:00:00');
        $this->s->alocacoes->tirar($ana, $projeto, Lugar::nenhum(), new Mudanca($this->gerente, trabalhouAte: [$ana => '12:00']));
        $this->assertSame(1, $this->s->cozinha->totais($this->rodada, $this->cozinha)['linhas'][0]['conta']['dias'][self::QUA]);
    }

    // ------------------------------------------------------ the kitchen's names

    /**
     * "amendoim" and "Alergia a amendoim" become one line. Until then they
     * are "ainda sem nome: 2", and the caterer never reads the texts. What the
     * people wrote stays as they wrote it.
     */
    public function testTwoWaysOfWritingTheSame(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio] = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        $this->responder($ana, ['vegetariana'], 'amendoim');
        $this->responder($bia, [], 'Alergia a amendoim');
        $this->responder($caio, ['gluten']);
        $t = $this->s->cozinha->totais($this->rodada, $this->cozinha);
        $this->assertSame([2, ['Sem glúten' => 1, 'Vegetariana' => 1]], [$t['sem_nome']['pessoas'], $this->contas()]);
        $this->assertStringNotContainsString('amendoim', json_encode($t));

        $this->nomear($ana, 'Alergia a amendoim');
        $this->assertSame([], $this->texto($bia)['nomes'], 'nothing is named by itself');
        $this->nomear($bia, 'alergia A  amendoim'); // Only capitals and spaces are different: the same name, as it was first written.
        $this->assertSame(['Alergia a amendoim' => 2, 'Sem glúten' => 1, 'Vegetariana' => 1], $this->contas());
        $this->assertSame(['amendoim', ['Alergia a amendoim']], [$this->texto($ana)['texto'], $this->texto($ana)['nomes']]);
        $this->assertSame(0, $this->s->cozinha->totais($this->rodada, $this->cozinha)['sem_nome']['pessoas']);
    }

    /** "Camarão e trigo" is two names. One of them is an option of the form, which other people ticked: they count together. Ana ticked it too, and is still one person. */
    public function testTwoNamesAndAnOptionOfTheForm(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->responder($ana, ['gluten'], 'Camarão e trigo');
        $this->responder($bia, ['gluten']);
        $this->assertContains('Sem glúten', $this->lista()['nomes']);
        $this->assertNotContains('Outra', $this->lista()['nomes']);
        $this->nomear($ana, 'Camarão', 'sem glúten', ' ');
        $this->assertSame(['Camarão' => 1, 'Sem glúten' => 2], $this->contas());
        $this->assertContains('Camarão', $this->lista()['nomes']);

        // "Outra" tells the cook nothing: it would hide the allergy.
        $this->assertSame(['nomes'], array_keys($this->errosDe(fn() => $this->nomear($ana, 'outra'))));
        $this->assertSame(['nomes'], array_keys($this->errosDe(fn() => $this->nomear($ana, str_repeat('a', 61)))));
        // No name: it waits again.
        $this->nomear($ana);
        $this->assertSame([['Sem glúten' => 2], 1], [$this->contas(), $this->s->cozinha->totais($this->rodada, $this->cozinha)['sem_nome']['pessoas']]);
    }

    /**
     * Bia wrote the same as Ana, so Ana's name is offered, and HR has to say
     * yes. Caio does not LIKE peanuts, and Davi wrote it with an accent wrong:
     * neither is the same text, so nothing is offered.
     */
    public function testTheSameTextIsOnlyASuggestion(): void
    {
        $gente = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null, 'Davi' => null]);
        foreach (['Ana' => 'Amendoim', 'Bia' => 'amendoim ', 'Caio' => 'não gosto de amendoim', 'Davi' => 'amendóim'] as $nome => $texto) {
            $this->responder($gente[$nome], [], $texto);
        }
        $this->nomear($gente['Ana'], 'Alergia a amendoim');
        $this->assertSame([[], ['Alergia a amendoim']], [$this->texto($gente['Bia'])['nomes'], $this->texto($gente['Bia'])['sugestao']]);
        $this->assertSame([[], []], [$this->texto($gente['Caio'])['sugestao'], $this->texto($gente['Davi'])['sugestao']]);
        $this->assertSame([], $this->texto($gente['Ana'])['sugestao'], 'it has a name already');
        $this->assertSame(['Bia Teste', 'Caio Teste', 'Davi Teste'], array_column($this->lista(soSemNome: true)['pessoas'], 'nome'));
        $this->assertSame(['Alergia a amendoim' => 1], $this->contas());
    }

    /** Ana changes the text, and its name is gone. She changes something else and leaves the text as it was, and the name stays. Then she takes her consent back, and nothing is left. */
    public function testWhenThePersonChangesTheAnswer(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->responder($ana, [], 'amendoim');
        $this->nomear($ana, 'Alergia a amendoim');
        $velho = $this->texto($ana);
        $this->responder($ana, ['vegana'], 'amendoim');
        $this->assertSame(['Alergia a amendoim' => 1, 'Vegana' => 1], $this->contas());

        $this->responder($ana, [], 'amendoim e nozes');
        $this->assertSame([[], 1], [$this->texto($ana)['nomes'], $this->s->cozinha->totais($this->rodada, $this->cozinha)['sem_nome']['pessoas']]);
        $this->assertSame(0, $this->quantas('voluntario_cozinha_nome'));
        $this->recusa(Recusado::DESATUALIZADO, fn() => $this->s->cozinha->nomear($this->rodada, $velho['envio_id'], $velho['pergunta_id'], ['Amendoim'], $this->leitora));

        $this->nomear($ana, 'Amendoim');
        $texto = (int) $this->banco->valor("SELECT texto_id FROM voluntario_texto WHERE codigo = 'consentimento-alimentar'");
        $this->s->envios->retirarConsentimento([$this->pessoaDe($ana)], $texto);
        $this->assertSame([0, []], [$this->quantas('voluntario_cozinha_nome'), $this->contas()]);
    }

    // ------------------------------------------------------- who, and secrecy

    /**
     * The kitchen's role reads the numbers only. HR, which manages everything
     * else, reads neither. Whoever reads the answers may also see the list.
     */
    public function testWhoMaySeeWhat(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->responder($ana, [], 'amendoim');
        $t = $this->texto($ana);
        foreach ([$this->rh, $this->gerente] as $user) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->cozinha->totais($this->rodada, $user));
        }
        foreach ([$this->rh, $this->cozinha] as $user) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->cozinha->lista($this->rodada, $user, 'Teste'));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->cozinha->nomear($this->rodada, $t['envio_id'], $t['pergunta_id'], ['Amendoim'], $user));
        }
        $this->assertSame(1, $this->s->cozinha->totais($this->rodada, $this->leitora)['total']['pessoas']);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->cozinha->totais(999999999, $this->leitora));
    }

    /**
     * The caterer does not know the number of a round, so the page asks which
     * lists there are. Each user gets only theirs, and only once the result is
     * out: until then nobody has a place, so there is nothing to cook.
     */
    public function testWhichListsAreMine(): void
    {
        $this->assertSame([], $this->s->cozinha->rodadas($this->leitora), 'the result is not out yet');
        $this->comLugar(['Ana' => null]);
        $minhas = fn(User $u): array => array_column($this->s->cozinha->rodadas($u), 'pode_nomear', 'rodada_id');
        $this->assertSame([$this->rodada => true], $minhas($this->leitora));
        $this->assertSame([$this->rodada => false], $minhas($this->cozinha), 'the caterer reads the list, and names nothing');
        $this->assertSame([], $minhas($this->rh));
        $this->assertSame([], $minhas($this->usuarioCom('vizinha', 'volunteer_kitchen_reader', ScopeNode::programa('AERO'))), 'the same role, in another program');
        $this->assertSame(0, (int) $this->banco->valor("SELECT COUNT(*) FROM voluntario_registro WHERE acao LIKE 'cozinha.%'"), 'nothing about anybody was read');
    }

    /** The page shows the name as it was kept: "amendoim" typed again is the "Amendoim" that is in use. */
    public function testNamingGivesTheNamesAsTheyWereKept(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->responder($ana, [], 'amendoim');
        $this->responder($bia, [], 'alergia a amendoim');
        $this->nomear($ana, 'Amendoim');
        $t = $this->texto($bia);
        $dar = fn(string ...$nomes): array => $this->s->cozinha->nomear($this->rodada, $t['envio_id'], $t['pergunta_id'], $nomes, $this->leitora);
        $this->assertSame(['Amendoim'], $dar('AMENDOIM'));
        $this->assertSame(['Amendoim'], $dar('amendoim'), 'the same again changes nothing, and still answers');
        $this->assertSame([], $dar());
    }

    /**
     * Every reading leaves a line, and so does every name. None of them, and
     * nothing in the table of names, says what Ana cannot eat.
     */
    public function testWhatIsWrittenDown(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->responder($ana, [], 'amendoim');
        $this->lista();
        $lidas = $this->banco->linhas('SELECT pessoa_id, tipo, finalidade, autor_id FROM pessoa_acesso_restrito');
        $this->assertSame([[$this->pessoaDe($ana), 'resposta_sigilosa', 'Preparar a lista da cozinha', $this->leitora->getUserId()]], array_map(static fn(array $l) => [(int) $l['pessoa_id'], $l['tipo'], $l['finalidade'], (int) $l['autor_id']], $lidas), 'Bia answered nothing, so nothing of hers was read');

        $this->s->cozinha->totais($this->rodada, $this->cozinha);
        $this->nomear($ana, 'Alergia a amendoim');
        $this->nomear($ana, 'Alergia a amendoim'); // The same again changes nothing, and says nothing.
        $linhas = $this->banco->linhas("SELECT * FROM voluntario_registro WHERE acao LIKE 'cozinha.%' ORDER BY registro_id");
        $this->assertSame([['cozinha.ver', $this->cozinha->getUserId(), null], ['cozinha.nomear', $this->leitora->getUserId(), $this->pessoaDe($ana)]], array_map(static fn(array $l) => [$l['acao'], (int) $l['autor_id'], $l['pessoa_id'] === null ? null : (int) $l['pessoa_id']], $linhas));
        $this->assertStringNotContainsStringIgnoringCase('amendoim', json_encode([$linhas, $this->banco->linhas('SELECT * FROM voluntario_cozinha_nome')], JSON_UNESCAPED_UNICODE));

        $admin = $this->usuarioCom('admin', 'platform_admin', ScopeNode::platform());
        $this->assertStringContainsString('"Como a cozinha leu":"Alergia a amendoim"', json_encode($this->s->exportacao->montar($this->pessoaDe($ana), $admin, 'LGPD-1'), JSON_UNESCAPED_UNICODE), 'her own copy has it');
    }

    /** Ana ticked "Outra", and what she wrote is not there. The caterer still reads that one person has something nobody knows. */
    public function testOutraWithNoText(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->responder($ana, ['vegana'], 'amendoim');
        $this->banco->executar("DELETE s FROM voluntario_resposta_sigilosa s JOIN voluntario_pergunta p USING (pergunta_id) WHERE p.codigo = 'restricao-outra'");
        $t = $this->s->cozinha->totais($this->rodada, $this->cozinha);
        $this->assertSame([1, 0, ['Vegana' => 1]], [$t['sem_texto']['pessoas'], $t['sem_nome']['pessoas'], $this->contas()]);
    }

    /** Ana leaves the event. Her answer is deleted at once, and its name with it. Before the result is published nobody has a place, and the list is empty. */
    public function testOnlyPeopleWithAPlace(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->responder($ana, [], 'amendoim');
        $this->nomear($ana, 'Amendoim');
        $this->s->candidaturas->mudar($ana, EstadoCandidatura::DESISTIU, 'pessoa');
        $this->assertSame([0, 0], [$this->quantas('voluntario_cozinha_nome'), $this->s->cozinha->totais($this->rodada, $this->cozinha)['total']['pessoas']]);
        $this->assertSame([], $this->lista()['pessoas']);
    }
}
