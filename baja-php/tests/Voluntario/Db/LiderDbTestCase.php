<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Rbac\Authorization;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;

/**
 * Base of the tests about what somebody who leads an activity may do in the
 * allocation (BAJAAPP-174).
 *
 * THE SCENE. It is the week of the event, Wednesday 18 to Saturday 21 March
 * 2099. Leo leads Segurança, so the two tents below it are his too:
 *
 *     Segurança (Leo leads it)
 *       Tenda 1        2 people asked for on Wednesday:  Ana, Bia
 *       Tenda 2        1 person asked for on Wednesday:  Caio
 *     Projeto          1 person asked for on Wednesday:  Davi
 *
 * Every place is taken, and HR told everybody what they do. The volunteers do
 * not see the tents: all three read "Segurança" on their pages.
 */
abstract class LiderDbTestCase extends AlocacaoDbTestCase
{
    use ForumInventado;

    /** @var array<string, int> first name => candidacy */
    protected array $gente;
    protected int $tenda1;
    protected int $tenda2;
    protected int $projeto;
    protected User $leo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->atividadeNova('seguranca-2', 'Tenda 2', 'seguranca');
        $this->gente = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null, 'Davi' => null]);
        $this->tenda1 = $this->linha('seguranca-1', self::QUA, 2);
        $this->tenda2 = $this->linha('seguranca-2', self::QUA);
        $this->projeto = $this->linha('projeto', self::QUA);
        foreach (['Ana' => $this->tenda1, 'Bia' => $this->tenda1, 'Caio' => $this->tenda2, 'Davi' => $this->projeto] as $nome => $linha) {
            $this->por($this->gente[$nome], $linha);
        }
        $this->mandar(...array_values($this->gente));
        $this->leo = $this->lider('Leo', 'seguranca');
        $this->as('10:00', '2099-03-17');
        $this->esvaziarFila();
    }

    /** One more activity of the competition, hidden from the volunteers unless $mostrar. */
    protected function atividadeNova(string $codigo, string $nome, ?string $acima, bool $mostrar = false): void
    {
        $catalogo = $this->s->cadastros->salvar('atividade_catalogo', 'ZZEXEMPLO', $codigo, ['nome' => $nome], null, $acima);
        $this->s->rodadas->salvarAtividade($this->rodada, $catalogo, ['mostrar_ao_voluntario' => $mostrar, 'ordem' => 90], null);
    }

    /** From now on the volunteers see this activity by its name. */
    protected function mostrar(string $codigo): void
    {
        $this->s->rodadas->salvarAtividade($this->rodada, $this->catalogo($codigo), ['mostrar_ao_voluntario' => true], null);
    }

    /** Somebody HR appoints to lead this activity. They get a login, and the role until the last day of the event. */
    protected function lider(string $nome, string $atividade): User
    {
        $usuario = 'zzrbac_' . strtolower($nome);
        $this->assertTrue($this->s->lideres->nomear($this->local($atividade), $this->comConta("$nome Teste", $usuario), $this->rh));
        return $this->login($usuario);
    }

    /** Now it is this hour. A page is a new request each time, so what was read before is forgotten. */
    protected function as(string $hora, string $dia = self::QUA): void
    {
        $this->clock->moveTo("$dia $hora:00");
        $this->novaRequisicao();
        Authorization::useServices($this->rbac);
    }

    /** Moves somebody as Leo does on his page: he touches the person, and then the activity. @return array<string, mixed> see Alocacoes' "Feito" */
    protected function mover(string $nome, string $para, bool $confirmou = false, array $trabalhouAte = [], bool $ensaio = false, ?string $impressao = null, ?User $quem = null): array
    {
        return $this->s->alocacaoLider->mover($this->gente[$nome], $this->lugares($this->gente[$nome])[0], $this->local($para), Mudanca::doLider($quem ?? $this->leo, $confirmou, $trabalhouAte, $ensaio, $impressao));
    }

    /** HR moves somebody, with whatever reason is needed, and tells nobody. */
    protected function rhMove(string $nome, string $para, string $dia = self::QUA): void
    {
        $this->s->alocacoes->mover($this->gente[$nome], $this->lugares($this->gente[$nome])[0], Lugar::atividade($this->local($para), $dia), new Mudanca($this->gerente, 'Combinado com a pessoa', mesmoAssim: true));
    }

    /** In which activities this person is now, in the order of their places. @return string[] */
    protected function onde(string $nome): array
    {
        return $this->banco->coluna(
            'SELECT COALESCE(a.nome, k.nome) FROM voluntario_alocacao l JOIN voluntario_demanda_atividade x USING (demanda_id) JOIN voluntario_atividade a USING (atividade_id) JOIN atividade_catalogo k USING (atividade_catalogo_id)
             WHERE l.candidatura_id = ? AND l.encerrada_em IS NULL ORDER BY l.alocacao_id, x.ordem',
            [$this->gente[$nome]]
        );
    }
}
