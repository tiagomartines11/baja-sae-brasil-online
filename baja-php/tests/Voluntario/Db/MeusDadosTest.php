<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\SigilosasGuardadas;
use PHPUnit\Framework\Attributes\Group;

/** What the first page shows to anybody, and what a person sees about themselves (BAJAAPP-119). */
#[Group('voluntarios')]
final class MeusDadosTest extends InscricaoDbTestCase
{
    /** The first page, with no login: the campaign, and the rounds that are open, with dates. The event's name appears once it is linked. */
    public function testOpenCampaigns(): void
    {
        $this->s->rodadas->salvarRodada($this->campanha, 'fechada', ['nome' => 'Rodada fechada', 'conclusao' => 'entrega', 'inicio' => '2099-02-01', 'fim' => '2099-02-10']);
        [$aberta] = $this->s->campanhas->abertas('ZZEXEMPLO');
        $this->assertSame('exemplo-2099', $aberta['codigo']);
        $this->assertSame([['rodada_id' => $this->rodada, 'codigo' => 'presencial', 'nome' => 'Competição', 'conclusao' => 'presenca', 'inicio' => '2099-03-18', 'fim' => '2099-03-21', 'evento' => 'Evento de teste']], $aberta['rodadas']);
        $this->clock->moveTo('2099-01-21 00:00:00');
        $this->assertSame([], $this->s->campanhas->abertas('ZZEXEMPLO'));
    }

    /** Ana's own page, after registering. What HR wrote for itself is not in it. */
    public function testWhatAnaSees(): void
    {
        $candidatura = $this->selecionada('Ana Teste');
        $ana = (int) $this->banco->valor("SELECT pessoa_id FROM pessoa WHERE nome = 'Ana Teste'");
        $this->cadastrar($ana, ['tem-cpf' => true, 'cpf' => self::cpf('123123123'), 'areas' => ['mecanica'], 'vinculo-equipe' => 'Fui da Equipe Inventada']);
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->s->relacoes->naoElegivel($this->s->relacoes->ler($ana, 'ZZEXEMPLO')['relacao_id'], 'Decisão interna', $rh);
        $this->s->analiseCadastros->aprovar($this->s->cadastroVoluntario->ler('ZZEXEMPLO', $ana)['cadastro_id'], $this->s->cadastros->idDoCodigo('cargo', 'ZZEXEMPLO', 'assessor'), $rh, motivo: 'Anotação interna');

        $d = $this->s->meusDados->ler($ana, 'ZZEXEMPLO');
        $this->assertSame(['Ana Teste', '11 91111-1111'], [$d['contato']['nome'], $d['contato']['telefone']]);
        $this->assertSame([['email' => 'ana@exemplo.invalid', 'principal' => true]], array_map(static fn(array $e) => array_diff_key($e, ['confirmado' => 0]), $d['emails']));
        $this->assertSame(['graduacao', 2090], [$d['formacoes'][0]['nivel'], $d['formacoes'][0]['ano_conclusao']]);
        $this->assertSame([[], 'Fui da Equipe Inventada'], [$d['vinculos'], $d['relacao_equipes']]);
        $this->assertCount(1, $d['areas']);
        $this->assertSame([false, true, []], [$d['identidade_conferida'], $d['recebe_convites'], $d['guardadas']]);
        $this->assertStringNotContainsString(self::cpf('123123123'), json_encode($d));
        $this->assertNotNull($d['cpf']);
        $this->assertStringNotContainsString('interna', json_encode($d));

        $this->s->cpf->conferirIdentidade($ana, 'presencial', $rh->getUserId());
        $this->s->convites->pararDe($ana);
        $this->s->retencao->definir(SigilosasGuardadas::RETENCAO, 365, null);
        $item = $this->item('alimentacao');
        $this->s->itens->responder($item, $candidatura, $this->s->itens->formulario($item, $candidatura)['versao_id'], ['restricao' => ['valor' => ['vegana', 'gluten'], 'consentimento' => true]], true);
        $d = $this->s->meusDados->ler($ana, 'ZZEXEMPLO');
        $this->assertSame([true, false], [$d['identidade_conferida'], $d['recebe_convites']]);
        $this->assertSame([['programa_id' => 'ZZEXEMPLO', 'pergunta' => 'Você tem alguma restrição alimentar?', 'resposta' => 'Vegana, Sem glúten', 'guardada_em' => self::ABERTA, 'apaga_em' => '2100-01-10 10:00:00']], $d['guardadas']);
        $this->s->guardadas->apagar($ana);
        $this->assertSame([], $this->s->meusDados->ler($ana, 'ZZEXEMPLO')['guardadas']);
    }
}
