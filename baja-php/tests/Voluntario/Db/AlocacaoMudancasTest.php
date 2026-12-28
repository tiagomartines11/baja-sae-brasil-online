<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use PHPUnit\Framework\Attributes\Group;

/**
 * Changing the plan when people are already in it (BAJAAPP-119): the hours of
 * a normal day, and a line of the demand with people on it.
 *
 *     what changes            what HR has to know first
 *     ----------------------------------------------------------------------
 *     normal hours            how many people would have to confirm again
 *     a line's hours          who can no longer make it, by name. Needs a reason
 *     a line's activities     the same; and refused while somebody on it is
 *                             kept away from the new one
 *     a line's day            never. Make another line
 */
#[Group('voluntarios')]
final class AlocacaoMudancasTest extends AlocacaoDbTestCase
{
    /** The data of a line, as the page would send it back, with something changed. */
    private function dados(string|array $atividades, string $dia, array $mais = []): array
    {
        return $mais + ['atividades' => array_map($this->local(...), (array) $atividades), 'dia' => $dia, 'quantidade' => 5];
    }

    /**
     * Ana confirmed Wednesday, Bia was told and did not answer, Caio was told
     * nothing, and Davi is on a line with hours of its own. New normal hours
     * would make two people confirm again. HR is told before, and has to say yes.
     */
    public function testNewNormalHours(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio, 'Davi' => $davi] = $this->comLugar(['Ana' => [self::QUA], 'Bia' => null, 'Caio' => null, 'Davi' => null]);
        $linha = $this->linha('projeto', self::QUA, 3);
        foreach ([$ana, $bia, $caio] as $c) {
            $this->por($c, $linha);
        }
        $this->por($davi, $this->linha('final', self::QUA, 1, ['inicio' => '08:00', 'fim' => '18:00']));
        $this->mandar($ana, $bia, $davi);
        $this->confirmar($ana);
        $this->confirmar($davi);

        $this->assertSame(['linhas' => 1, 'pessoas_fora' => 0, 'confirmar_de_novo' => 2, 'ja_confirmadas' => 1], $this->s->ajustes->previaHoras($this->rodada, '07:00', '18:00', $this->gerente));
        $this->assertSame(['linhas' => 0, 'pessoas_fora' => 0, 'confirmar_de_novo' => 0, 'ja_confirmadas' => 0], $this->s->ajustes->previaHoras($this->rodada, '08:00', '18:00', $this->gerente), 'no change');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->ajustes->previaHoras($this->rodada, '18:00', '08:00', $this->gerente));

        $recusa = $this->recusa(Recusado::CONFIRMAR, fn() => $this->s->ajustes->mudarHoras($this->rodada, '07:00', '18:00', $this->rh));
        $this->assertStringContainsString('2 pessoa(s) já receberam', $recusa->getMessage());
        $this->assertSame('confirmada', $this->situacao($ana));

        $this->s->ajustes->mudarHoras($this->rodada, '07:00', '18:00', $this->rh, mesmoAssim: true);
        $this->assertSame(['mudou', 'mudou', 'nunca_enviada', 'confirmada'], array_map($this->situacao(...), [$ana, $bia, $caio, $davi]));
        $this->mandar($ana);
        $this->assertSame([self::QUA . ' 07:00:00', null], [$this->minha($ana)['dias'][0]['inicio'], $this->minha($ana)['resposta']]);
        // Bia was already due another version, so another change is nothing new for her. Only Ana counts.
        $this->assertSame(1, $this->s->ajustes->previaHoras($this->rodada, '06:00', '18:00', $this->rh)['confirmar_de_novo']);
    }

    /** Ana can come from 08:00 to 18:00 and Bia at any time. Starting at 07:00, Ana no longer fits: HR sees her name, and says why she stays. */
    public function testNewHoursOfALineWithPeople(): void
    {
        $ana = $this->aprovada('Ana Teste', [[self::QUA . ' 08:00', self::QUA . ' 18:00']]);
        $bia = $this->aprovada('Bia Teste');
        $this->preparar(5);
        $linha = $this->linha('projeto', self::QUA, 2);
        $this->selecionarEPublicar();
        $this->mandar($bia);
        $novo = $this->dados('projeto', self::QUA, ['inicio' => '07:00', 'fim' => '12:00']);

        $this->assertSame([
            'nao_cabem' => [['candidatura_id' => $ana, 'nome' => 'Ana Teste', 'avisos' => ['Fora dos dias ou horários que a pessoa informou.']]], 'impedem' => [], 'confirmar_de_novo' => 1,
        ], $this->s->demandas->previa($linha, $novo, $this->gerente));
        $recusa = $this->recusa(Recusado::CONFIRMAR, fn() => $this->s->demandas->salvar($this->rodada, $linha, $novo, $this->gerente));
        $this->assertStringNotContainsString('Ana', $recusa->getMessage());
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->demandas->salvar($this->rodada, $linha, $novo, $this->gerente, mesmoAssim: true));
        $this->s->demandas->salvar($this->rodada, $linha, $novo, $this->gerente, 'Ana chega cedo', mesmoAssim: true);

        $this->assertSame('mudou', $this->situacao($bia));
        $this->assertSame('Ana chega cedo [Confirmado: 1 pessoa(s) desta linha não cabem mais nela.]', $this->s->demandas->mudancas($linha, $this->rh)[0]['motivo']);
        // What HR already knows about Ana is not asked again.
        $this->s->demandas->salvar($this->rodada, $linha, $this->dados('projeto', self::QUA, ['inicio' => '07:00', 'fim' => '13:00']), $this->gerente);
        // Whoever leads the activity sees the change, and not the note.
        $leo = $this->usuarioCom('leo', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        $this->assertSame([null, null, null], array_column($this->s->demandas->mudancas($linha, $leo), 'motivo'));
    }

    /** Ana may not go near Projeto. While she is on the line, it cannot become Projeto, whatever the reason. Moved away, it can. */
    public function testNewActivitiesOfALineWithPeople(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->s->relacoes->restringir($this->relacao($ana), 'Teste', $this->rh, [], [$this->catalogo('projeto')]);
        $linha = $this->linha('final', self::QUA, 2);
        $this->por($ana, $linha);
        $this->por($bia, $linha);
        $novo = $this->dados(['final', 'projeto'], self::QUA);
        $this->assertSame([['candidatura_id' => $ana, 'nome' => 'Ana Teste']], $this->s->demandas->previa($linha, $novo, $this->rh)['impedem']);
        $this->recusa(Recusado::EM_USO, fn() => $this->s->demandas->salvar($this->rodada, $linha, $novo, $this->rh, 'porque sim', mesmoAssim: true));
        $this->s->alocacoes->tirar($ana, $linha, Lugar::nenhum(), new Mudanca($this->rh));
        $this->s->demandas->salvar($this->rodada, $linha, $novo, $this->rh);
        $this->assertSame(['Final', 'Projeto'], array_column($this->s->demandas->listar($this->rodada, $this->rh)[0]['atividades'], 'nome'));
        $this->assertSame([$linha], $this->lugares($bia));
    }

    /** The day, whom it asks for (Comitê or a rank) and the credential stay as they are, and there is never less room than people. Whoever leads the activity changes only the note and the quantity. */
    public function testWhatNeverChanges(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $linha = $this->linha('projeto', self::QUA));
        $credencial = $this->s->cadastros->idDoCodigo('tipo_credencial', 'ZZEXEMPLO', 'local');
        foreach ([['dia' => self::QUI], ['cargo_id' => $this->cargo('assessor')], ['comite' => true], ['tipo_credencial_id' => $credencial]] as $mudanca) {
            $this->recusa(Recusado::EM_USO, fn() => $this->s->demandas->salvar($this->rodada, $linha, $this->dados('projeto', self::QUA, $mudanca), $this->rh, 'porque sim', mesmoAssim: true));
            $this->recusa(Recusado::EM_USO, fn() => $this->s->demandas->previa($linha, $this->dados('projeto', self::QUA, $mudanca), $this->rh));
        }
        $leo = $this->usuarioCom('leo', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        $this->recusa(Recusado::EM_USO, fn() => $this->s->demandas->salvar($this->rodada, $linha, $this->dados('projeto', self::QUA, ['inicio' => '09:00', 'fim' => '12:00']), $leo));
        $this->s->demandas->salvar($this->rodada, $linha, $this->dados('projeto', self::QUA, ['nota' => 'Levar capacete']), $leo);
        $this->recusa(Recusado::EM_USO, fn() => $this->s->demandas->fechar($linha, $this->rh));
        $this->assertSame([$linha], $this->lugares($ana));
    }

    /**
     * Leo leads Projeto. He has to know that Ana stays away from "Equipe
     * Inventada", so that he does not put her to judge it. Only the name of
     * the team: not why, and not for people on other activities.
     */
    public function testWhatTheLeaderKnowsAboutTeams(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio] = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        foreach ([$ana, $caio] as $c) {
            $this->s->relacoes->restringir($this->relacao($c), 'A irmã corre lá', $this->rh, ['Equipe Inventada'], []);
        }
        $linha = $this->linha('projeto', self::QUA, 2);
        $this->por($ana, $linha);
        $this->por($bia, $linha);
        $this->por($caio, $this->linha('final', self::QUA));
        $leo = $this->usuarioCom('leo', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        $itens = $this->s->candidatos->daAtividade($this->local('projeto'), $leo)->itens;
        $this->assertSame([$ana => ['Equipe Inventada'], $bia => []], array_column($itens, 'longe_de', 'candidatura_id'));
        $this->assertStringNotContainsString('irmã', json_encode($itens, JSON_UNESCAPED_UNICODE));
    }
}
