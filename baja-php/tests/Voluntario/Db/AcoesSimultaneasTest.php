<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * Two people of HR who press a button at the same instant (BAJAAPP-119).
 *
 * There is one place left, and each of them gives it to somebody else. The
 * second one has to wait for the first, and then see what the first one did:
 *
 *     Rita   gives it to Ana    ok
 *     Rui    gives it to Bia    "this place was taken meanwhile"
 */
#[Group('voluntarios')]
final class AcoesSimultaneasTest extends SelecaoDbTestCase
{
    use AcoesSimultaneas;

    /** Four people wait, and the round has room for one more. Only one of the four calls goes through. */
    public function testCallingFromTheWaitlist(): void
    {
        $gente = array_map(fn(string $nome) => $this->aprovada("$nome Teste"), ['Ana', 'Bia', 'Caio', 'Davi', 'Eva']);
        $this->preparar(1);
        $this->linha('projeto', self::QUA);
        $this->selecionarEPublicar();
        $this->s->ajustes->mudarLimite($this->rodada, 2, $this->rh);
        $esperam = array_values(array_filter($gente, fn(int $c) => $this->estado($c) === 'lista_de_espera'));
        $this->assertCount(4, $esperam);

        $this->assertSame(['estado' => 3, 'ok' => 1], $this->aoMesmoTempo(array_map(static fn(int $c) => ['candidatos', 'chamar', [$c, [], 'falta gente', '@']], $esperam)));
        $this->assertSame(2, $this->quantas('voluntario_candidatura', "rodada_id = $this->rodada AND estado = 'selecionado'"));
    }

    /** The round asks for two approvals, and both people approve at the same instant. The one who comes second is the second approval, so the selection takes effect. */
    public function testTwoApprovals(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $this->preparar(1);
        $this->linha('projeto', self::QUA);
        $this->s->ajustes->mudarAprovacoes($this->rodada, 2, $this->rh);
        $selecao = $this->s->selecoes->rodar($this->rodada, $this->rh, 'semente');
        $rui = $this->usuarioCom('rui', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));

        $visto = $this->s->selecoes->ler($selecao, $this->rh)['impressao']; // Both have the same result on screen.
        $this->assertSame(['ok' => 2], $this->aoMesmoTempo([['selecoes', 'aprovar', [$selecao, '@', $visto]], ['selecoes', 'aprovar', [$selecao, '@', $visto], $rui]]));
        $this->assertSame('aprovada', $this->banco->valor('SELECT estado FROM voluntario_selecao WHERE selecao_id = ?', [$selecao]));
        $this->assertSame('selecionado', $this->estado($ana));
    }
}
