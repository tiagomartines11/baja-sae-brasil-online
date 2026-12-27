<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Selecao\RegrasInvalidas;
use PHPUnit\Framework\Attributes\Group;

/**
 * Writing and publishing the rules of a round, and the requests of head
 * judges (BAJAAPP-119). What each rule does is in MotorTest, and what a wrong
 * one looks like in DefinicaoRegrasTest: neither needs a database.
 */
#[Group('voluntarios')]
final class RegrasPedidosTest extends SelecaoDbTestCase
{
    private const TEXTO = 'Quem se formou há menos de 2 anos não participa.';

    /** A draft is written over; a published version never changes, and the next one gets the next number. */
    public function testDraftAndPublished(): void
    {
        $this->assertSame(['rascunho' => null, 'publicada' => null], $this->s->regras->ler($this->rodada, $this->gerente));
        $primeira = $this->s->regras->salvar($this->rodada, ['reserva_novatos' => 5], $this->gerente);
        $this->assertSame($primeira, $this->s->regras->salvar($this->rodada, ['reserva_novatos' => 10], $this->gerente));
        $this->assertNull($this->s->regras->ler($this->rodada, $this->gerente)['publicada']);
        $this->s->regras->publicar($primeira, $this->rh);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->regras->publicar($primeira, $this->rh));

        $segunda = $this->s->regras->salvar($this->rodada, ['reserva_novatos' => 20], $this->gerente);
        $ler = $this->s->regras->ler($this->rodada, $this->gerente);
        $this->assertSame([$segunda, 2, 20], [$ler['rascunho']['versao_id'], $ler['rascunho']['numero'], $ler['rascunho']['definicao']['reserva_novatos']]);
        $this->assertSame([$primeira, 1, 10, 'zzrbac_rh'], [$ler['publicada']['versao_id'], $ler['publicada']['numero'], $ler['publicada']['definicao']['reserva_novatos'], $ler['publicada']['por']]);
    }

    /**
     * HR tries a second version and gives up on it. The published one is the
     * one to work on again. The next draft is number 4, because the
     * other three existed. A draft can be discarded once, and a published version never.
     */
    public function testDiscardingADraft(): void
    {
        $regras = $this->s->regras;
        $so = $regras->salvar($this->rodada, ['reserva_novatos' => 5], $this->gerente);
        $regras->descartar($so, $this->gerente);
        $this->assertSame(['rascunho' => null, 'publicada' => null], $regras->ler($this->rodada, $this->gerente));
        $this->assertContains('Escreva as regras da rodada.', $this->s->selecoes->falta($this->rodada, $this->gerente));

        $publicada = $this->regras(['reserva_novatos' => 10]);
        $rascunho = $regras->salvar($this->rodada, ['reserva_novatos' => 20], $this->gerente);
        $this->recusa(Recusado::ESTADO, fn() => $regras->descartar($publicada, $this->rh));
        $regras->descartar($rascunho, $this->gerente);
        $this->assertSame([null, $publicada], [$regras->ler($this->rodada, $this->gerente)['rascunho'], $regras->maisNova($this->rodada)['versao_id']]);
        foreach ([fn() => $regras->descartar($rascunho, $this->gerente), fn() => $regras->publicar($rascunho, $this->rh)] as $tentar) {
            $this->recusa(Recusado::ESTADO, $tentar);
        }
        $regras->salvar($this->rodada, ['reserva_novatos' => 30], $this->gerente);
        $this->assertSame(4, $regras->ler($this->rodada, $this->gerente)['rascunho']['numero'], '1 and 3 were discarded, 2 is published');
    }

    /** The sign-up page reads the rules in plain words, only of the published version, and only those that have words. */
    public function testWhatEverybodyMayRead(): void
    {
        $regras = ['elegibilidade' => [['tipo' => 'formado_ha', 'anos' => 2, 'texto_publico' => self::TEXTO], ['tipo' => 'formula', 'nome' => 'Situação', 'formula' => "\$situacao != 'suspenso'", 'texto_publico' => null]]];
        $versao = $this->regras($regras, publicar: false);
        $this->assertSame([], $this->s->regras->publicas($this->rodada));
        $this->s->regras->publicar($versao, $this->rh);
        $this->assertSame([self::TEXTO], $this->s->regras->publicas($this->rodada));
    }

    /** The example in scripts/voluntarios-exemplos/ can be saved as it is. */
    public function testTheExample(): void
    {
        $this->regras(self::exemplo('regras.json'));
        $this->assertCount(5, $this->s->regras->ler($this->rodada, $this->rh)['publicada']['definicao']['prioridades']);
    }

    /** A formula may use the program's own credentials. A round that does not exist, or a wrong formula, is told by block. */
    public function testWhatAFormulaMayUse(): void
    {
        $fatos = array_column($this->s->regras->fatos($this->rodada, $this->gerente), null, 'codigo');
        $this->assertSame(['codigo' => 'credencial_local', 'nome' => 'Tem a credencial Equipe local', 'tipo' => 'sim_nao'], array_slice($fatos['credencial_local'], 0, 3));
        foreach ([['ajustes' => ['rodada_anterior' => 'exemplo-2098/nenhuma']], ['prioridades' => [['nome' => 'X', 'formula' => '$credencial_piloto']]]] as $errada) {
            try {
                $this->s->regras->salvar($this->rodada, $errada, $this->rh);
                $this->fail('Accepted.');
            } catch (RegrasInvalidas $e) {
                $this->assertNotSame([], $e->erros);
            }
        }
        $this->assertSame(0, $this->quantas('voluntario_regra_versao'));
    }

    public function testWhoMayWriteAndPublish(): void
    {
        $lider = $this->usuarioCom('lider', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        $outro = $this->usuarioCom('outro', 'volunteer_hr', ScopeNode::programa('AERO'));
        $versao = $this->s->regras->salvar($this->rodada, [], $this->gerente);
        foreach ([$lider, $outro] as $usuario) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->regras->ler($this->rodada, $usuario));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->regras->salvar($this->rodada, [], $usuario));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->regras->descartar($versao, $usuario));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->pedidosChefe->listar($this->rodada, $usuario));
        }
        foreach ([$lider, $outro, $this->gerente] as $usuario) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->regras->publicar($versao, $usuario));
        }
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->regras->publicar(999999999, $this->rh));
    }

    /** The rules take two requests. The third is refused, until one is taken back. */
    public function testRequestsOfHeadJudges(): void
    {
        [$ana, $bia, $caio] = array_map(fn(string $nome) => $this->pessoaDe($this->inscrita($nome)), ['Ana Teste', 'Bia Teste', 'Caio Teste']);
        $this->regras(['desempates' => [['tipo' => 'pedido_do_chefe', 'limite' => 2]]]);
        $pedir = fn(int $pessoa) => $this->s->pedidosChefe->registrar($this->rodada, $pessoa, 'Chefe de Projeto', 'Conhece a planilha', $this->gerente);
        $primeiro = $pedir($ana);
        $this->recusa(Recusado::EM_USO, fn() => $pedir($ana));
        $pedir($bia);
        $this->recusa(Recusado::ESTADO, fn() => $pedir($caio));
        $this->s->pedidosChefe->retirar($primeiro, $this->gerente);
        $pedir($caio);
        $this->assertSame([[$bia, 'Bia Teste', 'Chefe de Projeto', 'zzrbac_gerente'], [$caio, 'Caio Teste', 'Chefe de Projeto', 'zzrbac_gerente']],
            array_map(static fn(array $p) => [$p['pessoa_id'], $p['nome'], $p['solicitante'], $p['quem']], $this->s->pedidosChefe->listar($this->rodada, $this->rh)));

        $this->recusa(Recusado::NAO_EXISTE, fn() => $pedir($this->pessoa('Duda Teste')), 'did not sign up');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->pedidosChefe->registrar($this->rodada, $ana, 'Chefe', ' ', $this->rh), 'no reason');
    }
}
