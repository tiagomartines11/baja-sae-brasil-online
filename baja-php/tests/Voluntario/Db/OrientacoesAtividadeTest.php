<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use PHPUnit\Framework\Attributes\Group;

/**
 * The WhatsApp group of an activity, and a short note (BAJAAPP-119).
 *
 * WHY IT MATTERS
 *
 * Whoever has the link of a group can enter it, and sees the phone of
 * everybody there. So each person may only get the link of where they work,
 * and only after HR told them that they work there.
 *
 * THE ACTIVITIES, and what each test starts with:
 *
 *     Segurança           group "seg"
 *       Tenda 1           group "tenda"     volunteers read "Segurança"
 *     Projeto             group "projeto",  note "Chegue às 7h"
 *       Suspensão         note "Traga trena"
 *     Final               nothing
 *
 * An activity without its own group, or note, uses the one above.
 */
#[Group('voluntarios')]
final class OrientacoesAtividadeTest extends AlocacaoDbTestCase
{
    private static function link(string $qual): string
    {
        return 'https://chat.whatsapp.com/' . str_pad($qual, 22, 'X');
    }

    private function escrever(): void
    {
        $o = $this->s->orientacoes;
        $o->salvar($this->local('seguranca'), self::link('seg'), null, $this->rh);
        $o->salvar($this->local('seguranca-1'), self::link('tenda'), null, $this->rh);
        $o->salvar($this->local('projeto'), self::link('projeto'), ' Chegue às 7h ', $this->rh);
        $o->salvar($this->local('projeto-suspensao'), '', 'Traga trena', $this->rh);
    }

    /** What the person reads on their page about each day. @return array<string, list<array{0: string, 1: ?string, 2: ?string}>> day => name, group, note */
    private function le(int $candidatura): array
    {
        return array_map(static fn(array $d) => array_map(array_values(...), $d['orientacoes']), array_column($this->minha($candidatura)['dias'], null, 'dia'));
    }

    /**
     * Ana works on Suspensão, then on the hidden Tenda 1, then on Final. She
     * gets the note of Suspensão with the group of Projeto, which is above it;
     * the group of the tent, under the name she reads; and nothing for Final.
     */
    public function testEachPersonReadsWhatIsForThem(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->escrever();
        $this->por($ana, $this->linha('projeto-suspensao', self::QUA));
        $this->por($ana, $this->linha('seguranca-1', self::QUI));
        $this->por($ana, $this->linha('final', self::SEX));
        $this->por($bia, $this->linha('projeto', self::QUA));
        $this->mandar($ana, $bia);
        $this->assertSame([
            self::QUA => [['Suspensão', self::link('projeto'), 'Traga trena']],
            self::QUI => [['Segurança', self::link('tenda'), null]],
            self::SEX => [],
        ], $this->le($ana));
        $this->assertSame([self::QUA => [['Projeto', self::link('projeto'), 'Chegue às 7h']]], $this->le($bia), 'not the note of Suspensão, which is below her');
        $this->assertStringNotContainsString('Tenda', json_encode($this->minha($ana), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->assertArrayNotHasKey('onde', $this->minha($ana)['dias'][0]);
    }

    /** Only Suspensão has a group. Bia works on Projeto, above it. She gets nothing, not even word that there is one: that group is not for her. */
    public function testAGroupBelowIsNotForThoseAbove(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->s->orientacoes->salvar($this->local('projeto-suspensao'), self::link('susp'), 'Traga trena', $this->rh);
        $this->por($ana, $this->linha('projeto-suspensao', self::QUA));
        $this->por($bia, $this->linha('projeto', self::QUA));
        $this->mandar($ana, $bia);
        $this->assertSame([[self::QUA => [['Suspensão', self::link('susp'), 'Traga trena']]], [self::QUA => []]], [$this->le($ana), $this->le($bia)]);
    }

    /**
     * HR puts Ana on Projeto: she reads nothing, because nothing was sent.
     * After it is sent, she does. Then HR moves her to Suspensão, still
     * preparing. Until that is sent, she reads what she was told: Projeto.
     * And when she loses her place, nothing at all.
     */
    public function testOnlyAfterItIsSent(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->escrever();
        $this->por($ana, $projeto = $this->linha('projeto', self::QUA));
        $this->assertNull($this->minha($ana));
        $this->mandar($ana);
        $doProjeto = [self::QUA => [['Projeto', self::link('projeto'), 'Chegue às 7h']]];
        $this->assertSame($doProjeto, $this->le($ana));

        $this->s->alocacoes->mover($ana, $projeto, Lugar::linha($this->linha('projeto-suspensao', self::QUA)), new Mudanca($this->rh));
        $this->assertSame($doProjeto, $this->le($ana));
        $this->mandar($ana);
        $this->assertSame([self::QUA => [['Suspensão', self::link('projeto'), 'Traga trena']]], $this->le($ana));

        $this->s->candidatos->decidir($ana, \Baja\Voluntario\EstadoCandidatura::LISTA_DE_ESPERA, 'Teste', $this->rh);
        $this->assertNull($this->minha($ana));
    }

    /**
     * Ana goes from Tenda 1 to Segurança itself. She reads "Segurança" before
     * and after, so there is nothing to send her, and nobody will. But the
     * group she needs is another one, and she gets it.
     */
    public function testAMoveThatChangesNothingForThemStillChangesTheGroup(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->escrever();
        $this->por($ana, $tenda = $this->linha('seguranca-1', self::QUI));
        $this->mandar($ana);
        $this->s->alocacoes->mover($ana, $tenda, Lugar::linha($this->linha('seguranca', self::QUI)), new Mudanca($this->rh));
        $this->assertSame('sem_resposta', $this->situacao($ana), 'not "mudou"');
        $this->assertSame([self::QUI => [['Segurança', self::link('seg'), null]]], $this->le($ana));
    }

    /** A new group, or another note, is read at once. Ana confirmed her work, and does not have to do it again. */
    public function testANewLinkAsksNobodyToConfirmAgain(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $this->linha('final', self::QUA));
        $this->mandar($ana);
        $this->confirmar($ana);
        $this->assertSame([self::QUA => []], $this->le($ana));
        $this->s->orientacoes->salvar($this->local('final'), self::link('final'), 'Organizar com o chefe de prova', $this->rh);
        $this->assertSame([self::QUA => [['Final', self::link('final'), 'Organizar com o chefe de prova']]], $this->le($ana));
        $this->assertSame('confirmada', $this->situacao($ana));
    }

    /** One job may be several activities. Each group comes once, also when two activities use the same one. A version sent before this existed has only the names, and still works. */
    public function testAJobOfSeveralActivities(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->escrever();
        $this->por($ana, $this->linha(['seguranca-1', 'seguranca', 'final', 'projeto'], self::QUA));
        $this->mandar($ana);
        $this->assertSame(['Segurança', 'Final', 'Projeto'], $this->minha($ana)['dias'][0]['atividades']);
        $esperado = [self::QUA => [['Segurança', self::link('tenda'), null], ['Segurança', self::link('seg'), null], ['Projeto', self::link('projeto'), 'Chegue às 7h']]];
        $this->assertSame($esperado, $this->le($ana));

        $this->banco->executar("UPDATE voluntario_alocacao_envio SET conteudo = JSON_REMOVE(conteudo, '$[0].atividades[0].onde', '$[0].atividades[1].onde', '$[0].atividades[2].onde')");
        $this->banco->executar('UPDATE voluntario_alocacao SET encerrada_em = ?', [self::ABERTA]);
        $this->assertSame([self::QUA => [$esperado[self::QUA][1], $esperado[self::QUA][2]]], $this->le($ana));
    }

    /** Only an invitation of WhatsApp. Anything else would send volunteers to a page nobody checked. */
    public function testOnlyALinkOfAWhatsAppGroup(): void
    {
        $final = $this->local('final');
        $guardado = fn() => $this->banco->valor('SELECT grupo_whatsapp FROM voluntario_atividade WHERE atividade_id = ?', [$final]);
        $codigo = 'AbCdEfGhIjKlMnOpQrStUv';
        foreach (["https://chat.whatsapp.com/$codigo", " https://chat.whatsapp.com/$codigo\n", "https://chat.whatsapp.com/$codigo?mode=ac_t", "https://chat.whatsapp.com/$codigo/"] as $bom) {
            $this->s->orientacoes->salvar($final, $bom, null, $this->rh);
            $this->assertSame("https://chat.whatsapp.com/$codigo", $guardado(), $bom);
        }
        foreach ([
            "http://chat.whatsapp.com/$codigo", "chat.whatsapp.com/$codigo", "https://wa.me/5511900000000", "https://chat.whatsapp.com.exemplo.invalid/$codigo", "https://exemplo.invalid/https://chat.whatsapp.com/$codigo",
            "https://chat.whatsapp.com@exemplo.invalid/$codigo", 'https://chat.whatsapp.com/', "https://chat.whatsapp.com/$codigo\"><script>", "https://chat.whatsapp.com/$codigo https://exemplo.invalid", "javascript:alert(1)//https://chat.whatsapp.com/$codigo",
        ] as $ruim) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->orientacoes->salvar($final, $ruim, null, $this->rh), $ruim);
        }
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->orientacoes->salvar($final, null, str_repeat('á', 301), $this->rh));
        $this->assertSame("https://chat.whatsapp.com/$codigo", $guardado(), 'a refusal changes nothing');
        $this->s->orientacoes->salvar($final, null, str_repeat('á', 300), $this->rh);
        $this->assertNull($guardado());

        $this->expectException(\PDOException::class); // MySQL refuses it too, whoever writes there.
        $this->expectExceptionMessage('voluntario_atividade_check_3');
        $this->con->exec("UPDATE voluntario_atividade SET grupo_whatsapp = 'https://exemplo.invalid/x' WHERE atividade_id = $final");
    }

    /**
     * Leo leads Projeto. He writes there and on Suspensão below it, and sees
     * nothing of the others. HR writes everywhere. Somebody who works on
     * Projeto, or who has another program, writes nowhere.
     */
    public function testWhoWritesThem(): void
    {
        $this->escrever();
        $leo = $this->usuarioCom('leo', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        $do = static fn(array $lista) => array_map(static fn(array $a) => [$a['nome'], $a['nivel'], $a['whatsapp'], $a['nota'], $a['vale']['whatsapp'], $a['vale']['nota']], $lista);
        $p = self::link('projeto');
        $this->assertSame([['Projeto', 0, $p, 'Chegue às 7h', $p, 'Chegue às 7h'], ['Suspensão', 1, null, 'Traga trena', $p, 'Traga trena']], $do($this->s->orientacoes->listar($this->rodada, $leo)));
        $this->assertSame(['Segurança', 'Tenda 1', 'Projeto', 'Suspensão', 'Final'], array_column($this->s->orientacoes->listar($this->rodada, $this->rh), 'nome'));

        // Suspensão has its own note, and the group of Projeto: the page says from where.
        $vemDe = fn() => array_column($this->s->orientacoes->listar($this->rodada, $leo), 'vem_de', 'nome');
        $this->assertSame(['Projeto' => ['whatsapp' => null, 'nota' => null], 'Suspensão' => ['whatsapp' => 'Projeto', 'nota' => null]], $vemDe());

        $this->s->orientacoes->salvar($this->local('projeto-suspensao'), self::link('susp'), null, $leo);
        $this->assertSame(['whatsapp' => self::link('susp'), 'nota' => 'Chegue às 7h'], $this->s->orientacoes->listar($this->rodada, $leo)[1]['vale']);
        $this->assertSame(['whatsapp' => null, 'nota' => 'Projeto'], $vemDe()['Suspensão'], 'Now the other way round.');
        $naoExiste = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->orientacoes->salvar(999999999, null, null, $this->rh))->getMessage();
        $outro = $this->usuarioCom('outro', 'volunteer_hr', ScopeNode::programa('AERO'));
        foreach ([[$leo, 'final'], [$outro, 'projeto']] as [$quem, $onde]) {
            $this->assertSame($naoExiste, $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->orientacoes->salvar($this->local($onde), null, 'x', $quem))->getMessage());
        }
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->orientacoes->listar($this->rodada, $outro));
        // The link lets whoever has it into the group. So who only reads HR's pages doesn't get it either.
        $consulta = $this->usuarioCom('consulta', 'volunteer_reader', ScopeNode::programa('ZZEXEMPLO'));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->orientacoes->listar($this->rodada, $consulta));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->orientacoes->salvar($this->local('projeto'), null, 'x', $consulta));
    }

    /**
     * Rosa adds a group and a note to Final, corrects both, and takes them
     * away. The record of every change has three rows, with what the note said
     * and never the link: whoever has the link is in the group.
     */
    public function testTheRecordHasNoLink(): void
    {
        $link = 'https://chat.whatsapp.com/ZZsegredo0000000000000';
        foreach ([[$link . '1', 'Traga água'], [$link . '2', 'Traga chapéu'], [null, null]] as [$whatsapp, $nota]) {
            $this->s->orientacoes->salvar($this->local('final'), $whatsapp, $nota, $this->rh);
        }
        $linhas = $this->banco->linhas("SELECT * FROM voluntario_registro WHERE acao = 'atividade.mudar' AND JSON_CONTAINS_PATH(campos, 'one', '$.grupo_whatsapp') ORDER BY registro_id");
        $this->assertSame(['entrou', 'mudou', 'saiu'], array_map(static fn(array $l) => json_decode($l['campos'], true)['grupo_whatsapp'], $linhas));
        $this->assertSame([['nota' => 'Traga água'], ['nota' => 'Traga chapéu'], ['nota' => null]], array_map(static fn(array $l) => json_decode($l['depois'], true), $linhas));
        $this->assertSame([(int) $this->rh->getUserId()], array_values(array_unique(array_map(intval(...), array_column($linhas, 'autor_id')))));
        $this->assertStringNotContainsString('ZZsegredo', json_encode($linhas));
    }

    /** Next year's round copies the activities of this one. The notes come along. The groups do not: the people in them are this year's. */
    public function testCopyingARound(): void
    {
        $this->escrever();
        $r = $this->s->rodadas;
        $nova = $r->salvarRodada($this->campanha, 'nova', ['nome' => 'Nova', 'conclusao' => 'presenca', 'inicio' => '2099-05-01', 'fim' => '2099-05-02'], null);
        $r->clonarAtividades($this->rodada, $nova, null);
        $this->assertSame([[null, null, 'Chegue às 7h', 'Traga trena', null], []], [
            array_column($this->s->orientacoes->listar($nova, $this->rh), 'nota'), array_values(array_filter(array_column($this->s->orientacoes->listar($nova, $this->rh), 'whatsapp'))),
        ]);
    }
}
