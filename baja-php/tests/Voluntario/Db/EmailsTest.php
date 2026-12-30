<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Tests\Support\WritableTestDatabase;
use Baja\Util\Entrega;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * The e-mail queue, the invitations and the reminders (BAJAAPP-119).
 *
 * WHY IT MATTERS. These go to hundreds of real people. The two worst
 * mistakes are the same message twice, and a message to somebody who should
 * not get one.
 *
 * enviarFila() does what the service does, without the waits (ExpedidorTest
 * has those). $this->carteiro keeps
 * the e-mails, and can be told to refuse some.
 */
#[Group('voluntarios')]
final class EmailsTest extends InscricaoDbTestCase
{
    /** People who worked in the program before, with an address, as the import leaves them. */
    private function antigas(string ...$nomes): array
    {
        $projeto = (int) $this->banco->valor("SELECT atividade_catalogo_id FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'projeto'");
        $ids = [];
        foreach ($nomes as $nome) {
            $ids[$nome] = $this->pessoa("$nome Teste");
            $this->s->pessoas->adicionarEmail($ids[$nome], mb_strtolower($nome) . '@exemplo.invalid');
            $this->s->historico->registrar($ids[$nome], ['atividade_catalogo_id' => $projeto, 'certeza' => 'alocado', 'evento_texto' => 'Evento de 2098', 'ano' => 2098], null);
        }
        return $ids;
    }

    private function filas(): array
    {
        return $this->banco->coluna('SELECT CONCAT(estado, COALESCE(CONCAT(" ", erro), "")) FROM voluntario_email ORDER BY email_fila_id');
    }

    // --- Never twice ---

    /** Three invitations, of which two go now. Later, the third. Running again sends nothing, and inviting again invites nobody. */
    public function testEachOneOnce(): void
    {
        $this->antigas('Ana', 'Bia', 'Caio');
        $this->s->convites->convidar($this->campanha, true);
        $this->assertSame(['enviado' => 2], $this->enviarFila(2));
        $this->assertSame(['enviado' => 1], $this->enviarFila());
        $this->assertSame([], $this->enviarFila());
        $this->assertSame(0, $this->s->convites->convidar($this->campanha, true)['convidar']);
        $this->assertSame([], $this->enviarFila());
        $this->assertSame(['ana', 'bia', 'caio'], $this->para());
    }

    /**
     * The server loses power just after the relay took Bia's message. In the
     * database it is still "sending". The next run cannot know whether she
     * got it: it says so ("incerto"), does not send it again, and goes on
     * with Caio.
     */
    public function testAfterACrash(): void
    {
        $this->antigas('Ana', 'Bia', 'Caio');
        $this->s->convites->convidar($this->campanha, true);
        $this->carteiro->durante = function (): void {
            if (count($this->carteiro->enviados) === 2) {
                throw new \RuntimeException('no more power');
            }
        };
        try {
            $this->enviarFila();
            $this->fail('It should have stopped.');
        } catch (\RuntimeException) {
        }
        $this->assertSame(['enviado', 'enviando', 'pendente'], $this->filas());
        $this->carteiro->durante = null;
        $this->assertSame(['enviado' => 1, 'incerto' => 1], $this->enviarFila());
        $this->assertSame(['ana', 'bia', 'caio'], $this->para());
        $this->assertSame(['enviado', 'incerto interrompido', 'enviado'], $this->filas());
    }

    /** Somebody runs the command by hand while the service is sending: it does nothing. */
    public function testTwoRunsAtOnce(): void
    {
        $this->antigas('Ana');
        $this->s->convites->convidar($this->campanha, true);
        $outra = WritableTestDatabase::separatePdo();
        $this->carteiro->durante = function () use ($outra): void {
            $this->assertSame(0, (int) $outra->query("SELECT GET_LOCK('baja_voluntario_email', 0)")->fetchColumn(), 'somebody else could have started');
        };
        $this->assertSame(['enviado' => 1], $this->enviarFila());

        $outra->query("SELECT GET_LOCK('baja_voluntario_email', 0)")->fetchColumn();
        $this->assertNull($this->s->despacho->enviar($this->carteiro, 10, 60, static fn() => null));
        $outra->query("SELECT RELEASE_LOCK('baja_voluntario_email')")->fetchColumn();
    }

    /** What the relay answers, and what becomes of the message. */
    public function testRefusals(): void
    {
        $this->antigas('Ana', 'Bia', 'Caio');
        $this->s->convites->convidar($this->campanha, true);
        $this->carteiro->respostas = [Entrega::ENDERECO_RECUSADO, Entrega::INCERTA, Entrega::RECUSADA];
        $this->enviarFila();
        $this->assertSame(['falhou endereco_recusado', 'incerto sem_resposta', 'pendente recusado'], $this->filas());

        // Caio's waits 5 minutes, then 30, 2 hours, 12 hours, and 12 again; the sixth refusal is the last, 27 hours after the first.
        $this->assertSame([], $this->enviarFila());
        foreach (['10:04:59' => [], '10:05:00' => ['pendente' => 1], '10:34:59' => [], '10:35:00' => ['pendente' => 1], '12:35:00' => ['pendente' => 1]] as $hora => $resultado) {
            $this->carteiro->respostas = [Entrega::RECUSADA];
            $this->clock->moveTo("2099-01-10 $hora");
            $this->assertSame($resultado, $this->enviarFila(), $hora);
        }
        $this->carteiro->respostas = [Entrega::RECUSADA];
        $this->clock->moveTo('2099-01-11 00:35:00');
        $this->assertSame(['pendente' => 1], $this->enviarFila());
        $this->carteiro->respostas = [Entrega::RECUSADA];
        $this->clock->moveTo('2099-01-11 12:35:00');
        $this->assertSame(['falhou' => 1], $this->enviarFila());
        $this->clock->moveTo('2099-01-15 00:00:00');
        $this->assertSame([], $this->enviarFila());
        // Nobody received those links, so they open nothing. The uncertain one still does.
        $this->assertSame(1, $this->quantas('pessoa_link', 'cancelado_em IS NULL'));
    }

    /** The relay is down: after three refusals in a row the run stops, instead of using up everybody's attempts. */
    public function testRelayDown(): void
    {
        $this->antigas('Ana', 'Bia', 'Caio', 'Duda', 'Eva');
        $this->s->convites->convidar($this->campanha, true);
        $this->carteiro->respostas = array_fill(0, 5, Entrega::RECUSADA);
        $this->assertSame(['pendente' => 3], $this->enviarFila());
        $this->assertSame([1, 1, 1, 0, 0], $this->banco->coluna('SELECT tentativas FROM voluntario_email ORDER BY email_fila_id'));
    }

    /** Twenty a minute: three seconds between two messages. Not after the last, nor for one that was never sent. */
    public function testThePace(): void
    {
        $this->antigas('Ana', 'Bia', 'Caio');
        $this->s->convites->convidar($this->campanha, true);
        $this->ambiente('VOLUNTARIO_EMAIL_PERMITIDOS', 'ana@exemplo.invalid,caio@exemplo.invalid');
        $esperas = [];
        $this->s->despacho->enviar($this->carteiro, 10, 20, static function (float $s) use (&$esperas): void {
            $esperas[] = $s;
        });
        $this->assertSame([3.0], array_map('floatval', $esperas));
        $this->assertSame(['ana', 'caio'], $this->para());
        $this->assertSame(['enviado', 'bloqueado nao_permitido', 'enviado'], $this->filas());
        $this->assertSame(2, $this->quantas('pessoa_link'), 'the blocked one made no link');
    }

    // --- Who is invited ---

    /** Six people the program knows; only Ana is invited. Bia has worked only in another program, so she does not count at all. */
    public function testWhoIsInvited(): void
    {
        $id = $this->antigas('Ana', 'Parou', 'Inscrita', 'Suspensa', 'Repetida');
        $semEmail = $this->antigas('Sem')['Sem'];
        $this->banco->executar('DELETE FROM pessoa_email WHERE pessoa_id = ?', [$semEmail]);
        $this->s->convites->pararDe($id['Parou']);
        $this->inscrever($id['Inscrita']);
        $this->s->ficha->mudarSituacao($id['Suspensa'], 'ZZEXEMPLO', 'suspenso', '2099-01-01', 'Motivo inventado', null);
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$id['Ana'], $id['Repetida']]);
        $bia = $this->pessoa('Bia Teste');
        $this->s->historico->registrar($bia, ['atividade_catalogo_id' => $this->atividade('aero', null, 'AERO'), 'certeza' => 'alocado', 'evento_texto' => 'Evento de 2098', 'ano' => 2098], null);
        $this->esvaziarFila();

        $esperado = ['convidar' => 1, 'ja_convidadas' => 0, 'ja_inscritas' => 1, 'pediram_para_parar' => 1, 'sem_email' => 1, 'suspensas' => 1, 'fora_do_publico' => 0, 'formacao_desconhecida' => 0];
        $this->assertSame($esperado, $this->s->convites->convidar($this->campanha, false));
        $this->assertSame([], $this->enviarFila(), 'only counting invites nobody');
        $this->assertSame($esperado, $this->s->convites->convidar($this->campanha, true));
        $this->enviarFila();
        $this->assertSame(['ana'], $this->para());
    }

    /**
     * This season's report rounds were done outside the system, and were
     * imported into the same campaign as the competition. Ana evaluated
     * reports, so she is already "in" the campaign, but never filled in the
     * form. She must be invited, or the best evaluators would be forgotten.
     */
    public function testWhoOnlyHasAnImportedReportRoundIsInvited(): void
    {
        $ana = $this->antigas('Ana')['Ana'];
        $relatorio = $this->s->rodadas->salvarRodada($this->campanha, 'relatorio-2099', ['nome' => 'Relatórios', 'conclusao' => 'entrega', 'inicio' => '2099-01-01', 'fim' => '2099-02-01'], null);
        $this->s->candidaturas->importar($ana, $relatorio, EstadoCandidatura::ENTREGUE, null);
        $this->assertSame(1, $this->s->convites->convidar($this->campanha, true)['convidar']);
        $this->enviarFila();
        $this->assertSame(['ana'], $this->para());
    }

    /** Importing brings hundreds of people. Not one e-mail comes out of it. */
    public function testImportingInvitesNobody(): void
    {
        $this->antigas('Ana', 'Bia');
        $this->s->candidaturas->importar($this->pessoa('Caio Teste'), $this->rodada, EstadoCandidatura::PRESENTE, null);
        $this->assertSame(0, $this->quantas('voluntario_email'));
    }

    /** Between queueing and sending, Ana signs up, Bia asks to stop, and Caio is erased. None of them gets it. When sign-up closes, nobody does. */
    public function testItStillHasToMakeSenseWhenItIsSent(): void
    {
        $id = $this->antigas('Ana', 'Bia', 'Caio', 'Duda');
        $this->s->convites->convidar($this->campanha, true);
        $this->inscrever($id['Ana']);
        $this->s->convites->pararDe($id['Bia']);
        $this->banco->executar('DELETE FROM pessoa WHERE pessoa_id = ?', [$id['Caio']]);
        // The first of the three is Ana's "we received your sign-up", which goes before any invitation.
        $this->assertSame(['enviado' => 1, 'cancelado' => 2], $this->enviarFila(3));
        $this->clock->moveTo('2099-01-21 00:00:00');
        $this->assertSame(['cancelado' => 1], $this->enviarFila());
        $this->assertSame(['cancelado ja_inscrita', 'cancelado pediu_para_parar', 'cancelado campanha_fechada', 'enviado'], $this->filas());
    }

    /**
     * The invitation has two links. The first signs Ana in to her record with
     * her forum account. The second stops invitations, and works even when it
     * is old. Reminders of a place she holds still go.
     */
    public function testTheTwoLinksOfAnInvitation(): void
    {
        $id = $this->antigas('Ana', 'Bia');
        $this->s->convites->convidar($this->campanha, true);
        $this->enviarFila(1);
        $corpo = $this->carteiro->enviados[0]['corpo'];
        $this->assertStringContainsString('abertas até 20/01/2099', $corpo);
        $this->assertStringNotContainsString('{', $corpo);
        $segredo = $this->carteiro->segredo();
        $this->assertSame($segredo, $this->carteiro->segredo('/voluntarios/parar'));
        $lido = $this->s->contas->lerLink($segredo, self::conta(32, 'outra'));
        $this->assertSame(['convite', 'exemplo-2099'], [$lido['finalidade'], $lido['campanha']['codigo']]);
        $this->assertSame($id['Ana'], $this->s->contas->usarLink($segredo, self::conta(31, 'ana'), 'ZZEXEMPLO'));

        $this->clock->moveTo('2099-06-01 10:00:00');
        $this->s->convites->parar($segredo);
        $this->assertNotNull($this->banco->valor('SELECT sem_convites_em FROM pessoa WHERE pessoa_id = ?', [$id['Ana']]));
        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->convites->parar('inventado'));

        $this->clock->moveTo(self::ABERTA);
        $candidatura = $this->inscrever($id['Ana']);
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::ELEGIVEL, 'selecao');
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::SELECIONADO, 'selecao');
        $this->publicar();
        $this->esvaziarFila();
        $this->clock->moveTo('2099-02-03 08:00:00');
        $this->s->lembretes->agendar();
        $this->enviarFila();
        $this->assertSame(['ana'], $this->para());

        $this->s->convites->voltarAConvidar($id['Ana']);
        $this->assertNull($this->banco->valor('SELECT sem_convites_em FROM pessoa WHERE pessoa_id = ?', [$id['Ana']]));
    }

    // --- Reminders ---

    /** @return array{pessoas: int, itens: int} what the daily command found on this day */
    private function dia(string $dia): array
    {
        $this->clock->moveTo("2099-$dia 08:00:00");
        return $this->s->lembretes->agendar();
    }

    /**
     * "confirmar" is due on 10 February, with "7,3,1": reminders on the 3rd,
     * the 7th and the 9th. Ana gets the first, confirms on the 5th, and is
     * left alone. Bia gets all three, once each, however often the command
     * runs. Caio was not selected.
     */
    public function testRemindersOnTheRightDays(): void
    {
        [$ana] = [$this->selecionada('Ana Teste'), $this->selecionada('Bia Teste'), $this->inscrever($this->novata('Caio Teste'))];
        $this->esvaziarFila();
        $recebeu = [];
        for ($d = 1; $d <= 12; $d++) {
            $this->dia(sprintf('02-%02d', $d));
            $this->dia(sprintf('02-%02d', $d));
            $this->enviarFila();
            foreach ($this->para() as $quem) {
                $recebeu[$quem][] = $d;
            }
            $this->carteiro->enviados = [];
            if ($d === 5) {
                $this->s->itens->confirmar($this->item('confirmar'), $ana);
            }
        }
        $this->assertSame(['ana' => [3], 'bia' => [3, 7, 9]], $recebeu);
    }

    /** One e-mail lists everything the person can still do, with the deadlines. What staff have to tick is not in it. */
    public function testOneReminderForEverything(): void
    {
        $this->selecionada('Ana Teste');
        $this->esvaziarFila();
        $this->assertSame(['pessoas' => 1, 'itens' => 2], $this->dia('02-13'), 'food and shirt, both seven days before the 20th');
        $this->enviarFila();
        $this->assertStringContainsString(
            "Ainda falta:\n- Restrições alimentares: até 20/02/2099 23:59\n- Camiseta e hotel: até 20/02/2099 23:59\n- Termo de voluntariado: até 01/03/2099 23:59\n\n",
            $this->carteiro->enviados[0]['corpo']
        );
        $this->assertStringNotContainsString('Confirmar presença', $this->carteiro->enviados[0]['corpo'], 'that deadline has passed: HR deals with it');
    }

    /** The command did not run on the 3rd: the reminder goes on the 4th. Somebody selected two days before the deadline gets one, not two. */
    public function testMissedDays(): void
    {
        $this->selecionada('Ana Teste');
        $this->esvaziarFila();
        $this->assertSame(['pessoas' => 1, 'itens' => 1], $this->dia('02-04'));
        $this->clock->moveTo(self::ABERTA);
        $this->selecionada('Bia Teste');
        $this->clock->moveTo('2099-02-04 09:00:00');
        $this->esvaziarFila();
        $this->assertSame(['pessoas' => 2, 'itens' => 2], $this->dia('02-08'));
        $this->assertSame(['pessoas' => 0, 'itens' => 0], $this->dia('02-08'));
    }

    /** The reminder is in the queue, and Ana confirms before it leaves. */
    public function testAnsweredJustBefore(): void
    {
        $ana = $this->selecionada('Ana Teste');
        $this->esvaziarFila();
        $this->banco->executar("UPDATE voluntario_item SET ativo = 0 WHERE codigo <> 'confirmar' AND rodada_id = ?", [$this->rodada]);
        $this->dia('02-03');
        $this->s->itens->confirmar($this->item('confirmar'), $ana);
        $this->assertSame(['cancelado' => 1], $this->enviarFila());
    }

    /** HR gives Ana until the 20th: the reminders start again for the new day. */
    public function testANewDeadline(): void
    {
        $ana = $this->selecionada('Ana Teste');
        $this->banco->executar("UPDATE voluntario_item SET ativo = 0 WHERE codigo <> 'confirmar' AND rodada_id = ?", [$this->rodada]);
        $this->dia('02-09');
        $this->s->itens->mudarPrazo($this->item('confirmar'), $ana, '2099-02-20 12:00:00', null);
        $this->assertSame(0, $this->dia('02-12')['itens']);
        $this->assertSame(1, $this->dia('02-13')['itens']);
    }

    // --- The texts ---

    /** A name typed as "{link}" stays a name. Line breaks in it do not make new lines. */
    public function testAStrangeName(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->inscrever($ana);
        $this->banco->executar("UPDATE pessoa SET nome = '{link} Teste' WHERE pessoa_id = ?", [$ana]);
        $this->enviarFila();
        $this->assertStringContainsString('Olá, {link} Teste!', $this->carteiro->enviados[0]['corpo']);
    }

    /** HR's mistakes are found on saving: a field that does not exist, a missing link, an unknown e-mail, two lines in the subject. */
    public function testMistakesInATemplate(): void
    {
        $m = $this->s->modelos;
        foreach ([['link_conta', 'A', 'Abra {link} até {validade}, {nmoe}'], ['link_conta', 'A', 'Abra até {validade}'], ['bom_dia', 'A', 'B'], ['conta_ligada', "A\nBcc: x@x.invalid", 'B'], ['lembrete', 'Abra {link}', '{itens} {link}']] as [$codigo, $assunto, $corpo]) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $m->salvar('ZZEXEMPLO', $codigo, $assunto, $corpo, null));
        }
        foreach ($m::codigos() as $codigo) {
            $previa = $m->previa('ZZEXEMPLO', $codigo);
            $this->assertDoesNotMatchRegularExpression('/[{}]/', $previa['assunto'] . $previa['corpo'], $codigo);
        }
    }

    /**
     * An e-mail is plain text: the program that shows it decides where a link
     * begins and ends. In "Entre em https://...abc." some of them take the
     * full stop as part of the address, and the person lands on "this link
     * does not exist". So a link stands alone in the text HR writes: a space
     * or the start of the line before it, a space or the end of the line after.
     */
    public function testALinkStandsAlone(): void
    {
        $salvar = fn(string $corpo) => $this->s->modelos->salvar('ZZEXEMPLO', 'convite', 'Convite', $corpo, null);
        foreach ([
            "{link}\n{link_parar}",
            'Venha! {link} Até lá. {link_parar}',
            // As in the event file.
            "Oi, {nome}!\n\n{link}\n\nSe não quiser mais receber estes convites: {link_parar}",
            // From Windows, where a line ends with two characters.
            "Oi!\r\n{link}\r\nTchau: {link_parar}\r\n",
        ] as $certo) {
            $salvar($certo);
            $this->assertSame($certo, $this->banco->valor("SELECT corpo FROM voluntario_email_modelo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'convite' AND campanha_id IS NULL"));
        }
        foreach ([
            'Entre em {link}. {link_parar}', '({link}) {link_parar}', 'Aqui:{link} {link_parar}', '<{link}> {link_parar}', '{link}{link_parar}',
            '{link} Para parar, {link_parar}, e pronto', '{link}{nome} {link_parar}', "{link}/\n{link_parar}", '{nome}{link} {link_parar}', "{link}\u{A0} {link_parar}",
            // The same link twice: once right does not make up for the other.
            "{link}\nou {link}!\n{link_parar}",
        ] as $colado) {
            $this->assertStringContainsString('sozinho', $this->recusa(Recusado::VALOR_INVALIDO, fn() => $salvar($colado))->getMessage(), $colado);
        }
    }

    /**
     * A text saved before links had to stand alone. Nobody is told by an error
     * when it is sent, so the sign-up does not open while it is there, and
     * says WHICH e-mail to correct. The same for a text that is only this
     * event's. Copying the event still works: the copy has the same text, and
     * does not open either.
     */
    public function testAnOldTextWithAGluedLinkStopsTheOpening(): void
    {
        $falta = fn(): array => $this->s->campanhas->oQueFalta($this->campanha);
        $this->assertSame([], $falta());
        $corpo = (string) $this->banco->valor("SELECT corpo FROM voluntario_email_modelo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'link_conta'");
        // Straight into the table, because the system does not save it any more.
        $this->banco->executar("UPDATE voluntario_email_modelo SET corpo = ? WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'link_conta'", [str_replace('{link}', '{link}.', $corpo)]);
        $this->assertCount(1, $falta());
        $this->assertStringContainsString('"Link para entrar" (link_conta)', $falta()[0]);
        $this->assertSame('emails', $this->s->campanhas->faltas($this->campanha)[0]['sobre'], 'The page leads HR to the e-mails.');
        $this->s->campanhas->mudarEstado($this->campanha, 'rascunho', null);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->campanhas->mudarEstado($this->campanha, 'aberta', null));

        // HR corrects it, and it opens.
        $this->s->modelos->salvar('ZZEXEMPLO', 'link_conta', 'Seu link', $corpo, null);
        $this->s->campanhas->mudarEstado($this->campanha, 'aberta', null);

        // Another one, only of this event.
        $this->s->modelos->salvar('ZZEXEMPLO', 'convite', 'Só deste', 'Venha! {link} {link_parar}', null, $this->campanha);
        $this->banco->executar("UPDATE voluntario_email_modelo SET corpo = 'Venha! ({link}) {link_parar}' WHERE campanha_id = ?", [$this->campanha]);
        $this->assertStringContainsString('"Convite" (convite)', $falta()[0]);
        $this->s->modelos->salvar('ZZEXEMPLO', 'convite', 'Só deste', 'Venha! ({link}) {link_parar}', null, $this->campanha, copia: true);
    }
}
