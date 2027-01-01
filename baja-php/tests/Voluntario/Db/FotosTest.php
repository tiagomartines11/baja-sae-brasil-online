<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Arquivo\Armazens;
use Baja\Arquivo\Vagas;
use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Support\WritableTestDatabase;
use Baja\Tests\Unit\Arquivo\FotoTeste;
use Baja\Voluntario\AvisoFoto;
use Baja\Voluntario\Cli\Comando;
use Baja\Voluntario\Cli\RetencaoComando;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Fotos;
use PHPUnit\Framework\Attributes\Group;

/**
 * The photo of a volunteer (BAJAAPP-141).
 *
 * WHY IT MATTERS
 *
 * A photo is the easiest thing here to recognise somebody by. So who sees it
 * is decided every time somebody asks, and when it is deleted it must really
 * be gone: from the database, and from the folder.
 *
 * HOW THESE TESTS LOOK AT PHOTOS. Each person sends a square of one colour,
 * and the colour says whose photo came back. In foto(), null means "refused".
 *
 * THE EVENT goes from 18 to 21 March 2099.
 *
 * FotoTrocadaTest has what happens when HR changes a photo.
 */
#[Group('voluntarios')]
final class FotosTest extends InscricaoDbTestCase
{
    private const CORES = ['red' => [255, 0, 0], 'green' => [0, 255, 0], 'blue' => [0, 0, 255]];

    private User $rh;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pedirFoto('obrigatoria');
        $this->rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
    }

    /** The setting of the program: "obrigatoria", "opcional", or null for not asking. */
    private function pedirFoto(?string $foto): void
    {
        $this->carregar(['programa' => 'ZZEXEMPLO', 'cadastro' => ['privacidade' => 'privacidade'] + ($foto === null ? [] : ['foto' => $foto])]);
    }

    /** @return string the code of the new photo */
    private function enviar(int $pessoaId, string $cor): string
    {
        return $this->s->fotos->salvar($pessoaId, FotoTeste::lisa(300, 300, 'png', self::CORES[$cor]))['codigo'];
    }

    /** Somebody who sent a photo and signed up. */
    private function comFoto(string $nome, string $cor): int
    {
        $pessoaId = $this->novata($nome);
        $this->enviar($pessoaId, $cor);
        $this->inscrever($pessoaId);
        return $pessoaId;
    }

    /** What somebody sees when they ask for this photo: its colour, or null when refused. */
    private function foto(string $codigo, ?int $quemPede, ?User $login = null, string $tamanho = 'pequena'): ?string
    {
        try {
            return FotoTeste::cor($this->s->fotos->abrir($codigo, $tamanho, $quemPede, $login)['conteudo'], 100, 100);
        } catch (Recusado $e) {
            $this->assertSame([Recusado::NAO_EXISTE, 'Esta foto não existe, ou você não pode ver.'], [$e->motivo, $e->getMessage()]);
            return null;
        }
    }

    /** How many files there are in the folder. A photo is two. */
    private function arquivos(): int
    {
        return count(glob("$this->pastaDeFotos/fotos/*/*"));
    }

    private function mudar(int $pessoaId, EstadoCandidatura ...$estados): void
    {
        foreach ($estados as $estado) {
            $this->s->candidaturas->mudar($this->candidatura($pessoaId), $estado, 'rh', 'teste', $this->rh->getUserId());
        }
    }

    private function selecionar(int ...$pessoas): void
    {
        foreach ($pessoas as $pessoaId) {
            $this->mudar($pessoaId, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::SELECIONADO);
        }
    }

    /** @return string[] what is missing in the profile to become a volunteer, about the photo */
    private function falta(int $pessoaId): array
    {
        return array_column(array_filter($this->s->voluntariado->situacao($pessoaId, 'ZZEXEMPLO')['faltas'], static fn(array $f) => $f['cartao'] === 'foto'), 'mensagem');
    }

    /** The card of the profile, or null when this person does not see one. */
    private function cartao(int $pessoaId): ?array
    {
        return array_column($this->s->voluntariado->situacao($pessoaId, 'ZZEXEMPLO')['cartoes'], null, 'codigo')['foto'] ?? null;
    }

    /** The program requires a photo: without it the registration does not go, and the message is with the others. With it, it goes. */
    public function testRequiredToSendTheRegistration(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->assertSame(['Envie uma foto sua.'], $this->falta($ana));
        $this->assertSame([true, true, null], [$this->cartao($ana)['campos']['foto']['obrigatorio'], $this->cartao($ana)['vazio'], $this->cartao($ana)['dados']['codigo']]);
        $this->assertSame(['foto.foto'], array_keys($this->errosDe(fn() => $this->completar($ana))));
        $this->assertNull($this->cadastroDe($ana));

        $codigo = $this->enviar($ana, 'red');
        $this->assertSame([[], false, $codigo], [$this->falta($ana), $this->cartao($ana)['vazio'], $this->cartao($ana)['dados']['codigo']]);
        $this->completar($ana);
        $this->assertSame('em_analise', $this->cadastroDe($ana)['estado']);
        $this->assertSame('foto', array_key_first($this->errosDe(fn() => $this->salvarCartao($ana, 'foto', ['codigo' => 'outro']))), 'The card itself saves nothing: a page cannot point it at the photo of somebody else.');
    }

    /** Optional: the card is there, and nothing is missing. Not asked for: there is no card. A word that means nothing is refused when the file is loaded. */
    public function testOptionalAndNotAsked(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->pedirFoto('opcional');
        $this->assertSame([[], false], [$this->falta($ana), $this->cartao($ana)['campos']['foto']['obrigatorio']]);
        $this->pedirFoto(null);
        $this->assertSame([[], null], [$this->falta($ana), $this->cartao($ana)]);
        $this->completar($ana);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->pedirFoto('sim'));
    }

    /** The program starts to require a photo after Ana was approved. She keeps that, and can still sign up. Her profile asks for one. */
    public function testANewRequirementTakesNothingAway(): void
    {
        $this->pedirFoto(null);
        $ana = $this->pronta('Ana Teste');
        $this->s->analiseCadastros->aprovar((int) $this->cadastroDe($ana)['cadastro_id'], (int) $this->banco->valor("SELECT cargo_id FROM cargo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'juiz'"), $this->rh, semCpf: true);
        $this->pedirFoto('obrigatoria');

        $this->assertSame([], $this->s->inscricoes->formulario($this->campanha, $ana)['faltas']);
        $this->inscrever($ana);
        $this->assertSame(['aprovado', ['Envie uma foto sua.']], [$this->cadastroDe($ana)['estado'], $this->falta($ana)]);
    }

    /**
     * Ana (red) and Bia (green) sign up to the same event. Who sees the photo
     * of Bia, as things happen:
     *
     *                                     Bia   HR    Ana   visitor
     *     waiting for the result          yes   yes   no    no
     *     both selected, not published    yes   yes   no    no
     *     published                       yes   yes   yes   no
     *     Bia gives up her place          yes   yes   no    no
     *     she is called again             yes   yes   yes   no
     *     the last day, 21 March          yes   yes   yes   no
     *     22 March                        yes   yes   no    no
     */
    public function testWhoSeesIt(): void
    {
        [$ana, $bia] = [$this->comFoto('Ana Teste', 'red'), $this->comFoto('Bia Teste', 'green')];
        $codigo = $this->s->fotos->ler($bia)['codigo'];
        $quem = fn(): array => [$this->foto($codigo, $bia), $this->foto($codigo, null, $this->rh), $this->foto($codigo, $ana), $this->foto($codigo, null)];
        $so = ['green', 'green', null, null];
        $tambemAna = ['green', 'green', 'green', null];

        $this->assertSame($so, $quem());
        $this->selecionar($ana, $bia);
        $this->assertSame($so, $quem(), 'If Ana saw it now, she would know that both were selected.');
        $this->publicar();
        $this->assertSame($tambemAna, $quem());
        $this->s->inscricoes->desistir($this->candidatura($bia), $bia);
        $this->assertSame($so, $quem());
        $this->s->candidaturas->voltar($this->candidatura($bia));
        $this->selecionar($bia);
        $this->mudar($bia, EstadoCandidatura::CONFIRMADO, EstadoCandidatura::PRESENTE);
        $this->clock->moveTo('2099-03-21 23:59:00');
        $this->assertSame($tambemAna, $quem(), 'Her attendance was already written down, and the event goes on.');
        $this->clock->moveTo('2099-03-22 00:00:00');
        $this->assertSame($so, $quem());
    }

    /**
     * Cadu waits on the list of the same event. Dora has a place in another
     * event on other days. A manager of another program has the same permission
     * as HR, over there. None of them sees the photo of Ana, and Ana does not
     * see theirs.
     */
    public function testWhoDoesNot(): void
    {
        [$ana, $cadu, $dora] = [$this->comFoto('Ana Teste', 'red'), $this->comFoto('Cadu Teste', 'blue'), $this->comFoto('Dora Teste', 'green')];
        $this->selecionar($ana);
        $this->mudar($cadu, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::LISTA_DE_ESPERA);
        $this->publicar();
        $outra = $this->outraCampanha('exemplo-outro', 'todos', inicio: '2099-04-10', fim: '2099-04-12');
        $rodada = $this->s->rodadas->idDaRodada('exemplo-outro', 'presencial');
        $this->con->exec("UPDATE voluntario_rodada SET evento_id = '96BR', resultado_publicado_em = '2099-01-10 10:00:00' WHERE rodada_id = $rodada");
        $this->con->exec("UPDATE voluntario_candidatura SET rodada_id = $rodada, estado = 'selecionado' WHERE candidatura_id = " . $this->candidatura($dora));
        $deFora = $this->usuarioCom('defora', 'volunteer_hr', ScopeNode::programa('AERO'));

        $codigo = fn(int $quem): string => $this->s->fotos->ler($quem)['codigo'];
        $this->assertSame([null, null, null, 'red'], [$this->foto($codigo($ana), $cadu), $this->foto($codigo($ana), $dora), $this->foto($codigo($ana), null, $deFora), $this->foto($codigo($ana), $ana)]);
        $this->assertSame([null, null], [$this->foto($codigo($cadu), $ana), $this->foto($codigo($dora), $ana)]);
        $this->assertSame([null, null], [$this->foto(str_repeat('0', 32), null, $this->rh), $this->foto($codigo($ana), $ana, null, 'original')], 'A photo and a size that do not exist are answered in the same way.');
        $this->assertGreaterThan(0, $outra);
    }

    /**
     * Opening a photo takes much memory, so at most two are open at the same
     * moment on the whole server. Two other people are sending theirs now: here
     * they are another connection to the database, which holds the two places.
     *
     *     both places taken   Ana waits, and then reads that she should try again
     *     one is free again   her photo goes in
     *     both taken, and one is free a moment later: it goes in by itself
     */
    public function testAtMostTwoAreOpenedAtOnce(): void
    {
        $ana = $this->novata('Ana Teste');
        $com = fn(Vagas $vagas): Fotos => new Fotos($this->banco, $this->clock, $this->s->pessoas, $this->s->acesso, new Armazens(), $this->s->registro, $vagas, new AvisoFoto($this->banco, $this->s->pessoas, $this->s->modelos, $this->s->fila));
        // The real one waits for 8 seconds. This one gives up at once.
        $comPressa = $com(new Vagas($this->banco, 'foto', 2, 0));
        $enviar = fn() => $comPressa->salvar($ana, FotoTeste::lisa(300, 300));
        $outros = WritableTestDatabase::separatePdo();
        $livre = static fn(int $vaga): int => (int) $outros->query("SELECT IS_FREE_LOCK('baja_foto_$vaga')")->fetchColumn();

        $outros->query("SELECT GET_LOCK('baja_foto_1', 0), GET_LOCK('baja_foto_2', 0)")->fetchAll();
        $this->assertStringContainsString('envie de novo', $this->errosDe($enviar)['foto']);
        $this->assertSame(0, $this->arquivos());

        $outros->query("SELECT RELEASE_LOCK('baja_foto_2')")->fetchAll();
        $this->assertNotNull($enviar()['codigo']);
        $this->assertSame(1, $livre(2), 'Her place is free again for the next one.');

        // Also when the file is refused.
        $this->errosDe(fn() => $comPressa->salvar($ana, 'isto não é uma foto'));
        $this->assertSame([0, 1], [$livre(1), $livre(2)]);

        // While Ana waits, one of the two finishes. Here that happens in the moment she would sleep.
        $outros->query("SELECT GET_LOCK('baja_foto_2', 0)")->fetchAll();
        $esperas = 0;
        $comCalma = $com(new Vagas($this->banco, 'foto', 2, 8, function () use ($outros, &$esperas): void {
            if (++$esperas === 3) {
                $outros->query("SELECT RELEASE_LOCK('baja_foto_1')")->fetchAll();
            }
        }));
        $this->assertNotNull($comCalma->salvar($ana, FotoTeste::lisa(300, 300))['codigo']);
        $this->assertSame(3, $esperas);
    }

    /** Another photo is another code, and the one from before is gone, also from the folder. The same when the person deletes it, and then it is asked for again. */
    public function testChangingAndDeleting(): void
    {
        $ana = $this->comFoto('Ana Teste', 'red');
        $antes = $this->s->fotos->ler($ana)['codigo'];
        $depois = $this->enviar($ana, 'blue');
        $this->assertSame([null, 'blue', 2], [$this->foto($antes, $ana), $this->foto($depois, $ana), $this->arquivos()]);
        $this->assertSame('blue', $this->foto($depois, $ana, tamanho: 'grande'));

        $this->assertSame(['foto'], array_keys($this->errosDe(fn() => $this->s->fotos->salvar($ana, 'isto não é uma foto'))));
        $this->assertSame('blue', $this->foto($depois, $ana), 'A photo that was refused does not take the place of the one she has.');
        $this->recusa(Recusado::BANCO, fn() => $this->enviar(999999999, 'green'));
        $this->assertSame(2, $this->arquivos(), 'The files are written before the row. The row was refused, so they are deleted again.');

        $this->s->fotos->apagar($ana);
        $this->assertSame([null, 0, ['Envie uma foto sua.'], null], [$this->foto($depois, $ana), $this->arquivos(), $this->falta($ana), $this->cartao($ana)['dados']['removida']]);
        $this->assertSame('em_analise', $this->cadastroDe($ana)['estado']);
    }

    /**
     * HR removes a photo that is not of the person. She reads why, and is
     * asked for another. She keeps her place. Once she sends another, the
     * reason is not shown any more, and stays on record.
     */
    public function testHrRemovesOne(): void
    {
        $ana = $this->comFoto('Ana Teste', 'red');
        $this->selecionar($ana);
        $this->publicar();
        $gestor = $this->usuarioCom('gestor', 'volunteer_sensitive_reader', ScopeNode::programa('ZZEXEMPLO'));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->fotos->remover($ana, 'Não gostei', $gestor));
        $this->assertSame(['motivo'], array_keys($this->errosDe(fn() => $this->s->fotos->remover($ana, '  ', $this->rh))));
        $this->assertSame(2, $this->arquivos());

        $this->s->fotos->remover($ana, 'Precisa ser uma foto sua, e não do carro.', $this->rh);
        $this->assertSame(['em' => '2099-01-10 10:00:00', 'motivo' => 'Precisa ser uma foto sua, e não do carro.'], $this->cartao($ana)['dados']['removida']);
        $this->assertSame([0, ['O RH retirou a sua foto. Leia o motivo e envie outra.']], [$this->arquivos(), $this->falta($ana)]);
        $this->assertSame(['selecionado', 'em_analise'], [$this->estado($this->candidatura($ana)), $this->cadastroDe($ana)['estado']]);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->fotos->remover($ana, 'De novo', $this->rh));

        $this->enviar($ana, 'green');
        $this->assertNull($this->cartao($ana)['dados']['removida']);
        $this->s->fotos->apagar($ana);
        $this->assertNull($this->cartao($ana)['dados']['removida'], 'This time it was her.');
        $this->assertSame([1, $this->rh->getUserId()], [$this->quantas('pessoa_foto_remocao', "pessoa_id = $ana"), (int) $this->banco->valor('SELECT autor_id FROM pessoa_foto_remocao WHERE pessoa_id = ?', [$ana])]);
    }

    /** Ana has two records, which HR joined, with a photo on each. The newest one counts, in the lists too, and deleting takes both. */
    public function testTwoRecordsOfOnePerson(): void
    {
        [$ana, $outra, $bia] = [$this->novata('Ana Teste'), $this->novata('Ana T.'), $this->novata('Bia Teste')];
        $this->enviar($ana, 'red');
        $this->clock->moveTo('2099-01-11 10:00:00');
        $nova = $this->enviar($outra, 'blue');
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$ana, $outra]);
        $this->novaRequisicao();

        $this->assertSame([$nova, 'blue', [$ana => $nova]], [$this->s->fotos->ler($ana)['codigo'], $this->foto($nova, $ana), $this->s->fotos->codigos([$ana, $bia])]);
        $this->s->fotos->apagar($ana);
        $this->assertSame([0, 0], [$this->arquivos(), $this->quantas('pessoa_foto')]);
    }

    /**
     * SAE says 100 days. Ana signed up in January, for an event that ends on
     * 21 March: hers goes 100 days after that, on 30 June. Bia sent a photo on
     * 10 January and never did anything else: hers goes on 21 April. Cadu too, but
     * asked to be a volunteer on 20 April: his goes on 30 July. Trying it out
     * deletes nothing, and without a number of days nothing ever goes.
     */
    public function testRetention(): void
    {
        [$ana, $bia] = [$this->comFoto('Ana Teste', 'red'), $this->novata('Bia Teste')];
        $this->enviar($bia, 'green');
        $cadu = $this->novata('Cadu Teste');
        $this->enviar($cadu, 'blue');
        $aplicar = function (string $dia, bool $gravar = true): array {
            $this->clock->moveTo("$dia 03:00:00");
            return [$this->s->retencao->aplicar($gravar)['fotos']['linhas'], $this->arquivos()];
        };
        $this->assertSame([0, 6], $aplicar('2110-01-01'));
        $this->s->retencao->definir('fotos', 100, null);
        $this->assertSame([0, 6], $aplicar('2099-04-20'));
        $this->completar($cadu);
        $this->assertSame([1, 6], $aplicar('2099-04-21', gravar: false));
        $this->assertSame([1, 4], $aplicar('2099-04-21'));
        $this->assertSame([null, true], [$this->s->fotos->ler($bia)['codigo'], $this->s->fotos->ler($ana)['codigo'] !== null]);
        $this->assertSame([0, 4], $aplicar('2099-06-29'));
        $this->assertSame([1, 2], $aplicar('2099-06-30'));
        $this->assertSame([0, 2], $aplicar('2099-07-29'));
        $this->assertSame([1, 0], $aplicar('2099-07-30'));
    }

    /** @return array{0: int, 1: string} what the daily command answers, and what it prints */
    /**
     * SAE says 1000 days for whoever does nothing. Ana sent a photo and never
     * did anything else, so her whole record goes, and the photo with it.
     * TRYING IT OUT counts her, and her files are still there: the database
     * can take back what it did, a deleted file cannot come back.
     */
    public function testAnInactivePersonsPhoto(): void
    {
        $this->enviar($this->novata('Ana Teste'), 'red');
        $this->s->retencao->definir('pessoa', 1000, null);
        $this->clock->moveTo('2110-01-01 03:00:00');
        $this->assertSame([1, 2], [$this->s->retencao->aplicar(false)['pessoa']['linhas'], $this->arquivos()]);
        $this->assertSame([1, 0], [$this->s->retencao->aplicar(true)['pessoa']['linhas'], $this->arquivos()]);
    }

    private function comando(string ...$opcoes): array
    {
        $saida = '';
        $codigo = (new RetencaoComando($this->s, static function (string $t) use (&$saida): void {
            $saida .= $t;
        }))->rodar($opcoes);
        return [$codigo, $saida];
    }

    /** Files that no row points to, as if they had been there for some days. */
    private function semDono(int $quantas, string $quando = '-2 days'): void
    {
        for ($i = 0; $i < $quantas; $i++) {
            $codigo = bin2hex(random_bytes(16));
            @mkdir("$this->pastaDeFotos/fotos/" . substr($codigo, 0, 2), 0700, true);
            foreach (['grande', 'pequena'] as $tamanho) {
                touch("$this->pastaDeFotos/fotos/" . substr($codigo, 0, 2) . "/$codigo-$tamanho.jpg", strtotime($quando));
            }
        }
    }

    /**
     * After a restore, the photos of people who were erased are back in the
     * folder, with nobody's name on them. The daily command deletes them. A
     * file from a moment ago may be of a photo that is being sent right now,
     * so it waits for the next day.
     */
    public function testTheDailyCommandDeletesWhatIsNobodys(): void
    {
        $ana = $this->comFoto('Ana Teste', 'red');
        $this->semDono(3);
        $this->semDono(1, 'now');
        $this->assertSame([Comando::OK, 10], [$this->comando()[0], $this->arquivos()], 'Only trying it out.');
        [$codigo, $saida] = $this->comando('--gravar');
        $this->assertSame([Comando::OK, 4], [$codigo, $this->arquivos()]);
        $this->assertMatchesRegularExpression('/fotos_sem_dono +3 fotos/', $saida);
        $this->assertSame('red', $this->foto($this->s->fotos->ler($ana)['codigo'], $ana));
    }

    /**
     * Somebody restored an old database: suddenly 30 photos are nobody's.
     * Deleting them would lose the photos of 30 people, so the command stops,
     * and says so. It goes on only when a person has looked and says so.
     */
    public function testItStopsWhenThereAreTooMany(): void
    {
        $this->semDono(21);
        [$codigo, $saida] = $this->comando('--gravar');
        $this->assertSame([Comando::FALHOU, 42], [$codigo, $this->arquivos()]);
        $this->assertStringContainsString('são muitas, e nenhuma foi apagada', $saida);
        $this->assertSame([Comando::OK, 0], [$this->comando('--gravar', '--conferi-as-fotos')[0], $this->arquivos()]);
    }

    /**
     * The other way round: Ana is on record with a photo, and the file is
     * lost. The command says so every day, and forgets the photo only when
     * told to. Then she is asked for another. The copy of her data is never
     * made without it: she would think it was complete.
     */
    public function testALostFile(): void
    {
        $ana = $this->comFoto('Ana Teste', 'red');
        $codigo = $this->s->fotos->ler($ana)['codigo'];
        unlink("$this->pastaDeFotos/fotos/" . substr($codigo, 0, 2) . "/$codigo-grande.jpg");
        $this->assertNull($this->foto($codigo, $ana, tamanho: 'grande'));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->fotos->conteudo($ana));

        [$resultado, $saida] = $this->comando('--gravar');
        $this->assertSame([Comando::FALHOU, $codigo], [$resultado, $this->s->fotos->ler($ana)['codigo']]);
        $this->assertStringContainsString('1 foto(s) sem o arquivo', $saida);
        $this->assertSame(Comando::OK, $this->comando('--gravar', '--conferi-as-fotos')[0]);
        $this->assertSame([null, ['Envie uma foto sua.'], null], [$this->s->fotos->ler($ana)['codigo'], $this->falta($ana), $this->s->fotos->conteudo($ana)]);
    }

    /** The volume is missing. Sending a photo fails, and leaves no row that says there is one. The daily command says what is wrong. */
    public function testWithoutTheFolder(): void
    {
        $ana = $this->novata('Ana Teste');
        rename($this->pastaDeFotos, "$this->pastaDeFotos-fora");
        $antes = ini_set('error_log', '/dev/null'); // It also tells the server's log, which would show up among the tests.
        try {
            $this->enviar($ana, 'red');
            $this->fail('There is nowhere to keep it.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('is the volume missing?', $e->getMessage());
        } finally {
            ini_set('error_log', (string) $antes);
            [$codigo, $saida] = $this->comando('--gravar');
            rename("$this->pastaDeFotos-fora", $this->pastaDeFotos);
        }
        $this->assertSame([0, Comando::FALHOU], [$this->quantas('pessoa_foto'), $codigo]);
        $this->assertStringContainsString('não deu para conferir', $saida);
    }
}
