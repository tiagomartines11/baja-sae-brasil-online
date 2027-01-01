<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Closure;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR changes where somebody works, and writes two different things
 * (BAJAAPP-119):
 *
 *     the REASON    "Faltou alguém"          for HR. The person never reads it
 *     the MESSAGE   "Leve sapato fechado"    for the person: on their page and
 *                                            in the e-mail
 *
 * The message goes with one version of the person's activities, and stays with
 * it. WHY IT MATTERS: a reason may be about somebody's health, or about
 * another person. If the two were ever mixed, it could not be taken back.
 */
#[Group('voluntarios')]
final class MensagemAlocacaoTest extends AlocacaoDbTestCase
{
    /** What each person got by e-mail, one after the other. @return array<string, string[]> first name => the texts */
    private function recebidos(): array
    {
        $this->carteiro->enviados = [];
        $this->enviarFila();
        $textos = [];
        foreach ($this->carteiro->enviados as $e) {
            $textos[ucfirst(strtok($e['para'], '@'))][] = $e['corpo'];
        }
        return $textos;
    }

    /** @return array<int, ?string> the message of each version, the newest first, as HR reads them */
    private function porVersao(int $candidatura): array
    {
        return array_column($this->s->enviosAlocacao->versoes($candidatura, $this->rh), 'mensagem', 'numero');
    }

    /**
     * Ana and Bia swap places. Each gets a message of her own, on her page and
     * in her e-mail, and nothing of the other's. Later HR changes Ana again
     * and writes nothing: her page has the new version, and still shows the
     * earlier message, under its own date.
     */
    public function testEachPersonHasTheirOwn(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        [$projeto, $final] = [$this->linha('projeto', self::QUA), $this->linha('final', self::QUA)];
        $this->por($ana, $projeto);
        $this->por($bia, $final);
        $this->s->alocacoes->trocar($ana, $projeto, $bia, $final, new Mudanca($this->rh, avisar: true, mensagens: [$ana => "  Leve sapato fechado.\n\nE protetor solar. ", $bia => 'Procure o {link} Caio.']));

        $deAna = "Leve sapato fechado.\n\nE protetor solar.";
        $this->assertSame([$deAna, [], 'Procure o {link} Caio.'], [$this->minha($ana)['mensagem'], $this->minha($ana)['mensagens_anteriores'], $this->minha($bia)['mensagem']]);
        $emails = $this->recebidos();
        $this->assertSame([1, 1], [count($emails['Ana']), count($emails['Bia'])]);
        $this->assertStringContainsString("dia por dia.\n\n$deAna\n\nVeja", $emails['Ana'][0]);
        $this->assertStringContainsString('Procure o {link} Caio.', $emails['Bia'][0], 'what HR writes is never read as a field of the text');
        $this->assertStringNotContainsString('sapato', $emails['Bia'][0]);

        $enviada = $this->minha($ana)['enviada_em'];
        $this->clock->moveTo('2099-03-04 10:00:00');
        $this->s->alocacoes->tirar($ana, $final, Lugar::atividade($this->local('seguranca'), self::QUA), new Mudanca($this->rh, 'Teste', avisar: true));
        $this->assertSame([2, null, [['enviada_em' => $enviada, 'mensagem' => $deAna]]], [$this->minha($ana)['numero'], $this->minha($ana)['mensagem'], $this->minha($ana)['mensagens_anteriores']]);
        $this->assertSame([2 => null, 1 => $deAna], $this->porVersao($ana));
        [$texto] = $this->recebidos()['Ana'];
        $this->assertStringContainsString("dia por dia.\n\nVeja", $texto, 'without a message there is no hole in the e-mail');
        $this->assertStringNotContainsString('{mensagem}', $texto);
    }

    /** "Avisos": one message for the whole list. Caio already read exactly what he has, so he is sent nothing, and no message. */
    public function testTheSameForEverybodySent(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio] = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        $linha = $this->linha('projeto', self::QUA, 3);
        array_map(fn(int $c) => $this->por($c, $linha), [$ana, $bia, $caio]);
        $this->mandar($caio);
        $this->esvaziarFila();
        $todos = array_column($this->s->enviosAlocacao->previa($this->rodada, null, $this->rh)->itens, 'impressao', 'candidatura_id');

        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->enviosAlocacao->enviar($this->rodada, $todos, $this->rh, str_repeat('é', 501)));
        $this->assertNull($this->minha($ana), 'nothing was sent');
        $this->assertSame(2, $this->s->enviosAlocacao->enviar($this->rodada, $todos, $this->rh, 'O portão abre às 7h.'));
        $this->assertSame(['O portão abre às 7h.', 'O portão abre às 7h.', null], array_map(fn(int $c) => $this->minha($c)['mensagem'], [$ana, $bia, $caio]));
        $emails = $this->recebidos();
        $this->assertEqualsCanonicalizing(['Ana', 'Bia'], array_keys($emails));
        $this->assertStringContainsString('O portão abre às 7h.', $emails['Ana'][0]);

        // Only spaces is no message.
        $this->por($ana, $this->linha('projeto', self::QUI));
        $agora = array_column($this->s->enviosAlocacao->previa($this->rodada, null, $this->rh)->itens, 'impressao', 'candidatura_id');
        $this->s->enviosAlocacao->enviar($this->rodada, [$ana => $agora[$ana]], $this->rh, "  \n ");
        $this->assertSame([2, null], [$this->minha($ana)['numero'], $this->minha($ana)['mensagem']]);
    }

    /**
     * HR tells Ana twice within a few minutes, before the first e-mail left.
     * Usually only the newest goes, as it says "look at your page". But the
     * first one had a message, and somebody has to read it.
     */
    public function testTwoSendingsInAFewMinutes(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->s->alocacoes->colocar($ana, Lugar::linha($this->linha('projeto', self::QUA)), new Mudanca($this->rh, avisar: true, mensagens: [$ana => 'Leve sapato fechado.']));
        $this->s->alocacoes->colocar($ana, Lugar::linha($this->linha('projeto', self::QUI)), new Mudanca($this->rh, avisar: true));
        $emails = $this->recebidos()['Ana'];
        $this->assertCount(2, $emails);
        $this->assertStringContainsString('Leve sapato fechado.', $emails[0]);
        $this->assertStringNotContainsString('sapato', $emails[1]);
    }

    /**
     * A message for somebody who is sent nothing would be lost, and HR would
     * think that the person read it. So it is refused, and nothing is saved.
     * The page knows before: "a_avisar" says for whom HR may write.
     */
    public function testAMessageThatNobodyWouldRead(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        [$projeto, $seguranca] = [$this->linha('projeto', self::QUA), $this->linha('seguranca', self::QUA)];
        $oi = [$ana => 'Oi'];
        $colocar = fn(Mudanca $como): array => $this->s->alocacoes->colocar($ana, Lugar::linha($seguranca), $como);

        $this->assertTrue($colocar(new Mudanca($this->rh, ensaio: true, mensagens: $oi))['pessoas'][0]['a_avisar']);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $colocar(new Mudanca($this->rh, mensagens: $oi)), 'saved without telling');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $colocar(new Mudanca($this->rh, avisar: true, semAvisar: [$ana], mensagens: $oi)), 'without telling her');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $colocar(new Mudanca($this->rh, avisar: true, mensagens: [$bia => 'Oi'])), 'this change does not touch Bia');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $colocar(new Mudanca($this->rh, ensaio: true, avisar: true, mensagens: [$ana => str_repeat('a', 501)])), 'too long, and said before saving');
        $this->assertSame([[], null], [$this->lugares($ana), $this->minha($ana)]);
        $colocar(new Mudanca($this->rh, mensagens: [$ana => '  '])); // An empty field is no message.

        // To another place in Segurança, at the same hours: what she reads is the same, so there is nothing to tell her.
        $this->mandar($ana);
        $outra = $this->linha('seguranca', self::QUA);
        $mover = fn(Mudanca $como): array => $this->s->alocacoes->mover($ana, $seguranca, Lugar::linha($outra), $como);
        $this->assertFalse($mover(new Mudanca($this->rh, 'Teste', ensaio: true))['pessoas'][0]['a_avisar']);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $mover(new Mudanca($this->rh, 'Teste', avisar: true, mensagens: $oi)));

        // Who is kept away from what they would read cannot be told either: HR reads why.
        $this->por($bia, $projeto);
        $this->s->relacoes->restringir($this->relacao($bia), 'Teste', $this->rh, [], [$this->catalogo('projeto')]);
        $feito = $this->s->alocacoes->colocar($bia, Lugar::linha($this->linha('final', self::QUI)), new Mudanca($this->rh, avisar: true, mensagens: [$bia => 'Oi']));
        $this->assertSame([false, false, true], [$feito['salvou'], $feito['pessoas'][0]['a_avisar'], $feito['pessoas'][0]['nao_avisa'] !== null]);
    }

    /**
     * THE REASON NEVER REACHES THE PERSON. HR makes every kind of change, each
     * with a reason that is easy to recognise, and tells everybody it touches.
     * Then we look for that reason in everything the person can read: the page
     * of their activities, their sign-ups, their list of things to do, the
     * e-mails, and the copy of their data.
     */
    public function testTheReasonNeverReachesThePerson(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio] = $gente = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        [$projeto, $final, $quinta] = [$this->linha('projeto', self::QUA), $this->linha('final', self::QUA), $this->linha('final', self::QUI)];
        $this->s->lugaresPadrao->definir($this->rodada, self::QUA, $this->local('seguranca'), null, $this->rh);
        $onde = fn(int $c): int => (int) $this->banco->valor('SELECT demanda_id FROM voluntario_alocacao a JOIN voluntario_demanda USING (demanda_id) WHERE candidatura_id = ? AND dia = ? AND encerrada_em IS NULL', [$c, self::QUA]);
        $n = 0;
        $como = function (int ...$quem) use (&$n): Mudanca {
            $n++;
            return new Mudanca($this->rh, "MOTIVO-INTERNO $n", mesmoAssim: true, avisar: true, mensagens: array_fill_keys($quem, "Recado $n"));
        };
        $a = $this->s->alocacoes;
        /** @var array<string, Closure> $mudancas */
        $mudancas = [
            'colocar' => fn() => $a->colocar($ana, Lugar::linha($projeto), $como($ana)),
            'colocar, extra' => fn() => $a->colocar($bia, Lugar::atividade($this->local('projeto'), self::QUA), $como($bia)),
            'mover' => fn() => $a->mover($bia, $onde($bia), Lugar::linha($final), $como($bia)),
            'trocar' => fn() => $a->trocar($ana, $onde($ana), $bia, $onde($bia), $como($ana, $bia)),
            'substituir' => fn() => $a->substituir($ana, $onde($ana), $caio, Lugar::nenhum(), $como($ana, $caio)),
            'colocarQuemSobrou' => fn() => $a->colocarQuemSobrou($this->rodada, self::QUA, [$ana], $como($ana)),
            'colocar, another day' => fn() => $a->colocar($bia, Lugar::linha($quinta), $como($bia)),
            'tirar' => fn() => $a->tirar($bia, $onde($bia), Lugar::padrao(self::QUA), $como($bia)),
        ];
        foreach ($mudancas as $nome => $mudar) {
            $this->assertNotContains(false, array_column($mudar()['pessoas'], 'avisada'), $nome);
        }
        $this->s->enviosAlocacao->registrar($caio, 'confirmada', [], 'MOTIVO-INTERNO por telefone', $this->rh);

        $admin = $this->usuarioCom('copia', 'platform_admin', ScopeNode::platform());
        $emails = $this->recebidos();
        foreach ($gente as $nome => $c) {
            $pessoa = $this->pessoaDe($c);
            $tudo = [
                'activities' => $this->minha($c), 'sign-ups' => $this->s->inscricoes->minhas($pessoa), 'this sign-up' => $this->s->inscricoes->ler($this->campanha, $pessoa),
                'things to do' => $this->s->itens->da($c), 'e-mails' => $emails[$nome], 'copy of their data' => $this->s->exportacao->montar($pessoa, $admin, 'LGPD-1'),
            ];
            foreach ($tudo as $parte => $valor) {
                $this->assertStringNotContainsString('MOTIVO-INTERNO', json_encode($valor, JSON_THROW_ON_ERROR), "$nome: $parte");
            }
            // The search works: what is for them is there.
            $this->assertStringContainsString('Recado', json_encode([$tudo['activities'], $tudo['e-mails']], JSON_THROW_ON_ERROR), $nome);
            $this->assertStringContainsString('Recado', json_encode($tudo['copy of their data'], JSON_THROW_ON_ERROR), $nome);
            // And HR has the reason.
            $this->assertStringContainsString('MOTIVO-INTERNO', json_encode($a->mudancas($c, $this->rh), JSON_THROW_ON_ERROR), $nome);
        }
    }

    /** The text of the e-mail is HR's, so it could forget the message. It is refused when it is saved, and not noticed when nobody got it. */
    public function testTheTextOfTheEmailMustHaveIt(): void
    {
        $salvar = fn(string $assunto, string $corpo) => $this->s->modelos->salvar('ZZEXEMPLO', 'alocacao', $assunto, $corpo, null);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $salvar('Suas atividades', 'Veja: {link}'));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $salvar('{mensagem}', "Veja: {link}\n{mensagem}"));
        $salvar('Suas atividades', "Veja: {link}\n{mensagem}");
        $this->assertStringContainsString('sapato fechado', $this->s->modelos->previa('ZZEXEMPLO', 'alocacao')['corpo']);
    }

    /** Some time after the event SAE has the words deleted, theirs and HR's. That she was told, and what, stays. */
    public function testItIsDeletedLater(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->s->alocacoes->colocar($ana, Lugar::linha($this->linha('projeto', self::QUA)), new Mudanca($this->rh, avisar: true, mensagens: [$ana => 'Melhoras!']));
        $this->s->retencao->definir('logistica', 30, null);
        $this->clock->moveTo('2099-04-20 10:00:00');
        $this->s->retencao->aplicar(true);
        $this->assertSame([1 => 'Melhoras!'], $this->porVersao($ana));
        $this->clock->moveTo('2099-04-21 10:00:00');
        $this->s->retencao->aplicar(true);
        $this->assertSame([1 => null], $this->porVersao($ana));
        $this->assertSame(['Projeto'], $this->s->enviosAlocacao->versoes($ana, $this->rh)[0]['dias'][0]['atividades']);
    }
}
