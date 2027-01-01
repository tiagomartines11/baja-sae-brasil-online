<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Unit\Arquivo\FotoTeste;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR changes the photo of a volunteer (BAJAAPP-175).
 *
 * Ana sent a photo that does not do: her face is too far away. Until now HR
 * could only take it away and ask for another. Now HR may also put a better
 * one in its place, and has to say why. Ana reads that beside the new photo,
 * and may send another of her own. Then the note is gone.
 *
 * HOW THESE TESTS LOOK AT PHOTOS. Nobody's photo is here: each one is a square
 * of one colour. Ana sends a red one and HR a blue one, so "blue" means that
 * the photo HR chose is the one that came back.
 */
#[Group('voluntarios')]
final class FotoTrocadaTest extends InscricaoDbTestCase
{
    use AcoesSimultaneas;

    private const CORES = ['red' => [255, 0, 0], 'green' => [0, 255, 0], 'blue' => [0, 0, 255]];
    private const MOTIVO = 'O rosto estava muito longe.';

    private User $rh;
    /** Her registration was sent: HR reaches nobody else. */
    private int $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->carregar(['programa' => 'ZZEXEMPLO', 'cadastro' => ['privacidade' => 'privacidade', 'foto' => 'opcional']]);
        $this->rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->ana = $this->pronta('Ana Teste');
        $this->esvaziarFila();
    }

    private static function quadrado(string $cor): string
    {
        return FotoTeste::lisa(300, 300, 'png', self::CORES[$cor]);
    }

    /** The person sends a photo. @return string its code */
    private function enviar(int $pessoaId, string $cor): string
    {
        return $this->s->fotos->salvar($pessoaId, self::quadrado($cor))['codigo'];
    }

    /** HR changes the photo of the person, with the page open on the photo of now. */
    private function trocar(int $pessoaId, string $cor = 'blue', string $motivo = self::MOTIVO): void
    {
        $this->s->fotos->trocar($pessoaId, self::quadrado($cor), $motivo, $this->codigo($pessoaId), $this->rh, 'ZZEXEMPLO');
    }

    /** Which photo the person has now. Each photo has a code of its own. */
    private function codigo(int $pessoaId): ?string
    {
        return $this->s->fotos->ler($pessoaId)['codigo'];
    }

    /** The colour of the photo the person has now, as the person sees it. */
    private function cor(int $pessoaId): ?string
    {
        $codigo = $this->codigo($pessoaId);
        return $codigo === null ? null : FotoTeste::cor($this->s->fotos->abrir($codigo, 'pequena', $pessoaId, null)['conteudo'], 100, 100);
    }

    /** The reasons the person reads in their profile. @return array{trocada: ?string, removida: ?string} */
    private function lido(int $pessoaId): array
    {
        $cartao = array_column($this->s->voluntariado->situacao($pessoaId, 'ZZEXEMPLO')['cartoes'], null, 'codigo')['foto']['dados'];
        return ['trocada' => $cartao['trocada']['motivo'] ?? null, 'removida' => $cartao['removida']['motivo'] ?? null];
    }

    /** How many files there are in the folder. A photo is two: a large one and a small one. */
    private function arquivos(): int
    {
        return count(glob("$this->pastaDeFotos/fotos/*/*"));
    }

    /** How many of the e-mails about a changed photo were put in the queue, sent or not. */
    private function avisos(): int
    {
        return $this->quantas('voluntario_email', "chave LIKE 'foto:%'");
    }

    // --- What changes, and what does not ---

    /**
     * Ana was selected for the event, and everybody knows it. HR changes her
     * photo:
     *
     *     her photo          the blue one. The red one is gone, as files too
     *     her profile        the reason, and nothing about a removed photo
     *     her registration,
     *     sign-up and place  as they were
     *     what we keep       who did it, when, why, and for which photo
     *
     * Then Ana sends a green one of her own. The reason is not shown any more,
     * and what we keep stays.
     */
    public function testHrChangesIt(): void
    {
        $vermelha = $this->enviar($this->ana, 'red');
        $candidatura = $this->inscrever($this->ana);
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::ELEGIVEL, 'selecao');
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::SELECIONADO, 'selecao');
        $this->publicar();
        $antes = [$this->cadastroDe($this->ana), $this->estado($candidatura), $this->s->inscricoes->ler($this->campanha, $this->ana)];

        $this->clock->moveTo('2099-01-12 15:00:00');
        $this->trocar($this->ana);

        $this->assertSame(['blue', 2], [$this->cor($this->ana), $this->arquivos()]);
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->fotos->abrir($vermelha, 'pequena', $this->ana, null));
        $this->assertSame(['trocada' => self::MOTIVO, 'removida' => null], $this->lido($this->ana));
        $this->assertEquals($antes, [$this->cadastroDe($this->ana), $this->estado($candidatura), $this->s->inscricoes->ler($this->campanha, $this->ana)]);
        $guardado = ['motivo' => self::MOTIVO, 'codigo_novo' => $this->codigo($this->ana), 'autor_id' => $this->rh->getUserId(), 'criado_em' => '2099-01-12 15:00:00'];
        $oQueFica = fn(): ?array => $this->banco->linha('SELECT motivo, codigo_novo, autor_id, criado_em FROM pessoa_foto_remocao WHERE pessoa_id = ?', [$this->ana]);
        $this->assertEquals($guardado, $oQueFica());

        $this->enviar($this->ana, 'green');
        $this->assertSame(['trocada' => null, 'removida' => null], $this->lido($this->ana));
        $this->assertSame(['green', 2], [$this->cor($this->ana), $this->arquivos()]);
        $this->assertEquals($guardado, $oQueFica());
    }

    /** Ana does not want the photo HR chose, and deletes it. She is asked for another as anybody without one, with no note: it was her. */
    public function testThePersonDeletesTheOneHrChose(): void
    {
        $this->enviar($this->ana, 'red');
        $this->trocar($this->ana);
        $this->s->fotos->apagar($this->ana);
        $this->assertSame([null, 0, ['trocada' => null, 'removida' => null]], [$this->codigo($this->ana), $this->arquivos(), $this->lido($this->ana)]);
    }

    /**
     * Without a photo it works too. Ana never sent one. Bia had one, and HR
     * took it away yesterday: now she reads only about the new one.
     */
    public function testSomebodyWithoutAPhoto(): void
    {
        $this->trocar($this->ana);
        $this->assertSame(['blue', ['trocada' => self::MOTIVO, 'removida' => null]], [$this->cor($this->ana), $this->lido($this->ana)]);

        $bia = $this->pronta('Bia Teste');
        $this->enviar($bia, 'red');
        $this->s->fotos->remover($bia, 'Era a foto de um carro.', $this->rh);
        $this->assertSame(['trocada' => null, 'removida' => 'Era a foto de um carro.'], $this->lido($bia));
        $this->trocar($bia, 'green');
        $this->assertSame(['green', ['trocada' => self::MOTIVO, 'removida' => null]], [$this->cor($bia), $this->lido($bia)]);
    }

    /** HR changes it, and later takes away the one it chose. Ana reads the reason of the last thing that happened. */
    public function testHrRemovesTheOneItChose(): void
    {
        $this->trocar($this->ana);
        $this->s->fotos->remover($this->ana, 'Era a foto de outra pessoa.', $this->rh);
        $this->assertSame(['trocada' => null, 'removida' => 'Era a foto de outra pessoa.'], $this->lido($this->ana));
    }

    /**
     * Ana has two records, which HR joined. Her newest photo is the one that
     * counts. HR changes it: both old ones go, and the reason is shown from
     * whichever of the two records somebody asks.
     */
    public function testTwoRecordsOfOnePerson(): void
    {
        $outra = $this->pronta('Ana T.');
        $this->enviar($this->ana, 'red');
        $this->enviar($outra, 'green');
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$this->ana, $outra]);
        $this->novaRequisicao();
        $this->trocar($outra);
        $this->assertSame([2, 'blue', 'blue'], [$this->arquivos(), $this->cor($this->ana), $this->cor($outra)]);
        $this->assertSame([self::MOTIVO, self::MOTIVO], [$this->lido($this->ana)['trocada'], $this->lido($outra)['trocada']]);
    }

    /**
     * HR changed the photo of each of two records, and only then somebody saw
     * that both are Ana and joined them. She has one photo, so she reads one
     * reason: the one of the photo she sees, and not the other.
     */
    public function testEachReasonBelongsToItsPhoto(): void
    {
        $outra = $this->pronta('Ana T.');
        $this->trocar($outra, 'green', 'Motivo da verde.');
        $this->clock->moveTo('2099-01-11 10:00:00');
        $this->trocar($this->ana, 'blue', 'Motivo da azul.');
        $this->clock->moveTo('2099-01-12 10:00:00');
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$this->ana, $outra]);
        $this->novaRequisicao();
        $this->assertSame(['blue', 'Motivo da azul.'], [$this->cor($this->ana), $this->lido($this->ana)['trocada']]);
    }

    // --- What is refused ---

    /** Each of these is refused, and Ana still has her red photo, with no note and no e-mail. */
    public function testWhatIsRefused(): void
    {
        $vermelha = $this->enviar($this->ana, 'red');
        $trocar = fn(string $arquivo, string $motivo = self::MOTIVO, ?User $quem = null) => fn() => $this->s->fotos->trocar($this->ana, $arquivo, $motivo, $vermelha, $quem ?? $this->rh, 'ZZEXEMPLO');

        // Not a picture; a kind of picture we don't take; one that is too small. The same rules as when Ana sends it.
        foreach (['isto não é uma foto', FotoTeste::lisa(300, 300, 'gif'), FotoTeste::lisa(255, 255)] as $arquivo) {
            $daPessoa = $this->errosDe(fn() => $this->s->fotos->salvar($this->ana, $arquivo));
            $this->assertSame(['foto'], array_keys($daPessoa));
            $this->assertSame($daPessoa, $this->errosDe($trocar($arquivo)), 'HR reads what Ana would read.');
        }
        // No reason, and one that is too long.
        foreach (['', "  \n ", str_repeat('a', 501)] as $motivo) {
            $this->assertSame(['motivo'], array_keys($this->errosDe($trocar(self::quadrado('blue'), $motivo))));
        }
        // Who only reads, who manages the volunteers without deciding about them, and HR of another program.
        foreach ([['volunteer_reader', 'ZZEXEMPLO'], ['volunteer_manager', 'ZZEXEMPLO'], ['volunteer_hr', 'AERO']] as $i => [$papel, $programa]) {
            $this->recusa(Recusado::SEM_PERMISSAO, $trocar(self::quadrado('blue'), quem: $this->usuarioCom("outro$i", $papel, ScopeNode::programa($programa))));
        }

        $this->assertSame([$vermelha, 'red', 2], [$this->codigo($this->ana), $this->cor($this->ana), $this->arquivos()]);
        $this->assertSame([0, 0], [$this->quantas('pessoa_foto_remocao'), $this->avisos()]);
    }

    /**
     * HR opened Ana's page and saw the red photo. Before HR pressed the
     * button, something happened to it. What HR decided was about a photo
     * that is not there any more, so nothing is done:
     *
     *     Ana sent a green one     she keeps the green one
     *     Ana deleted it           she still has none
     *     there was none, and
     *     Ana sent her first       she keeps it
     */
    public function testThePhotoChangedMeanwhile(): void
    {
        $vista = $this->enviar($this->ana, 'red');
        $trocar = fn(?string $vista): Recusado => $this->recusa(Recusado::DESATUALIZADO, fn() => $this->s->fotos->trocar($this->ana, self::quadrado('blue'), self::MOTIVO, $vista, $this->rh, 'ZZEXEMPLO'));

        $this->enviar($this->ana, 'green');
        $this->assertStringContainsString('Nada foi feito', $trocar($vista)->getMessage());
        $this->assertSame(['green', 2], [$this->cor($this->ana), $this->arquivos()]);

        $this->s->fotos->apagar($this->ana);
        $trocar($vista);
        $this->assertSame([null, 0], [$this->cor($this->ana), $this->arquivos()]);

        $this->enviar($this->ana, 'red');
        $trocar(null);
        $this->assertSame(['red', 2], [$this->cor($this->ana), $this->arquivos()]);
        $this->assertSame([0, 0], [$this->quantas('pessoa_foto_remocao'), $this->avisos()]);
    }

    /**
     * Rita and Rui, of HR, have Ana's page open, both with the red photo, and
     * both press the button at the same instant. Each of them is a program of
     * its own here, as on the server. The first one changes the photo. The
     * second one waits for that, sees that the photo is another one by now,
     * and is told so. Ana has one photo, one reason and one e-mail.
     */
    public function testTwoPeopleOfHrAtOnce(): void
    {
        $vista = $this->enviar($this->ana, 'red');
        $rui = $this->usuarioCom('rui', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $pedido = static fn(string $cor, string $motivo): array => ['fotos', 'trocar', [0, ['base64' => base64_encode(self::quadrado($cor))], $motivo, $vista, '@', 'ZZEXEMPLO']];
        $rita = $pedido('blue', 'Motivo da Rita.');
        $doRui = [...$pedido('green', 'Motivo do Rui.'), $rui];
        $rita[2][0] = $doRui[2][0] = $this->ana;

        $this->assertSame(['desatualizado' => 1, 'ok' => 1], $this->aoMesmoTempo([$rita, $doRui]));
        $this->novaRequisicao();
        $this->assertSame([2, 1, 1], [$this->arquivos(), $this->quantas('pessoa_foto_remocao'), $this->avisos()]);
        $this->assertSame(['blue' => 'Motivo da Rita.', 'green' => 'Motivo do Rui.'][$this->cor($this->ana)], $this->lido($this->ana)['trocada'], 'the photo and the reason are of the same person of HR');
    }

    // --- The e-mail ---

    /** Ana gets one e-mail. It has the address of the page, and says only that there is news: nothing about a photo, and not the reason. */
    public function testTheEmailSaysOnlyThatThereIsNews(): void
    {
        $this->enviar($this->ana, 'red');
        $this->trocar($this->ana);
        $this->assertSame(['enviado' => 1], $this->enviarFila());
        $this->assertSame(['ana'], $this->para());
        ['assunto' => $assunto, 'corpo' => $corpo] = $this->carteiro->enviados[0];
        $this->assertMatchesRegularExpression('#https?://\S+/voluntarios(\s|$)#', $corpo);
        $this->assertDoesNotMatchRegularExpression('/foto|rosto/i', "$assunto $corpo");
    }

    /**
     * The e-mail waits in a queue. If Ana sends a photo of her own before it
     * goes, there is no news any more, and it is given up. When HR changes the
     * photo twice, only the e-mail about the second time goes.
     */
    public function testNoEmailAboutAPhotoThatIsGone(): void
    {
        $this->trocar($this->ana);
        $this->enviar($this->ana, 'red');
        $this->assertSame(['cancelado' => 1], $this->enviarFila());

        $this->trocar($this->ana, 'blue');
        $this->trocar($this->ana, 'green', 'A outra estava escura.');
        $this->assertSame(['enviado' => 1, 'cancelado' => 1], $this->enviarFila());
        $this->assertSame(['ana'], $this->para());
    }

    /** Ana has no address on file, or this server does not have the text of the e-mail. The photo is changed all the same, and nobody is written to. */
    public function testWithoutAnEmailTheChangeIsMade(): void
    {
        $bia = $this->pronta('Bia Teste');
        $this->banco->executar('DELETE FROM pessoa_email WHERE pessoa_id = ?', [$this->ana]);
        $this->trocar($this->ana);
        $this->banco->executar("DELETE FROM voluntario_email_modelo WHERE codigo = 'cadastro_novidade'");
        $this->trocar($bia);
        $this->assertSame(['blue', 'blue', 0], [$this->cor($this->ana), $this->cor($bia), $this->avisos()]);
        $this->assertSame([self::MOTIVO, self::MOTIVO], [$this->lido($this->ana)['trocada'], $this->lido($bia)['trocada']]);
    }
}
