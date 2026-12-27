<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Voluntario\Formulario\Fatos;
use PHPUnit\Framework\Attributes\Group;

/**
 * The shirt size, asked again for each event (BAJAAPP-135).
 *
 * Shirts are ordered for each event, so the size has to be right that year.
 * The question comes with the size of the profile already chosen. When the
 * answer is another one, the profile changes too, so nobody writes it twice.
 *
 * In the example, it is in the item "camiseta", for whoever has a place, and
 * offers P, M, G and GG. The profile also has PP and XGG.
 */
#[Group('voluntarios')]
final class CamisetaTest extends InscricaoDbTestCase
{
    private int $ana;
    private int $candidatura;

    protected function setUp(): void
    {
        parent::setUp();
        $this->candidatura = $this->selecionada('Ana Teste');
        $this->ana = (int) $this->banco->valor('SELECT pessoa_id FROM voluntario_inscricao JOIN voluntario_candidatura USING (inscricao_id) WHERE candidatura_id = ?', [$this->candidatura]);
    }

    private function noPerfil(): ?string
    {
        return $this->s->pessoas->dados($this->ana)['camiseta'];
    }

    /** The answers the page shows before she types anything. */
    private function preenchida(): array
    {
        return $this->s->itens->preenchimento($this->item('camiseta'), $this->candidatura)['valores'];
    }

    private function responder(string $tamanho): void
    {
        $item = $this->item('camiseta');
        $this->s->itens->responder($item, $this->candidatura, $this->s->itens->formulario($item, $this->candidatura)['versao_id'], ['tamanho' => $tamanho]);
    }

    /** From the profile to the question, and back. */
    public function testItComesFromTheProfileAndGoesBack(): void
    {
        $this->assertArrayNotHasKey('tamanho', array_filter($this->preenchida()), 'She never said, so nothing is chosen.');
        $this->s->pessoas->definir($this->ana, ['camiseta' => 'G']);
        $this->assertSame('G', $this->preenchida()['tamanho']);

        $this->responder('M');
        $this->assertSame('M', $this->noPerfil());
        $this->s->pessoas->definir($this->ana, ['camiseta' => 'GG']);
        $this->assertSame('GG', $this->preenchida()['tamanho'], 'She corrected her profile later: that is the newest.');
    }

    /** She wears PP, and this event has no PP. Nothing is chosen for her. */
    public function testASizeThisEventDoesNotHave(): void
    {
        $this->s->pessoas->definir($this->ana, ['camiseta' => 'PP']);
        $this->assertArrayNotHasKey('tamanho', array_filter($this->preenchida()));
        $this->assertSame(['tamanho'], array_keys($this->errosDe(fn() => $this->responder('PP'))));
        $this->assertSame('PP', $this->noPerfil());
    }

    /** The same question in the sign-up, optional this time. An answer goes to the profile, and no answer takes nothing away. */
    public function testInTheSignUp(): void
    {
        $dados = self::exemplo('inscricao.json');
        foreach ($dados['formularios'] as &$f) {
            if ($f['codigo'] === 'inscricao') {
                $f['secoes'][0]['perguntas'][] = ['codigo' => 'tamanho', 'tipo' => 'escolha', 'enunciado' => 'Camiseta', 'fato' => Fatos::CAMISETA, 'opcoes' => [['codigo' => 'P', 'rotulo' => 'P'], ['codigo' => 'M', 'rotulo' => 'M']]];
            }
        }
        unset($f);
        $this->carregar(['formularios' => array_values(array_filter($dados['formularios'], static fn(array $f) => $f['codigo'] === 'inscricao'))] + ['programa' => 'ZZEXEMPLO', 'textos' => $dados['textos']]);
        $campanha = $this->outraCampanha('zz-outra', 'todos', inicio: '2099-05-01', fim: '2099-05-03');

        $quando = ['quando' => ['periodos' => [['inicio' => '2099-05-02 08:00', 'fim' => '2099-05-02 18:00']]]];
        $this->inscreverPelaPagina($this->ana, $campanha, null, $quando + ['tamanho' => 'P']);
        $this->assertSame('P', $this->noPerfil());
        $this->assertSame('P', $this->s->inscricoes->formulario($campanha, $this->ana)['valores']['tamanho']);
        $this->inscreverPelaPagina($this->ana, $campanha, null, $quando);
        $this->assertSame('P', $this->noPerfil());
    }

    /** A form with a size the profile does not know, or with the wrong type of question, is refused when HR saves it. The other things of the profile stay there. */
    public function testWhatAFormMayAsk(): void
    {
        $pergunta = static fn(array $mudar) => ['secoes' => [['titulo' => 'T', 'perguntas' => [$mudar + ['codigo' => 'tamanho', 'tipo' => 'escolha', 'enunciado' => 'Camiseta', 'fato' => Fatos::CAMISETA, 'opcoes' => [['codigo' => 'M', 'rotulo' => 'M']]]]]]];
        $salvar = fn(array $definicao) => $this->carregar(['programa' => 'ZZEXEMPLO', 'formularios' => [['codigo' => 'zz-teste', 'nome' => 'Teste', 'publicar' => true] + $definicao]]);
        $salvar($pergunta([]));
        foreach ([['opcoes' => [['codigo' => 'medio', 'rotulo' => 'Médio']]], ['tipo' => 'texto_curto', 'opcoes' => null], ['fato' => 'pessoa.telefone']] as $mudar) {
            try {
                $salvar($pergunta(array_filter($mudar)));
                $this->fail('Refused: ' . json_encode($mudar));
            } catch (\Baja\Pessoa\Recusado $e) {
                $this->assertStringContainsString('tamanho', $e->getMessage());
            }
        }
    }
}
