<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR chooses which activities a round has (BAJAAPP-134).
 *
 * THE CATALOGUE of the program is a tree, and the competition has all of this
 * part of it:
 *
 *     Segurança
 *       Tenda 1            (code "seguranca-1", hidden from volunteers)
 *     Projeto
 *       Suspensão
 *     Final
 *
 * There is also "relatorio", which the competition does not have.
 */
#[Group('voluntarios')]
final class AtividadesRodadaTest extends SelecaoDbTestCase
{
    /** The activities the round has now, by the code of the catalogue. @return array<string, array<string, mixed>> */
    private function tem(): array
    {
        $codigos = array_column($this->banco->linhas("SELECT atividade_catalogo_id, codigo FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO'"), 'codigo', 'atividade_catalogo_id');
        $lista = [];
        foreach ($this->s->atividadesRodada->ler($this->rodada, $this->rh) as $a) {
            if ($a['atividade_id'] !== null) {
                $lista[$codigos[$a['atividade_catalogo_id']]] = $a;
            }
        }
        return $lista;
    }

    /** Saves the page with these taken away, and these others added or changed. */
    private function mudar(array $tirar = [], array $mudar = [], ?\Baja\Model\User $quem = null): void
    {
        $ficam = [];
        foreach ($mudar + array_diff_key($this->tem(), array_flip($tirar)) as $codigo => $a) {
            $ficam[$this->catalogo($codigo)] = ['mostrar_ao_voluntario' => $a['mostrar_ao_voluntario'], 'avalia_equipes' => $a['avalia_equipes']];
        }
        $this->s->atividadesRodada->mudar($this->rodada, $ficam, $quem ?? $this->rh);
    }

    /** One more, one changed, one gone. The others keep their number: people's choices point at it. */
    public function testAddingChangingAndTakingAway(): void
    {
        $antes = $this->tem();
        $this->assertArrayNotHasKey('relatorio', $antes);
        $this->mudar(['seguranca'], ['relatorio' => ['mostrar_ao_voluntario' => true, 'avalia_equipes' => false], 'final' => ['mostrar_ao_voluntario' => true, 'avalia_equipes' => true]]);
        $depois = $this->tem();
        $this->assertArrayHasKey('relatorio', $depois);
        $this->assertArrayNotHasKey('seguranca', $depois);
        $this->assertTrue($depois['final']['avalia_equipes']);
        $this->assertSame($antes['final']['atividade_id'], $depois['final']['atividade_id']);
        // "Tenda 1" was under Segurança. It stays, and now hangs from nothing.
        $this->assertSame($antes['seguranca-1']['atividade_id'], $depois['seguranca-1']['atividade_id']);
        $this->assertNull($this->banco->valor('SELECT parent_id FROM voluntario_atividade WHERE atividade_id = ?', [$depois['seguranca-1']['atividade_id']]));
    }

    /**
     * Ana chose Projeto when she signed up, and Bia leads Final. The demand
     * asks for people in Segurança. None of the three can go, and HR reads why.
     */
    public function testWhatSomebodyCountsOnStays(): void
    {
        $this->preparar();
        $ana = $this->inscrita('Ana Teste', respostas: ['preferencia' => ['projeto']]);
        $this->s->rodadas->definirLideres($this->local('final'), [$this->pessoaDe($ana)], null);
        $linha = $this->linha('seguranca', self::QUI);
        $this->assertSame(
            ['1 pessoa a escolheu na inscrição', '1 pessoa a lidera', '1 linha aberta na demanda', null],
            [$this->tem()['projeto']['prende'], $this->tem()['final']['prende'], $this->tem()['seguranca']['prende'], $this->tem()['seguranca-1']['prende']]
        );
        $recusa = $this->recusa(Recusado::EM_USO, fn() => $this->mudar(['projeto', 'final', 'seguranca-1']));
        $this->assertStringContainsString('“Projeto” não pode sair: 1 pessoa a escolheu na inscrição.', $recusa->getMessage());
        $this->assertArrayHasKey('seguranca-1', $this->tem(), 'All or nothing: this one alone could have gone.');

        // HR closed the line, and nobody was ever on it: it goes with the activity.
        $this->s->demandas->fechar($linha, $this->rh);
        $this->mudar(['seguranca']);
        $this->assertArrayNotHasKey('seguranca', $this->tem());
        $this->assertSame(0, $this->quantas('voluntario_demanda', "demanda_id = $linha"));
    }

    /** Sign-up is open, and the form asks "which activities?". Without any to show, nobody could answer: refused, and nothing changed. */
    public function testAnOpenSignUpKeepsSomethingToChoose(): void
    {
        $escondidas = array_map(static fn(array $a) => ['mostrar_ao_voluntario' => false] + $a, $this->tem());
        $this->recusa(Recusado::ESTADO, fn() => $this->mudar(mudar: $escondidas));
        $this->assertTrue($this->tem()['projeto']['mostrar_ao_voluntario']);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->mudar(array_keys($this->tem())));
    }

    /** Open: only HR of volunteers. A draft: whoever prepares, too. */
    public function testWhoMayChangeThem(): void
    {
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->mudar(['seguranca-1'], quem: $this->gerente));
        $this->s->campanhas->mudarEstado($this->campanha, 'rascunho', null);
        $this->mudar(['seguranca-1'], quem: $this->gerente);
        $this->assertArrayNotHasKey('seguranca-1', $this->tem());
    }
}
