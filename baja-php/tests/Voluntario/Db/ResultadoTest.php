<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Publicacao;
use PHPUnit\Framework\Attributes\Group;

/**
 * What happens when the result of a selection goes out, and after it: the
 * e-mails, and calling from the waitlist (BAJAAPP-119).
 *
 * NOBODY READS A REFUSAL IN AN E-MAIL. There are two texts. One says "you
 * were selected". The other says only "the result is out", and goes to
 * everybody else, whatever the result is.
 */
#[Group('voluntarios')]
final class ResultadoTest extends SelecaoDbTestCase
{
    private const REGRA = ['tipo' => 'formado_ha', 'anos' => 2, 'texto_publico' => 'Quem se formou há menos de 2 anos não participa.'];

    /** @return array{estado: string, explicacao: ?string} what the person reads about the competition */
    private function pagina(int $candidatura): array
    {
        return array_intersect_key($this->s->inscricoes->ler($this->campanha, $this->pessoaDe($candidatura))['candidaturas'][0], ['estado' => 0, 'explicacao' => 0]);
    }

    /** Sends the queue. @return array<string, string> first word of the address => subject */
    private function enviados(): array
    {
        $this->carteiro->enviados = [];
        $this->enviarFila();
        $lidos = [];
        foreach ($this->carteiro->enviados as $e) {
            $lidos[strtok($e['para'], '@')] = $e['assunto'];
        }
        ksort($lidos);
        return $lidos;
    }

    /**
     * Five people, one place.
     *
     *     Ana     selected                          "Você foi selecionado"
     *     Bia     waitlist                          "Saiu o resultado"
     *     Caio    graduated last year: rule         "Saiu o resultado"
     *     Duda    refused by HR                     "Saiu o resultado"
     *     Eva     left before                       nothing
     *
     * Caio reads on his page which rule kept him out, only after publishing.
     */
    public function testTheEmailsAndThePages(): void
    {
        [$ana, $bia, $duda, $eva] = [$this->aprovada('Ana Teste'), $this->aprovada('Bia Teste', [self::QUI]), $this->aprovada('Duda Teste'), $this->aprovada('Eva Teste')];
        $caio = $this->aprovada('Caio Teste', null, 'comissario', self::formadaEm(2098));
        $this->s->candidatos->decidir($duda, EstadoCandidatura::RECUSADO, 'Motivo interno', $this->rh);
        $this->s->inscricoes->desistir($eva, $this->pessoaDe($eva));
        $this->preparar(10, ['elegibilidade' => [self::REGRA]]);
        $this->linha('projeto', self::QUA);
        $selecao = $this->s->selecoes->rodar($this->rodada, $this->rh);
        $this->aprovarSelecao($selecao, $this->rh);
        $this->enviados();
        $this->assertSame(['estado' => 'inscrito', 'explicacao' => null], $this->pagina($caio));
        $this->assertSame(['selecionados' => 1, 'lista_de_espera' => 1, 'nao_elegiveis' => 1, 'recusados' => 1, 'sem_resultado' => 0, 'impede' => null], $this->s->publicacao->previa($this->rodada, $this->gerente));
        $this->assertSame([], $this->enviados(), 'approving sends nothing');

        $this->s->publicacao->publicar($this->rodada, $this->rh);

        $neutro = 'Saiu o resultado: Nacional 2099';
        $this->assertSame(['ana' => 'Você foi selecionado: Nacional 2099', 'bia' => $neutro, 'caio' => $neutro, 'duda' => $neutro], $this->enviados());
        $corpos = array_column($this->carteiro->enviados, 'corpo', 'para');
        $semNome = static fn(string $quem) => str_replace(ucfirst($quem), 'X', $corpos["$quem@exemplo.invalid"]);
        $this->assertSame($semNome('bia'), $semNome('duda'), 'the refused get the same words, letter by letter');
        $this->assertSame($semNome('bia'), $semNome('caio'));
        $this->assertSame([], $this->enviados());
        $this->assertSame(['selecionado', 'lista_de_espera', 'nao_elegivel', 'recusado', 'desistiu'], array_map(fn(int $c) => $this->pagina($c)['estado'], [$ana, $bia, $caio, $duda, $eva]));
        $this->assertSame([null, null, self::REGRA['texto_publico'], null, null], array_map(fn(int $c) => $this->pagina($c)['explicacao'], [$ana, $bia, $caio, $duda, $eva]));
    }

    /** The undergraduates' event has a text of its own for who got a place. The other text is not there, so it is the program's. */
    public function testTheCampaignsOwnText(): void
    {
        [$ana, $bia] = [$this->aprovada('Ana Teste'), $this->aprovada('Bia Teste', [self::QUI])];
        $this->s->modelos->salvar('ZZEXEMPLO', 'resultado_selecionado', 'Graduandos: você entrou', "Olá, {nome}!\n{link}", null, $this->campanha);
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $this->selecionarEPublicar();
        $enviados = array_intersect_key($this->enviados(), ['ana' => 0, 'bia' => 0]);
        $this->assertSame(['ana' => 'Graduandos: você entrou', 'bia' => 'Saiu o resultado: Nacional 2099'], $enviados);
    }

    /** Between the publishing and the sending, Ana leaves and Bia loses her place. Neither gets the message that is no longer true. */
    public function testAMessageThatIsNoLongerTrue(): void
    {
        [$ana, $bia] = [$this->aprovada('Ana Teste'), $this->aprovada('Bia Teste')];
        $this->preparar();
        $this->linha('projeto', self::QUA, 2);
        $this->enviados();
        $this->selecionarEPublicar();
        $this->s->inscricoes->desistir($ana, $this->pessoaDe($ana));
        $this->s->candidatos->decidir($bia, EstadoCandidatura::LISTA_DE_ESPERA, 'Engano', $this->rh);
        $this->assertSame([], $this->enviados());
        $this->assertSame(['resultado_mudou' => 1, 'saiu_da_rodada' => 1], (static function (array $e) {
            ksort($e);
            return $e;
        })(array_count_values($this->banco->coluna("SELECT erro FROM voluntario_email WHERE estado = 'cancelado'"))));
    }

    /** One of the two texts is missing: nothing is published, instead of half of the people not being told. A campaign opens without them. */
    public function testAMissingText(): void
    {
        $this->aprovada('Ana Teste');
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $this->aprovarSelecao($this->s->selecoes->rodar($this->rodada, $this->rh), $this->rh);
        $this->banco->executar("DELETE FROM voluntario_email_modelo WHERE programa_id = 'ZZEXEMPLO' AND codigo = ?", [Modelos::RESULTADO_PUBLICADO]);
        $fila = $this->quantas('voluntario_email');
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->publicacao->publicar($this->rodada, $this->rh));
        $this->assertSame([null, $fila], [$this->s->publicacao->quando($this->rodada), $this->quantas('voluntario_email')]);
        $this->assertSame([], $this->s->campanhas->oQueFalta($this->campanha));
    }

    /**
     * The e-mail asks Ana to confirm on her page. The button there is the
     * item "Confirmar presença", and HR forgot it, or turned it off. She
     * would look for a button that does not exist, so nothing is published
     * until it is back. The selection stays approved meanwhile.
     */
    public function testNowhereToConfirm(): void
    {
        $this->aprovada('Ana Teste');
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $this->aprovarSelecao($this->s->selecoes->rodar($this->rodada, $this->rh), $this->rh);
        $ligar = fn(int $ativo) => $this->banco->executar("UPDATE voluntario_item SET ativo = ? WHERE rodada_id = ? AND tipo = 'confirmacao'", [$ativo, $this->rodada]);
        $fila = $this->quantas('voluntario_email');
        $ligar(0);
        $impede = $this->s->publicacao->previa($this->rodada, $this->rh)['impede'];
        $this->assertSame(Publicacao::FALTA_CONFIRMACAO, $impede);
        $this->assertSame($impede, $this->recusa(Recusado::ESTADO, fn() => $this->s->publicacao->publicar($this->rodada, $this->rh))->getMessage());
        $this->assertSame([null, $fila], [$this->s->publicacao->quando($this->rodada), $this->quantas('voluntario_email')]);

        $ligar(1);
        $this->assertNull($this->s->publicacao->previa($this->rodada, $this->rh)['impede']);
        $this->s->publicacao->publicar($this->rodada, $this->rh);
        $this->assertNotNull($this->s->publicacao->quando($this->rodada));
    }

    /** A round that is already over, as an imported one, sends no e-mail and asks nobody to confirm: it needs no such item. */
    public function testARoundThatIsOverNeedsNowhereToConfirm(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $this->banco->executar("UPDATE voluntario_candidatura SET estado = 'selecionado' WHERE candidatura_id = ?", [$ana]);
        $this->banco->executar("UPDATE voluntario_item SET ativo = 0 WHERE rodada_id = ? AND tipo = 'confirmacao'", [$this->rodada]);
        $this->assertNotNull($this->s->publicacao->previa($this->rodada, $this->rh)['impede']);
        $fila = $this->quantas('voluntario_email');
        $this->clock->moveTo('2099-04-01 10:00:00');
        $this->s->publicacao->publicar($this->rodada, $this->rh);
        $this->assertSame($fila, $this->quantas('voluntario_email'));
    }

    /** Somebody ran a selection, so its result must be approved before anything is published, whatever state people were put in by hand. */
    public function testARunNobodyApproved(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $this->s->selecoes->rodar($this->rodada, $this->rh);
        $this->banco->executar("UPDATE voluntario_candidatura SET estado = 'selecionado' WHERE candidatura_id = ?", [$ana]);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->publicacao->publicar($this->rodada, $this->rh));
    }

    /** Bia signs up between the approval and the publishing. No selection decided about her, so she is on the waitlist, and the record says why. */
    public function testWhoSignedUpAfterTheSelection(): void
    {
        $this->aprovada('Ana Teste');
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $this->aprovarSelecao($this->s->selecoes->rodar($this->rodada, $this->rh), $this->rh);
        $bia = $this->inscrita('Bia Teste');
        $this->assertSame(1, $this->s->publicacao->previa($this->rodada, $this->rh)['sem_resultado']);
        $this->s->publicacao->publicar($this->rodada, $this->rh);
        $this->assertSame(['lista_de_espera', 'lista_de_espera'], [$this->estado($bia), $this->pagina($bia)['estado']]);
        $this->assertStringContainsString('sem ter passado por uma seleção', $this->ultima($bia)['motivo']);
    }

    /** @return array<string, mixed> the last thing that happened to a candidate */
    private function ultima(int $candidatura): array
    {
        $mudancas = $this->s->candidatos->mudancas($candidatura, $this->gerente);
        return $mudancas[count($mudancas) - 1];
    }

    // ------------------------------------------------- calling from the waitlist

    /**
     * The result is out. Ana and Bia have the two places of Wednesday; Caio
     * and Duda wait, because they can only come on Thursday and nobody was
     * needed then.
     *
     * @return array{ana: int, bia: int, caio: int, duda: int, quarta: int}
     */
    private function mundo(): array
    {
        $c = [
            'ana' => $this->aprovada('Ana Teste', [self::QUA]), 'bia' => $this->aprovada('Bia Teste', [self::QUA]), 'caio' => $this->aprovada('Caio Teste', [self::QUI], 'comissario'),
            'duda' => $this->aprovada('Duda Teste', [self::QUI, self::SEX], 'assessor', [], ['preferencia' => ['final']]),
        ];
        $this->preparar(3);
        $c['quarta'] = $this->linha('projeto', self::QUA, 2);
        $this->selecionarEPublicar();
        $this->enviados();
        return $c;
    }

    /**
     * Ten days before the event a place opens on Thursday, for an assessor.
     * Two people wait; only Duda has the rank. HR calls her: she reads
     * "Selecionado" at once, gets the e-mail, and gets days to answer, since
     * the deadline of the others is long gone. Nothing is published again.
     */
    public function testCallingFromTheWaitlist(): void
    {
        $c = $this->mundo();
        $quinta = $this->linha('final', self::QUI, 1, ['cargo_id' => $this->cargo('assessor')]);
        $sexta = $this->linha('seguranca', self::SEX);
        $this->s->itens->salvar($this->rodada, 'confirmar', ['nome' => 'Confirmar presença', 'tipo' => 'confirmacao', 'ordem' => 1, 'prazo' => '2099-02-10 23:59:59', 'dias_para_chamados' => 2], null);
        $this->clock->moveTo('2099-03-08 10:00:00');

        $this->assertSame([[$quinta, 1, 1], [$sexta, 1, 1]], array_map(static fn(array $v) => [$v['demanda_id'], $v['faltam'], $v['cabem']], $this->s->candidatos->vagas($this->rodada, $this->gerente)));
        $cabem = $this->s->candidatos->quemCabe($quinta, $this->gerente);
        [$duda] = $cabem->itens;
        $this->assertSame([1, $c['duda'], 'Assessor Técnico', 1, [$sexta], []], [$cabem->total, $duda['candidatura_id'], $duda['cargo'], $duda['preferencia'], array_column($duda['outros_lugares'], 'demanda_id'), $duda['avisos']]);
        $publicada = $this->s->publicacao->quando($this->rodada);

        $this->s->candidatos->chamar($c['duda'], [$quinta, $sexta], 'O titular da Final desistiu', $this->rh);

        $this->assertSame(['selecionado', 'selecionado', [$quinta, $sexta]], [$this->estado($c['duda']), $this->pagina($c['duda'])['estado'], $this->lugares($c['duda'])]);
        $this->assertSame(['duda' => 'Você foi selecionado: Nacional 2099'], $this->enviados());
        $this->assertSame($publicada, $this->s->publicacao->quando($this->rodada));
        $prazos = array_column($this->s->itens->da($c['duda']), 'prazo', 'codigo');
        $this->assertSame(['2099-03-10 23:59:59', '2099-02-20 23:59:59'], [$prazos['confirmar'], $prazos['alimentacao']], 'only the items that say so');
        $this->assertSame([], $this->s->candidatos->vagas($this->rodada, $this->gerente));
        $this->assertSame(['selecionado', 'rh', 'O titular da Final desistiu', 'zzrbac_rh'], array_slice(array_values($this->ultima($c['duda'])), 1, 4));
    }

    /** Each thing that stops a call. In the end nobody was called and no e-mail is waiting. */
    public function testCallsThatAreRefused(): void
    {
        $c = $this->mundo();
        $quinta = $this->linha('final', self::QUI, 1, ['cargo_id' => $this->cargo('assessor')]);
        $outra = $this->linha('projeto', self::QUI);
        $eva = $this->inscrita('Eva Teste');
        $chamar = fn(int $quem, array $onde) => fn() => $this->s->candidatos->chamar($quem, $onde, 'Faltou gente', $this->rh);
        $this->esvaziarFila();
        $this->recusa(Recusado::VALOR_INVALIDO, $chamar($c['caio'], [$quinta]), 'not his rank');
        $this->recusa(Recusado::VALOR_INVALIDO, $chamar($c['duda'], [$quinta, $outra]), 'two lines on one day');
        $this->recusa(Recusado::EM_USO, $chamar($c['duda'], [$c['quarta']]), 'taken');
        $this->recusa(Recusado::ESTADO, $chamar($c['ana'], []), 'has a place already');
        $this->recusa(Recusado::ESTADO, $chamar($eva, []), 'registration not approved');
        $this->assertStringContainsString('ainda não foi aprovado', $this->s->candidatos->quemCabe($outra, $this->rh)->itens[2]['avisos'][0]);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->candidatos->chamar($c['duda'], [], 'x', $this->gerente));

        $this->s->candidatos->chamar($c['caio'], [], 'Ajuda geral', $this->rh);
        $this->recusa(Recusado::ESTADO, $chamar($c['duda'], [$quinta]), 'the round takes three');
        $this->assertSame(['caio' => 'Você foi selecionado: Nacional 2099'], $this->enviados());
        $this->clock->moveTo('2099-03-19 19:00:00');
        $this->recusa(Recusado::ESTADO, fn() => $this->s->candidatos->quemCabe($quinta, $this->rh), 'that day is over');
    }

    /**
     * The same rules about teams hold for the waitlist. Caio's new answer
     * waits: he shows up with a warning and cannot be called. Then HR keeps
     * him out of Projeto: only Final is left for him. Then not eligible: he
     * fits nowhere, and not even a place without a line can be given to him.
     */
    public function testCallingSomebodyWithARelationWithATeam(): void
    {
        $c = $this->mundo();
        [$projeto, $final] = [$this->linha('projeto', self::QUI), $this->linha('final', self::QUI)];
        $chamar = fn(array $onde) => fn() => $this->s->candidatos->chamar($c['caio'], $onde, 'Faltou gente', $this->rh);
        $avisos = fn(int $onde) => array_column($this->s->candidatos->quemCabe($onde, $this->rh)->itens, 'avisos', 'candidatura_id')[$c['caio']] ?? null;
        $this->responderEquipes($c['caio'], 'Ajudo uma equipe');
        $this->assertSame(['Falta avaliar o que a pessoa respondeu sobre vínculo com equipes: avalie antes de chamar.'], $avisos($projeto));
        $this->recusa(Recusado::ESTADO, $chamar([$projeto]));

        $this->s->relacoes->restringir($this->relacao($c['caio']), 'Motivo interno', $this->rh, ['Equipe Inventada'], [$this->catalogo('projeto')]);
        $this->assertSame([null, ['O RH decidiu que a pessoa fica fora destas equipes: Equipe Inventada.']], [$avisos($projeto), $avisos($final)]);
        $this->recusa(Recusado::VALOR_INVALIDO, $chamar([$projeto]));

        $this->s->relacoes->naoElegivel($this->relacao($c['caio']), 'Motivo interno', $this->rh);
        $this->assertNull($avisos($final));
        $this->recusa(Recusado::ESTADO, $chamar([]));

        $this->s->relacoes->restringir($this->relacao($c['caio']), 'Motivo interno', $this->rh, [], [$this->catalogo('projeto')]);
        $chamar([$final])();
        $this->assertSame([$final], $this->lugares($c['caio']));
    }

    /**
     * Nobody may take part in the first two years after graduating. The
     * selection ran with Ana only, and the others signed up after it, so it
     * never looked at them:
     *
     *     Bia     graduated in 2090                 nothing to say
     *     Caio    graduated in 2098, last year      does not meet the rule
     *     Duda    graduated in 2097                 13 months or almost 3 years: we cannot tell
     *     Eva     did not say when                  a fact is missing
     *
     * HR is warned, and calls the last three only by saying that they know,
     * with a reason. What was confirmed stays in the record.
     */
    public function testWhoWasNeverCheckedAgainstTheRules(): void
    {
        $this->aprovada('Ana Teste', [self::QUA]);
        $this->preparar(10, ['elegibilidade' => [self::REGRA]]);
        $this->linha('projeto', self::QUA);
        $this->selecionarEPublicar();
        $quinta = $this->linha('projeto', self::QUI, 4);
        $bia = $this->aprovada('Bia Teste');
        $caio = $this->aprovada('Caio Teste', null, 'assessor', self::formadaEm(2098));
        $duda = $this->aprovada('Duda Teste', null, 'assessor', self::formadaEm(2097));
        $eva = $this->aprovada('Eva Teste');
        $this->banco->executar('UPDATE pessoa_formacao SET concluida = 1, ano_conclusao = NULL WHERE pessoa_id = ?', [$this->pessoaDe($eva)]);
        $this->esvaziarFila();

        $cabem = array_column($this->s->candidatos->quemCabe($quinta, $this->gerente)->itens, null, 'candidatura_id');
        $regra = 'regra "formado há pelo menos 2 ano(s)"';
        $this->assertSame([false, true, true, true], array_map(static fn(int $c) => $cabem[$c]['confirmar'], [$bia, $caio, $duda, $eva]));
        $this->assertSame([[], ["Não atende à $regra."], ['Falta o ano da formatura.']], array_map(static fn(int $c) => $cabem[$c]['avisos'], [$bia, $caio, $eva]));
        $this->assertStringContainsString('Caso de fronteira', $cabem[$duda]['avisos'][0]);

        $chamar = fn(int $quem, string $motivo = 'Faltou gente', bool $mesmoAssim = false) => fn() => $this->s->candidatos->chamar($quem, [$quinta], $motivo, $this->rh, $mesmoAssim);
        foreach ([$caio => "não atende à $regra", $duda => "sem dados para a $regra", $eva => "sem dados para a $regra"] as $quem => $oque) {
            $this->assertStringContainsString($oque, $this->recusa(Recusado::CONFIRMAR, $chamar($quem))->getMessage());
        }
        $this->recusa(Recusado::VALOR_INVALIDO, $chamar($caio, '  ', true), 'confirmed, without a reason');
        $this->recusa(Recusado::VALOR_INVALIDO, $chamar($caio, str_repeat('a', 501), true), 'a reason that is too long');
        $this->assertSame([['inscrito'], []], [array_values(array_unique(array_map($this->estado(...), [$bia, $caio, $duda, $eva]))), $this->enviados()], 'nobody was called');

        $chamar($bia)();
        $this->assertSame('Faltou gente', $this->ultima($bia)['motivo']);
        $chamar($caio, 'Só ele sabe montar a rampa', true)();
        $this->assertSame(['selecionado', "Só ele sabe montar a rampa [Confirmado: não atende à $regra]"], [$this->estado($caio), $this->ultima($caio)['motivo']]);
        $longo = str_repeat('a', 500);
        $chamar($eva, $longo, true)();
        $this->assertSame($longo, $this->ultima($eva)['motivo'], 'what HR wrote is not cut');
        $this->assertSame([[$quinta], [$quinta], [], [$quinta]], array_map($this->lugares(...), [$bia, $caio, $duda, $eva]));
        $this->assertSame(['bia', 'caio', 'eva'], array_keys($this->enviados()));
    }

    /**
     * The rules hold for somebody the selection did look at, too. Bia was on
     * the waitlist and met every rule. Then the year she graduated was
     * corrected. A CPF that HR checked with somebody else, which
     * a selection stops at, asks for the same confirmation.
     */
    public function testWhoStoppedMeetingARule(): void
    {
        $cpf = self::cpf('123123123');
        $ana = $this->aprovada('Ana Teste', [self::QUA], 'assessor', ['identificacao' => ['cpf' => $cpf]]);
        $this->s->cpf->conferirIdentidade($this->pessoaDe($ana), 'gov.br', $this->rh->getUserId());
        $bia = $this->aprovada('Bia Teste', [self::QUI]);
        $caio = $this->aprovada('Caio Teste', [self::QUI]);
        $this->preparar(10, ['elegibilidade' => [self::REGRA]]);
        $this->linha('projeto', self::QUA);
        $this->selecionarEPublicar();
        $quinta = $this->linha('projeto', self::QUI, 2);
        $chamar = fn(int $quem, bool $mesmoAssim = false) => fn() => $this->s->candidatos->chamar($quem, [$quinta], 'Faltou gente', $this->rh, $mesmoAssim);
        $this->banco->executar('UPDATE pessoa_formacao SET ano_conclusao = 2098 WHERE pessoa_id = ?', [$this->pessoaDe($bia)]);
        $this->recusa(Recusado::CONFIRMAR, $chamar($bia));
        $chamar($bia, true)();

        $this->salvarCartao($this->pessoaDe($caio), 'identificacao', ['cpf' => $cpf]);
        $this->assertStringContainsString('CPF já conferido com outra pessoa', $this->recusa(Recusado::CONFIRMAR, $chamar($caio))->getMessage());
        $chamar($caio, true)();
        $this->assertSame([[$quinta], [$quinta]], [$this->lugares($bia), $this->lugares($caio)]);
    }

    /** Before publishing nobody is called: HR changes the proposal instead. */
    public function testNotBeforePublishing(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $this->preparar();
        $this->recusa(Recusado::ESTADO, fn() => $this->s->candidatos->chamar($ana, [], 'x', $this->rh));
    }

    /** Ana leaves. Her place on Wednesday is open again, and she is counted nowhere. Coming back does not give it back. */
    public function testWhoLeavesOpensAPlace(): void
    {
        $c = $this->mundo();
        $this->assertSame([], $this->s->candidatos->vagas($this->rodada, $this->rh));
        $this->s->inscricoes->desistir($c['ana'], $this->pessoaDe($c['ana']));
        $this->assertSame([[$c['quarta'], 1]], array_map(static fn(array $v) => [$v['demanda_id'], $v['faltam']], $this->s->candidatos->vagas($this->rodada, $this->rh)));
        $this->s->candidatos->decidir($c['ana'], EstadoCandidatura::INSCRITO, 'Ela ligou: foi engano', $this->rh);
        $this->assertSame([[], 'lista_de_espera'], [$this->lugares($c['ana']), $this->pagina($c['ana'])['estado']]);
        $this->s->candidatos->chamar($c['ana'], [$c['quarta']], 'De volta', $this->rh);
        $this->assertSame([$c['quarta']], $this->lugares($c['ana']));
        $this->assertSame(['ana' => 'Você foi selecionado: Nacional 2099'], $this->enviados());
    }

    /** HR writes down what a person told them, and refuses. A place is never given this way. Only who approves decides. */
    public function testDecidingAboutOnePerson(): void
    {
        $c = $this->mundo();
        $s = $this->s->candidatos;
        $s->decidir($c['ana'], EstadoCandidatura::CONFIRMADO, 'Confirmou por telefone', $this->rh);
        $this->assertSame(['confirmado', [$c['quarta']]], [$this->estado($c['ana']), $this->lugares($c['ana'])]);
        $s->decidir($c['ana'], EstadoCandidatura::LISTA_DE_ESPERA, 'Reduzimos a equipe', $this->rh);
        $this->assertSame(['lista_de_espera', []], [$this->estado($c['ana']), $this->lugares($c['ana'])]);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $s->decidir($c['caio'], EstadoCandidatura::SELECIONADO, 'x', $this->rh));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $s->decidir($c['caio'], EstadoCandidatura::RECUSADO, 'x', $this->gerente));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $s->decidir(999999999, EstadoCandidatura::RECUSADO, 'x', $this->rh));
        $s->decidir($c['caio'], EstadoCandidatura::RECUSADO, 'Motivo interno', $this->rh);
        $this->assertSame('recusado', $this->pagina($c['caio'])['estado']);
        $this->assertSame([], $this->enviados(), 'no e-mail says so');
    }

    /**
     * HR looks for somebody. The round after publishing: Ana and Bia have a
     * place, Caio and Duda wait. Then Bia is refused, Caio leaves, and Eva
     * signs up late: she is in the list, with no place on the waitlist.
     */
    public function testEverybodyInTheRound(): void
    {
        $c = $this->mundo();
        $s = $this->s->candidatos;
        $ver = fn(array $filtros = []) => array_column($s->daRodada($this->rodada, $filtros, $this->gerente)->itens, null, 'nome');
        $espera = $ver(['estado' => 'lista_de_espera']);
        $this->assertSame([1, 2], array_column($espera, 'ordem'), 'in the order of the waitlist');
        $duda = $espera['Duda Teste']['ordem'];

        $s->decidir($c['bia'], EstadoCandidatura::RECUSADO, 'Motivo interno', $this->rh);
        $s->decidir($c['caio'], EstadoCandidatura::DESISTIU, 'Telefonou', $this->rh);
        $this->inscrita('Eva Teste');
        $todos = $ver();
        $this->assertSame(
            ['Ana Teste' => ['selecionado', null], 'Bia Teste' => ['recusado', null], 'Caio Teste' => ['desistiu', null], 'Duda Teste' => ['lista_de_espera', $duda], 'Eva Teste' => ['inscrito', null]],
            array_map(static fn(array $p) => [$p['estado'], $p['ordem']], $todos)
        );
        $ana = $todos['Ana Teste'];
        $this->assertSame([$c['ana'], $this->pessoaDe($c['ana']), '+5511911111111', 'Assessor Técnico', ['codigo' => 'assessor', 'nome' => 'Assessor Técnico']], [$ana['candidatura_id'], $ana['pessoa_id'], $ana['telefone'], $ana['cargo'], $ana['papel']]);
        $this->assertSame([['demanda_id' => $c['quarta'], 'dia' => self::QUA, 'inicio' => self::QUA . ' 08:00:00', 'fim' => self::QUA . ' 18:00:00', 'atividades' => ['Projeto'], 'padrao' => false]], array_map(static function (array $l): array {
            foreach (['inicio', 'fim'] as $hora) {
                $l[$hora] = date('Y-m-d H:i:s', (int) strtotime($l[$hora]));
            }
            return $l;
        }, $ana['lugares']));
        $this->assertSame([], $todos['Bia Teste']['lugares'], 'the refused lost theirs');
        $this->assertArrayNotHasKey('cargo_codigo', $ana);

        $this->assertSame(['Bia Teste'], array_keys($ver(['estado' => 'recusado'])));
        $this->assertSame(['Duda Teste'], array_keys($ver(['texto' => 'dud'])));
        $this->assertSame([], $ver(['texto' => 'dud', 'estado' => 'selecionado']));
        foreach ([['estado' => 'sumiu'], ['cor' => 'azul'], ['texto' => ['x']]] as $errado) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $ver($errado));
        }
        $leo = $this->usuarioCom('leo', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $s->daRodada($this->rodada, [], $leo));
    }

    /** Who leads Projeto sees who is counted there and below, once the result is out. Not the waitlist, and not other activities. */
    public function testWhoLeadsSeesTheirPeople(): void
    {
        [$ana, $bia] = [$this->aprovada('Ana Teste', [self::QUA]), $this->aprovada('Bia Teste', [self::QUI])];
        $this->preparar();
        $abaixo = $this->linha('projeto-suspensao', self::QUA);
        $this->linha('final', self::QUI);
        $leo = $this->usuarioCom('leo', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        $ver = fn(string $atividade) => $this->s->candidatos->daAtividade($this->local($atividade), $leo);
        $this->aprovarSelecao($this->s->selecoes->rodar($this->rodada, $this->rh), $this->rh);
        $this->assertSame(0, $ver('projeto')->total, 'not published yet');
        $this->s->publicacao->publicar($this->rodada, $this->rh);
        [$linha] = $ver('projeto')->itens;
        $this->assertSame([1, $ana, 'Ana Teste', null, 'selecionado', 'Assessor Técnico', [$abaixo]], [$ver('projeto')->total, $linha['candidatura_id'], $linha['nome'], $linha['telefone'], $linha['estado'], $linha['cargo'], array_column($linha['lugares'], 'demanda_id')]);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $ver('final'));
        foreach ([fn() => $this->s->candidatos->vagas($this->rodada, $leo), fn() => $this->s->candidatos->quemCabe($abaixo, $leo), fn() => $this->s->candidatos->mudancas($bia, $leo)] as $tentar) {
            $this->recusa(Recusado::SEM_PERMISSAO, $tentar);
        }
        $this->assertSame([$bia], array_column($this->s->candidatos->daAtividade($this->local('final'), $this->rh)->itens, 'candidatura_id'));
    }

    /**
     * Leo leads Projeto. Ana and Bia are both on it, and only Ana confirmed
     * her place. Leo gets Ana's telephone, and not Bia's. HR gets both. If Ana
     * goes back to not confirmed, Leo no longer gets hers. Once the event
     * happened, whoever was there had confirmed.
     */
    public function testWhoLeadsSeesThePhoneOfWhoConfirmed(): void
    {
        [$ana, $bia] = [$this->aprovada('Ana Teste', [self::QUA]), $this->aprovada('Bia Teste', [self::QUA])];
        $this->preparar();
        $this->linha('projeto', self::QUA, 2);
        $this->selecionarEPublicar();
        $leo = $this->usuarioCom('leo', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        $telefones = fn(User $quem) => array_column($this->s->candidatos->daAtividade($this->local('projeto'), $quem)->itens, 'telefone', 'candidatura_id');
        $numero = '+5511911111111';
        $this->assertSame([$ana => null, $bia => null], $telefones($leo));

        $this->s->candidatos->decidir($ana, EstadoCandidatura::CONFIRMADO, 'Confirmou por telefone', $this->rh);
        $this->assertSame([$ana => $numero, $bia => null], $telefones($leo));
        foreach ([$this->rh, $this->gerente] as $doRh) {
            $this->assertSame([$ana => $numero, $bia => $numero], $telefones($doRh));
        }

        $this->s->candidaturas->mudar($ana, EstadoCandidatura::PRESENTE, 'rh', 'Esteve no evento', null);
        $this->assertSame([$ana => $numero, $bia => null], $telefones($leo));
        $this->s->candidaturas->mudar($ana, EstadoCandidatura::CONFIRMADO, 'rh', 'Engano', null);
        $this->s->candidaturas->mudar($ana, EstadoCandidatura::SELECIONADO, 'rh', 'Não confirmou', null);
        $this->assertSame([$ana => null, $bia => null], $telefones($leo));
    }

    /** The number of days for who is called is from 1 to 90, and only makes sense with a deadline. */
    public function testDaysForWhoIsCalled(): void
    {
        $item = ['nome' => 'Confirmar', 'tipo' => 'confirmacao', 'prazo' => '2099-02-10 23:59:59'];
        foreach ([0, 91, '2'] as $dias) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->itens->salvar($this->rodada, 'confirmar', $item + ['dias_para_chamados' => $dias], null));
        }
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->itens->salvar($this->rodada, 'confirmar', ['prazo' => null, 'dias_para_chamados' => 2] + $item, null));
    }
}
