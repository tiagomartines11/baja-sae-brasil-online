<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Disponibilidade;
use Baja\Voluntario\Formulario\RespostasInvalidas;
use PHPUnit\Framework\Attributes\Group;

/**
 * Saving the sign-up while typing, on more than one device (BAJAAPP-119).
 *
 * Ana starts her sign-up on the phone and goes on at the computer. The page
 * of each device only knows what formulario() gave it. In these tests the
 * form also asks about her health, which is a sensitive answer: it is never
 * given back to a page. The page only knows that there is one saved
 * ("guardadas"), and asks to keep it with {"manter": true}.
 */
#[Group('voluntarios')]
final class RascunhosTest extends InscricaoDbTestCase
{
    private const MANTER = ['manter' => true];
    private const SAUDE = ['valor' => 'Alergia inventada', 'consentimento' => true];

    private int $ana;
    private array $arquivo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->arquivo = self::exemplo('inscricao.json');
        $i = array_search('inscricao', array_column($this->arquivo['formularios'], 'codigo'), true);
        $this->arquivo['formularios'][$i]['secoes'][] = ['titulo' => 'Saúde', 'perguntas' => [['codigo' => 'saude', 'tipo' => 'texto_curto', 'enunciado' => 'Algo?', 'sensivel' => true, 'texto' => 'consentimento-alimentar']]];
        $this->carregar($this->arquivo);
        $this->ana = $this->pronta('Ana Teste');
    }

    private function salvar(array $respostas, ?int $anterior): array
    {
        return $this->s->inscricoes->salvarRascunho($this->campanha, $this->ana, $respostas, $anterior);
    }

    private function tela(): array
    {
        return $this->s->inscricoes->formulario($this->campanha, $this->ana);
    }

    /** What is stored as her answer about health, in the form the page shows now. */
    private function saude(): ?string
    {
        return $this->s->envios->sigilosasDaPropriaPessoa($this->tela()['salvo']['envio_id'])['saude'];
    }

    /** The phone saves the answer about health. The computer never sees it, saves twice with "keep it", and sends. It arrives, still encrypted, and the draft's copy is gone. */
    public function testASensitiveAnswerSurvivesAnotherDevice(): void
    {
        $this->assertSame([null, []], [$this->tela()['salvo'], $this->tela()['guardadas']]);
        $salvo = $this->salvar(['saude' => self::SAUDE], null);
        $this->assertSame([self::ABERTA, []], [$salvo['em'], $salvo['erros']]);

        $tela = $this->tela();
        $this->assertSame([['envio_id' => $salvo['envio_id'], 'estado' => 'rascunho', 'em' => self::ABERTA], ['saude']], [$tela['salvo'], $tela['guardadas']]);
        $this->assertStringNotContainsString('Alergia', json_encode($tela));
        $this->assertStringNotContainsString('Alergia', json_encode([$this->banco->linhas('SELECT * FROM voluntario_resposta'), $this->banco->linhas('SELECT * FROM voluntario_resposta_sigilosa')], JSON_INVALID_UTF8_SUBSTITUTE));
        $id = $salvo['envio_id'];
        foreach (['um', 'dois'] as $texto) {
            $id = $this->salvar(['saude' => self::MANTER, 'observacoes' => $texto], $id)['envio_id'];
        }
        $this->inscrever($this->ana, ['saude' => self::MANTER]);
        $this->assertSame(['Alergia inventada', 1], [$this->saude(), $this->quantas('voluntario_resposta_sigilosa')]);
        $this->assertSame(['saude'], $this->tela()['guardadas'], 'also after sending, when she comes back to correct something');
    }

    /** Blank means blank: she deleted it. "Keep it" with nothing saved is a blank too. */
    public function testABlankIsNotKeep(): void
    {
        $id = $this->salvar(['saude' => self::SAUDE], null)['envio_id'];
        $this->salvar(['observacoes' => 'Oi'], $id);
        $this->assertSame([], $this->tela()['guardadas']);
        $this->inscrever($this->ana, ['saude' => self::MANTER]);
        $this->assertNull($this->saude());
    }

    /**
     * The phone and the computer both opened the page. The computer saves.
     * Now the phone saves what it had: refused, and the computer's text stays.
     * The same when the computer already sent the form.
     */
    public function testAnOldScreenDoesNotOverwrite(): void
    {
        $celular = $this->salvar(['observacoes' => 'Celular'], null)['envio_id'];
        $this->salvar(['observacoes' => 'Computador'], $celular);
        foreach ([$celular, null] as $velho) {
            $this->recusa(Recusado::DESATUALIZADO, fn() => $this->salvar(['observacoes' => 'Celular'], $velho));
        }
        $this->assertSame('Computador', $this->tela()['valores']['observacoes']);

        $computador = $this->tela()['salvo']['envio_id'];
        $this->inscrever($this->ana);
        $this->recusa(Recusado::DESATUALIZADO, fn() => $this->salvar(['observacoes' => 'Celular'], $computador));
        $this->assertSame('enviado', $this->tela()['salvo']['estado']);
        $this->salvar(['observacoes' => 'De novo'], $this->tela()['salvo']['envio_id']);
        $this->assertSame('De novo', $this->tela()['valores']['observacoes']);
    }

    /**
     * Two things may say other days: the form Ana filled in and the days on
     * record. While she is typing, her draft wins. Once it is sent, the
     * record does: HR may have corrected it since.
     */
    public function testTheNewestWins(): void
    {
        $dias = static fn(string $inicio): array => ['periodos' => [['inicio' => "$inicio 08:00", 'fim' => "$inicio 18:00"]]];
        $dia = fn(): string => substr($this->tela()['valores']['quando']['periodos'][0]['inicio'], 0, 10);
        $candidatura = $this->inscrever($this->ana, ['quando' => $dias('2099-03-18')]);
        $this->salvar(['rodadas' => ['presencial'], 'quando' => $dias('2099-03-19')], $this->tela()['salvo']['envio_id']);
        $this->assertSame('2099-03-19', $dia());
        $this->inscrever($this->ana, ['quando' => $dias('2099-03-20')]);
        $this->s->candidaturas->gravarDisponibilidade($candidatura, Disponibilidade::de([['inicio' => '2099-03-21 08:00:00', 'fim' => '2099-03-21 18:00:00', 'nota' => null]]));
        $this->assertSame('2099-03-21', $dia());
    }

    /** One wrong answer: it is named, and the others are saved. */
    public function testAWrongAnswerDoesNotLoseTheOthers(): void
    {
        $salvo = $this->salvar(['observacoes' => 'Chego tarde', 'rodadas' => ['presencial'], 'preferencia' => ['inventada'], 'saude' => ['valor' => 'Alergia inventada', 'consentimento' => false]], null);
        $this->assertSame(['preferencia', 'saude'], array_keys($salvo['erros']));
        $this->assertStringNotContainsString('Alergia', json_encode($salvo['erros']));
        $this->assertSame(['rodadas' => ['presencial'], 'observacoes' => 'Chego tarde'], $this->tela()['valores']);
        $this->assertSame([], $this->tela()['guardadas']);
    }

    /** The server lost its key. The sensitive answer cannot be kept, and is named; everything else is saved. */
    public function testWithoutTheKeyOnlyTheSensitiveAnswerIsLeftOut(): void
    {
        self::usarChave(null);
        $salvo = $this->salvar(['observacoes' => 'Oi', 'saude' => self::SAUDE], null);
        $this->assertSame(['saude'], array_keys($salvo['erros']));
        $this->assertSame('Oi', $this->tela()['valores']['observacoes']);
        self::usarChave('a');
    }

    /** HR publishes another text to consent to. The consent Ana gave does not count for it, so her answer is not kept and she is asked again. */
    public function testAnotherTextToConsentTo(): void
    {
        $this->inscrever($this->ana, ['saude' => self::SAUDE]);
        foreach ($this->arquivo['textos'] as &$texto) {
            $texto['versao'] = $texto['codigo'] === 'consentimento-alimentar' ? '3' : $texto['versao'];
        }
        $this->carregar($this->arquivo);
        $this->assertSame([], $this->tela()['guardadas']);
        $this->inscrever($this->ana, ['saude' => self::MANTER]);
        $this->assertNull($this->saude());
    }

    /** "Keep it" is only for what never goes back to the page. */
    public function testKeepOnAnOrdinaryQuestion(): void
    {
        $this->assertSame(['observacoes'], array_keys($this->salvar(['observacoes' => self::MANTER], null)['erros']));
        $this->expectException(RespostasInvalidas::class);
        $this->inscrever($this->ana, ['observacoes' => self::MANTER]);
    }

    /** She never sent it. After the period of the sign-up's answers, what she had typed goes away, the sensitive part too. */
    public function testAnAbandonedDraftIsDeleted(): void
    {
        $this->salvar(['saude' => self::SAUDE], null);
        $this->s->retencao->definir('inscricao', 30, null);
        $this->clock->moveTo('2099-04-20 10:00:00'); // Thirty days after the last day of the event.
        $this->assertSame(0, $this->s->retencao->aplicar(true)['inscricao']['linhas']);
        $this->clock->moveTo('2099-04-22 10:00:00');
        $this->assertSame(1, $this->s->retencao->aplicar(true)['inscricao']['linhas']);
        $this->assertSame([0, 0], [$this->quantas('voluntario_envio'), $this->quantas('voluntario_resposta_sigilosa')]);
    }
}
