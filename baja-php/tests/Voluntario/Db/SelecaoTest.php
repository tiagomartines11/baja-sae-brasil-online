<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Publicacao;
use Baja\Voluntario\RelacoesEquipe;
use Baja\Voluntario\Selecao\Selecoes;
use PHPUnit\Framework\Attributes\Group;

/**
 * Running the selection of a round, disagreeing with it and approving it
 * (BAJAAPP-119). Who wins a place and why is in MotorTest, without a
 * database. Here: what is read about people, what is kept, who may do what,
 * and when an approval stops counting.
 */
#[Group('voluntarios')]
final class SelecaoTest extends SelecaoDbTestCase
{
    private function rodar(?string $semente = 'semente'): int
    {
        return $this->s->selecoes->rodar($this->rodada, $this->gerente, $semente);
    }

    /** @param int[] $candidaturas @return string[] their results, in the same order */
    private function de(int $selecao, array $candidaturas): array
    {
        $r = $this->resultados($selecao);
        return array_map(static fn(int $c) => $r[$c] ?? '-', $candidaturas);
    }

    /** @return string[] what stops this run from being approved */
    private function desatualizada(int $selecao): array
    {
        return $this->s->selecoes->ler($selecao, $this->rh)['desatualizada'];
    }

    // ---------------------------------------------------- what it needs first

    /** A selection asks for five things, and says all that are missing at once. */
    public function testWhatIsMissing(): void
    {
        $nova = $this->s->rodadas->salvarRodada($this->campanha, 'outra', ['nome' => 'Outra', 'conclusao' => 'presenca', 'inicio' => self::QUA, 'fim' => self::SAB], null);
        $falta = $this->s->selecoes->falta($nova, $this->gerente);
        $this->assertCount(5, $falta);
        $this->assertSame(Selecoes::FALTA_EVENTO, $falta[0]);
        $recusa = $this->recusa(Recusado::ESTADO, fn() => $this->s->selecoes->rodar($nova, $this->gerente));
        $this->assertSame([implode(' ', $falta), Recusado::SEM_EVENTO], [$recusa->getMessage(), $recusa->codigo], 'The page shows a link to choose the event when it sees the code.');
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $this->assertSame([], $this->s->selecoes->falta($this->rodada, $this->gerente));

        // Without the item to confirm the place, the result could not be published. HR learns it now, and not on that day.
        $this->banco->executar("DELETE FROM voluntario_item WHERE rodada_id = ? AND tipo = 'confirmacao'", [$this->rodada]);
        $this->assertSame([Publicacao::FALTA_CONFIRMACAO], $this->s->selecoes->falta($this->rodada, $this->gerente));
        $this->assertNull($this->recusa(Recusado::ESTADO, fn() => $this->s->selecoes->rodar($this->rodada, $this->gerente))->codigo, 'The event is there: no code.');
        // What the message says to do: the item in the campaign's file, loaded again.
        $this->carregar(self::exemplo('inscricao.json'));
        $this->assertSame([], $this->s->selecoes->falta($this->rodada, $this->gerente));
        $this->recusa(Recusado::ESTADO, fn() => $this->rodar(), 'nobody signed up');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->rodar('com espaço'));
    }

    // ------------------------------------------------- who needs a decision

    /**
     * Ana was approved with no CPF. Later she types a CPF, and it is the one
     * that HR checked with Bia. Ana stays approved, by design, and a selection must not
     * let her through as if nothing had happened: HR has to look at the two
     * records first. Bia, who had the CPF before, is not affected.
     */
    public function testAnApprovedPersonWhoseCpfIsOnAnotherRecord(): void
    {
        $cpf = self::cpf('123123123');
        $bia = $this->aprovada('Bia Teste', null, 'assessor', ['identificacao' => ['cpf' => $cpf]]);
        $this->s->cpf->conferirIdentidade($this->pessoaDe($bia), 'gov.br', $this->rh->getUserId());
        $ana = $this->aprovada('Ana Teste');
        $this->preparar();
        $this->linha('projeto', self::QUA, 5);
        $this->assertSame(['selecionado', 'selecionado'], $this->de($this->rodar(), [$ana, $bia]));

        $this->salvarCartao($this->pessoaDe($ana), 'identificacao', ['cpf' => $cpf]);

        $this->assertSame('aprovado', $this->banco->valor('SELECT estado FROM voluntario_cadastro WHERE pessoa_id = ?', [$this->pessoaDe($ana)]));
        $selecao = $this->rodar();
        $this->assertSame(['decidir', 'selecionado'], $this->de($selecao, [$ana, $bia]));
        $this->assertSame('O CPF que a pessoa informou já foi conferido com outra.', $this->motivo($selecao, $ana));
        $this->recusa(Recusado::ESTADO, fn() => $this->aprovarSelecao($selecao, $this->rh));

        $codigos = fn() => [array_column($this->s->selecoes->candidatos($selecao, [], $this->rh)->itens, 'bloqueios', 'candidatura_id')[$ana], $this->s->selecoes->candidato($selecao, $ana, $this->rh)['bloqueios']];
        $this->assertSame([['cpf'], ['cpf']], $codigos());
        $this->s->selecoes->mudar($selecao, [$ana], 'concorrer', 'São irmãs, e a Ana trocou o número', $this->rh);
        $this->assertSame([[], []], $codigos(), 'HR decided about her');
        $this->assertSame('selecionado', $this->resultados($selecao)[$ana]);
        $this->assertTrue($this->aprovarSelecao($selecao, $this->rh));
    }

    /** Nobody looked at Ana's registration yet. She needs a decision, may only be sent to the waitlist, and is in once HR approves her. */
    public function testARegistrationNotApprovedYet(): void
    {
        $ana = $this->inscrita('Ana Teste');
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $selecao = $this->rodar();
        $this->assertSame(['decidir', 'O cadastro de voluntário ainda não foi aprovado.'], [$this->resultados($selecao)[$ana], $this->motivo($selecao, $ana)]);
        foreach (['selecionar', 'concorrer'] as $decisao) {
            $this->recusa(Recusado::ESTADO, fn() => $this->s->selecoes->mudar($selecao, [$ana], $decisao, 'Conheço', $this->rh));
        }
        $this->s->selecoes->mudar($selecao, [$ana], 'espera', 'Falta analisar', $this->rh);
        $this->assertSame('lista_de_espera', $this->resultados($selecao)[$ana]);

        $this->aprovarCadastro($ana);
        $nova = $this->rodar();
        $this->assertSame('lista_de_espera', $this->resultados($nova)[$ana], 'what was decided comes along');
        $this->s->selecoes->desfazer($nova, $ana, $this->rh);
        $this->assertSame('selecionado', $this->resultados($nova)[$ana]);
    }

    // ------------------------------------------------- relations with teams

    /**
     * Ana changes her answer about teams. Nobody read the new one, so she
     * needs a decision, and the decision is HR reading it: no button of the
     * selection gives her a place before that.
     *
     *     waiting          needs a decision
     *     not eligible     not eligible, and she reads a neutral sentence
     *     no impediment    takes part again
     *
     * Each evaluation changes what the run before had read, so that run
     * cannot be approved any more.
     */
    public function testTheAnswerAboutTeams(): void
    {
        [$ana, $bia] = [$this->aprovada('Ana Teste'), $this->aprovada('Bia Teste')];
        $this->preparar();
        $this->linha('projeto', self::QUA, 5);
        $antes = $this->rodar();
        $this->responderEquipes($ana, 'Meu irmão corre na Equipe Inventada');
        $this->assertSame(['O que sabemos de 1 pessoa(s) mudou.'], $this->desatualizada($antes));

        $selecao = $this->rodar();
        $this->assertSame(['decidir', 'selecionado'], $this->de($selecao, [$ana, $bia]));
        $this->assertSame('Falta avaliar o que a pessoa respondeu sobre vínculo com equipes.', $this->motivo($selecao, $ana));
        foreach (['selecionar', 'concorrer'] as $decisao) {
            $this->recusa(Recusado::ESTADO, fn() => $this->s->selecoes->mudar($selecao, [$ana], $decisao, 'Conheço', $this->rh));
        }
        $this->recusa(Recusado::ESTADO, fn() => $this->aprovarSelecao($selecao, $this->rh));

        $this->s->relacoes->naoElegivel($this->relacao($ana), 'O irmão é o capitão', $this->rh);
        $this->assertSame(['O que sabemos de 1 pessoa(s) mudou.'], $this->desatualizada($selecao));
        $selecao = $this->rodar();
        $this->assertSame(['nao_elegivel', 'selecionado'], $this->de($selecao, [$ana, $bia]));
        $lida = $this->s->selecoes->candidato($selecao, $ana, $this->rh);
        $this->assertSame(RelacoesEquipe::TEXTO_PUBLICO, $lida['explicacao']);
        $this->assertSame(['resultado' => 'nao_elegivel', 'equipes' => [], 'atividades' => []], $lida['relacao']);
        $this->assertSame(0, $this->quantas('voluntario_selecao_candidato', "CONCAT(dados, motivo, COALESCE(explicacao, '')) REGEXP 'irmão|capitão|Inventada'"), 'a run copies neither the answer nor the reason');
        foreach (['selecionar', 'concorrer', 'espera'] as $decisao) {
            $this->recusa(Recusado::ESTADO, fn() => $this->s->selecoes->mudar($selecao, [$ana], $decisao, 'Conheço', $this->rh));
        }

        $this->s->relacoes->semImpedimento('ZZEXEMPLO', [$this->relacao($ana)], $this->rh, 'Ele saiu da equipe');
        $this->assertSame(['selecionado', 'selecionado'], $this->de($selecao = $this->rodar(), [$ana, $bia]));
        $this->assertTrue($this->aprovarSelecao($selecao, $this->rh));
    }

    /**
     * HR said "Ana has a place", and that comes along from run to run. Then
     * HR reads what she answered about teams: not eligible. The older
     * decision does not bring her back, and it does not use up the only
     * place of the round either: Bia can be given it.
     */
    public function testAnOlderDecisionDoesNotBeatTheEvaluation(): void
    {
        [$ana, $bia] = [$this->aprovada('Ana Teste'), $this->aprovada('Bia Teste')];
        $this->preparar(1);
        $this->linha('projeto', self::QUA, 5);
        $this->s->selecoes->mudar($this->rodar(), [$ana], 'selecionar', 'Combinado', $this->rh);
        $this->responderEquipes($ana, 'Oriento uma equipe');
        $this->assertSame(['decidir', 'selecionado'], $this->de($this->rodar(), [$ana, $bia]));
        $this->s->relacoes->naoElegivel($this->relacao($ana), 'Orienta uma equipe', $this->rh);
        $selecao = $this->rodar();
        $this->s->selecoes->mudar($selecao, [$bia], 'selecionar', 'Combinado', $this->rh);
        $this->assertSame(['nao_elegivel', 'selecionado'], $this->de($selecao, [$ana, $bia]));
    }

    /**
     * HR keeps Ana out of Segurança, and away from one team. Segurança
     * includes Tenda 1, which is under it. She gets Final, although Tenda 1
     * came first. A line of the demand does not say which team it is about,
     * so the selection cannot check the team: HR sees its name in the list.
     */
    public function testRestrictedActivitiesAndTeams(): void
    {
        $ana = $this->aprovada('Ana Teste', [self::QUA]);
        $this->preparar();
        $tenda = $this->linha('seguranca-1', self::QUA);
        $lugares = fn(int $selecao) => array_column($this->s->selecoes->candidatos($selecao, [], $this->gerente)->itens[0]['lugares'], 'demanda_id');
        $this->assertSame([$tenda], $lugares($selecao = $this->rodar()));

        $this->s->relacoes->restringir($this->relacao($ana), 'A irmã está na equipe', $this->rh, ['Equipe Inventada'], [$this->catalogo('seguranca')]);

        $this->assertSame(['O que sabemos de 1 pessoa(s) mudou.'], $this->desatualizada($selecao));
        $selecao = $this->rodar();
        $this->assertSame(['lista_de_espera', 'restrito', [$this->local('seguranca'), $this->local('seguranca-1')]], [
            $this->resultados($selecao)[$ana], ...array_values(array_diff_key($this->s->selecoes->candidato($selecao, $ana, $this->rh)['relacao'], ['equipes' => 0])),
        ]);
        $this->assertStringStartsWith('A pessoa só caberia em Tenda 1, de que o RH a deixou fora pelo vínculo com uma equipe.', $this->motivo($selecao, $ana));
        $final = $this->linha('final', self::QUA);
        $selecao = $this->rodar();
        $this->assertSame([$final], $lugares($selecao));
        $this->assertSame(['Equipe Inventada'], $this->s->selecoes->candidatos($selecao, [], $this->gerente)->itens[0]['equipes_vedadas']);
    }

    /** One person with two records that were joined: one keeps them out of Projeto, the other out of Final. Both count. */
    public function testRestrictionsOfJoinedRecords(): void
    {
        [$uma, $outra] = [$this->aprovada('Ana Teste'), $this->aprovada('Ana Testes')];
        $this->s->relacoes->restringir($this->relacao($uma), 'Motivo', $this->rh, ['Equipe B'], [$this->catalogo('projeto')]);
        $this->s->relacoes->restringir($this->relacao($outra), 'Motivo', $this->rh, ['Equipe A'], [$this->catalogo('final')]);
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$this->pessoaDe($uma), $this->pessoaDe($outra)]);
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $this->linha('final', self::QUI);
        $tenda = $this->linha('seguranca', self::SEX);
        [$ana] = $this->s->selecoes->candidatos($this->rodar(), [], $this->rh)->itens;
        $this->assertSame([[$tenda], ['Equipe A', 'Equipe B']], [array_column($ana['lugares'], 'demanda_id'), $ana['equipes_vedadas']]);
    }

    /**
     * What changes nothing. Ana was in a team years ago, and still is in
     * another by the records: those are only facts about the past, and HR
     * found no impediment in what she answered. Bia came from an old
     * spreadsheet and was never asked, so there is no answer to wait for.
     */
    public function testATeamOfThePastAndNoAnswer(): void
    {
        [$ana, $bia] = [$this->aprovada('Ana Teste'), $this->aprovada('Bia Teste')];
        $this->preparar();
        $this->linha('projeto', self::QUA, 5);
        $selecao = $this->rodar();
        foreach (['2090-01-01', null] as $fim) {
            $this->banco->inserir('pessoa_vinculo', ['pessoa_id' => $this->pessoaDe($ana), 'tipo_vinculo_id' => $this->banco->valor('SELECT MIN(tipo_vinculo_id) FROM tipo_vinculo'), 'equipe' => 'Equipe Inventada', 'inicio' => '2085-01-01', 'fim' => $fim, 'origem' => 'importacao', 'criado_em' => self::ABERTA]);
        }
        $this->assertSame([], $this->desatualizada($selecao));
        $this->banco->executar('DELETE FROM pessoa_relacao_equipe WHERE pessoa_id = ?', [$this->pessoaDe($bia)]);
        $selecao = $this->rodar();
        $this->assertSame(['selecionado', 'selecionado'], $this->de($selecao, [$ana, $bia]));
        $this->assertNull($this->s->selecoes->candidato($selecao, $bia, $this->rh)['relacao']);
    }

    /**
     * A PLAIN "NÃO" needs nobody. Ana chose "não" and HR never looked at that
     * answer: she gets a place, and nothing stops the publishing. Bia said
     * "sim", so she waits until HR reads what she wrote.
     */
    public function testAPlainNoNeedsNobody(): void
    {
        [$ana, $bia] = [$this->inscrita('Ana Teste'), $this->inscrita('Bia Teste', null, ['equipes' => ['tem_vinculo' => true, 'texto' => 'Oriento uma equipe']])];
        foreach ([$ana, $bia] as $c) {
            $this->s->analiseCadastros->aprovar((int) $this->banco->valor('SELECT cadastro_id FROM voluntario_cadastro WHERE pessoa_id = ?', [$this->pessoaDe($c)]), $this->cargo('assessor'), $this->rh, semCpf: true);
        }
        $this->preparar();
        $this->linha('projeto', self::QUA, 5);
        $selecao = $this->rodar();
        $this->assertSame(['selecionado', 'decidir'], $this->de($selecao, [$ana, $bia]));
        $this->assertSame(['sem_vinculo', 'aguarda'], array_map(fn(int $c) => $this->s->selecoes->candidato($selecao, $c, $this->rh)['relacao']['resultado'], [$ana, $bia]));

        $this->s->selecoes->mudar($selecao, [$bia], 'espera', 'Fica para depois', $this->rh);
        $this->assertTrue($this->aprovarSelecao($selecao, $this->rh));
        $this->s->publicacao->publicar($this->rodada, $this->rh);
        $this->assertSame('selecionado', $this->estado($ana));
    }

    /**
     * AFTER THE APPROVAL, BEFORE PUBLISHING. Ana, who has a place, answers
     * again. Publishing would tell her "selected" with an answer nobody read,
     * so it waits for HR. "No impediment": it can go out, with the same
     * approval. Kept out of the activity she is on: another run is needed.
     * Bia has no place, so her new answer stops nothing.
     */
    public function testAnswersBetweenTheApprovalAndPublishing(): void
    {
        [$ana, $bia] = [$this->aprovada('Ana Teste', [self::QUA]), $this->aprovada('Bia Teste', [self::QUI])];
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $this->assertTrue($this->aprovarSelecao($this->rodar(), $this->rh));
        $impede = fn() => $this->s->publicacao->previa($this->rodada, $this->gerente)['impede'];

        $this->responderEquipes($bia, 'Oriento uma equipe');
        $this->assertNull($impede());
        $this->responderEquipes($ana, 'Ajudo uma equipe');
        $this->assertSame('Falta avaliar o que 1 pessoa(s) com lugar responderam sobre vínculo com equipes.', $impede());
        $this->recusa(Recusado::ESTADO, fn() => $this->s->publicacao->publicar($this->rodada, $this->rh));
        $this->s->relacoes->semImpedimento('ZZEXEMPLO', [$this->relacao($ana)], $this->rh);
        $this->assertNull($impede());
        $this->s->relacoes->restringir($this->relacao($ana), 'Motivo', $this->rh, ['Equipe Inventada'], [$this->catalogo('final')]);
        $this->assertNull($impede(), 'she is on Projeto');
        foreach ([fn() => $this->s->relacoes->restringir($this->relacao($ana), 'Motivo', $this->rh, [], [$this->catalogo('projeto')]), fn() => $this->s->relacoes->naoElegivel($this->relacao($ana), 'Motivo', $this->rh)] as $avaliar) {
            $avaliar();
            $this->assertSame('A aprovação da seleção não vale mais. 1 pessoa(s) não podem ocupar o lugar que têm, pelo vínculo com uma equipe. Rode a seleção de novo e aprove.', $impede());
        }
        $this->s->relacoes->semImpedimento('ZZEXEMPLO', [$this->relacao($bia)], $this->rh);
        $this->linha('projeto', self::QUI);
        $this->selecionarEPublicar();
        $this->assertSame(['nao_elegivel', 'selecionado'], [$this->estado($ana), $this->estado($bia)]);
        $lida = $this->s->inscricoes->ler($this->campanha, $this->pessoaDe($ana))['candidaturas'][0];
        $this->assertSame(['nao_elegivel', RelacoesEquipe::TEXTO_PUBLICO], [$lida['estado'], $lida['explicacao']]);
    }

    // ------------------------------------------------- what is read of people

    /**
     * Everything we know about Ana ends up in the facts, and it is what was
     * true on the first day of the round, not today's.
     *
     *     rank          assessor, and juiz only from the day after it starts
     *     credential    ends the day before
     *     committee     nacional
     *     history       Projeto in 2098 (allocated) and in 2097 (she said so)
     *     days          Wednesday whole, Thursday from 14:00
     */
    public function testTheFacts(): void
    {
        $ana = $this->aprovada('Ana Teste', [self::QUA, [self::QUI . ' 14:00', self::SEX . ' 00:00']], 'assessor', [], ['preferencia' => ['final', 'projeto']]);
        $pessoa = $this->pessoaDe($ana);
        $f = $this->s->ficha;
        $f->darCargo($pessoa, $this->cargo('juiz'), '2099-03-19', 'Promoção', null);
        $f->darCredencial($pessoa, (int) $this->banco->valor("SELECT tipo_credencial_id FROM tipo_credencial WHERE programa_id = 'ZZEXEMPLO'"), '2099-01-01', '2099-03-17', null);
        $f->darAssento($pessoa, (int) $this->banco->valor("SELECT comite_id FROM comite WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'nacional'"), (int) $this->banco->valor("SELECT comite_funcao_id FROM comite_funcao WHERE codigo = 'membro'"), '2099-01-01', null, null);
        $projeto = (int) $this->banco->valor("SELECT atividade_catalogo_id FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'projeto'");
        $this->s->historico->registrar($pessoa, ['atividade_catalogo_id' => $projeto, 'certeza' => 'alocado', 'ano' => 2098, 'evento_texto' => 'Nacional 2098'], null);
        $this->s->historico->registrar($pessoa, ['atividade_catalogo_id' => $projeto, 'certeza' => 'declarado', 'ano' => 2097, 'evento_texto' => 'Nacional 2097'], null);
        $this->preparar(10, ['ajustes' => ['dias_escassos' => [self::QUI], 'certeza' => ['alocado', 'confirmado']]]);
        $this->linha('projeto', self::QUA);

        $fatos = array_column($this->s->selecoes->candidato($this->rodar(), $ana, $this->gerente)['fatos'], 'valor', 'codigo');

        $esperado = [
            'formado' => 1, 'anos_formado' => 9, 'ano_formatura' => 2090, 'situacao' => 'regular', 'cargo' => 'assessor', 'cargo_ordem' => 2, 'credencial_local' => 0, 'comite_nacional' => 1, 'comite_regional' => 0,
            'eventos' => 1, 'eventos_confirmados' => 0, 'novato' => 0, 'relatorios_designados' => 0, 'relatorios_em_dia' => 0, 'dias_disponiveis' => 2, 'dias_inteiros' => 1, 'dias_escassos' => 1, 'ficou_de_fora' => 0, 'pedido_do_chefe' => 0,
        ];
        ksort($esperado);
        $lidos = array_intersect_key($fatos, $esperado);
        ksort($lidos);
        $this->assertSame($esperado, $lidos);
        $dados = json_decode((string) $this->banco->valor('SELECT dados FROM voluntario_selecao_candidato'), true);
        $this->assertSame([$this->local('final') => 1, $this->local('projeto') => 2], $dados['preferencia']);
        $this->assertSame(1, $dados['experiencia'][$this->local('projeto')]);
        $this->assertStringNotContainsString('Ana Teste', json_encode($dados), 'no names in the copies');
    }

    /**
     * Two facts come from what people did at Baja, and must be the same as
     * the person reads on their own page: whether they are new, and at how
     * many events they worked.
     *
     *            on record                  number declared   "Nunca
     *                                       years ago         participei"
     *     Ana    -                          -                 ticked        new, 0 events
     *     Bia    1 event                    3                 ticked        not new, 3: the larger one
     *     Caio   4 events                   3                 ticked        not new, 4: the larger one
     *     Duda   1 event, but was absent    -                 ticked        not new to us, 0 events
     *     Eva    -                          -                 never asked   we don't know
     *
     * What we have on record comes before a tick that contradicts it. Eva
     * could not sign up like that today, because signing up asks. The system
     * does not guess: a rule about newcomers leaves her to a person, and she
     * gets no place kept for them.
     */
    public function testNewcomersAndHowManyEvents(): void
    {
        [$ana, $bia, $caio, $duda, $eva] = array_map(fn(string $n): int => $this->aprovada("$n Teste"), ['Ana', 'Bia', 'Caio', 'Duda', 'Eva']);
        $this->s->historicoProprio->nuncaParticipei($this->pessoaDe($eva), 'ZZEXEMPLO', false);
        foreach ([$bia, $caio] as $quem) {
            $this->banco->executar("INSERT INTO pessoa_participacoes (pessoa_id, programa_id, quantidade, declarado_em) VALUES (?, 'ZZEXEMPLO', 3, '2098-01-01')", [$this->pessoaDe($quem)]);
        }
        $trabalhou = fn(int $quem, int $ano, ?string $resultado = null): int => $this->s->historico->registrar(
            $this->pessoaDe($quem), ['atividade_catalogo_id' => $this->catalogo('projeto'), 'certeza' => 'alocado', 'ano' => $ano, 'evento_texto' => "Nacional $ano", 'resultado' => $resultado], null
        );
        $trabalhou($bia, 2098);
        array_map(static fn(int $ano): int => $trabalhou($caio, $ano), [2095, 2096, 2097, 2098]);
        $trabalhou($duda, 2098, 'ausente');
        $this->preparar(10, ['reserva_novatos' => 50]);
        $this->linha('projeto', self::QUA, 5);

        $selecao = $this->rodar();
        $fatos = fn(int $quem): array => array_column($this->s->selecoes->candidato($selecao, $quem, $this->gerente)['fatos'], 'valor', 'codigo');
        foreach ([[$ana, 1, 0], [$bia, 0, 3], [$caio, 0, 4], [$duda, 0, 0], [$eva, null, 0]] as [$quem, $novato, $eventos]) {
            $f = $fatos($quem);
            $this->assertSame([$novato, $eventos], [$f['novato'], $f['eventos']], $this->s->pessoas->nome($this->pessoaDe($quem)));
            $pagina = $this->s->historicoProprio->ler($this->pessoaDe($quem), 'ZZEXEMPLO');
            $this->assertSame([$pagina['novato'], $pagina['eventos']], [$f['novato'] === 1, $f['eventos']], 'The page of the person says the same.');
        }
        $this->assertStringContainsString('vagas reservadas a novatos', $this->motivo($selecao, $ana));
        $this->assertStringNotContainsString('vagas reservadas a novatos', $this->motivo($selecao, $eva));

        $this->regras(['prioridades' => [['nome' => 'Novatos', 'formula' => '$novato']]]);
        $this->assertSame(['selecionado', 'decidir'], $this->de($this->rodar(), [$ana, $eva]));
    }

    /**
     * Ana corrects her CPF on her own page, and Bia typed the same one. Nobody
     * checked whose it is, so the selection takes both. Then HR checks it with
     * Bia. Ana is asked for hers again, and the selection does not wait for
     * that. She types the same one: now HR has to look at it first. The page
     * tells her nothing. In the end she writes her own, and the selection
     * takes her.
     */
    public function testACpfTypedInTheProfile(): void
    {
        $cpf = self::cpf('123123123');
        [$ana, $bia] = [$this->aprovada('Ana Teste'), $this->aprovada('Bia Teste')];
        $this->salvarCartao($this->pessoaDe($bia), 'identificacao', ['cpf' => $cpf]);
        $this->salvarCartao($this->pessoaDe($ana), 'identificacao', ['cpf' => $cpf]);
        $this->preparar();
        $this->linha('projeto', self::QUA, 5);
        $this->assertSame(['selecionado', 'selecionado'], $this->de($this->rodar(), [$ana, $bia]));
        $this->s->cpf->conferirIdentidade($this->pessoaDe($bia), 'gov.br', $this->rh->getUserId());
        $this->assertSame(['selecionado', 'selecionado'], $this->de($this->rodar(), [$ana, $bia]));

        $this->salvarCartao($this->pessoaDe($ana), 'identificacao', ['cpf' => $cpf]);
        $selecao = $this->rodar();
        $this->assertSame(['decidir', 'selecionado'], $this->de($selecao, [$ana, $bia]));
        $this->assertSame('O CPF que a pessoa informou já foi conferido com outra.', $this->motivo($selecao, $ana));

        // It was a typing mistake: she writes her own.
        $this->salvarCartao($this->pessoaDe($ana), 'identificacao', ['cpf' => self::cpf('321321321')]);
        $this->assertSame(['selecionado', 'selecionado'], $this->de($this->rodar(), [$ana, $bia]));
    }

    /**
     * Last year's rounds, as imported: how the reports went, and who signed
     * up to the competition and got no place.
     *
     *     Ana    report on time, had a place
     *     Bia    report late, no place
     *     Caio   report with no result yet, did not sign up
     */
    public function testReportsAndLeftOutLastTime(): void
    {
        [$ana, $bia, $caio] = [$this->aprovada('Ana Teste'), $this->aprovada('Bia Teste'), $this->aprovada('Caio Teste')];
        $relatorio = $this->s->rodadas->idDaRodada('exemplo-2098', 'relatorio-1');
        $presencial = $this->s->rodadas->idDaRodada('exemplo-2098', 'presencial');
        foreach ([[$ana, $relatorio, 'entregue'], [$bia, $relatorio, 'entregue_atrasado'], [$caio, $relatorio, 'selecionado'], [$ana, $presencial, 'presente'], [$bia, $presencial, 'nao_selecionado']] as [$quem, $rodada, $estado]) {
            $this->s->candidaturas->importar($this->pessoaDe($quem), $rodada, EstadoCandidatura::from($estado), null);
        }
        $this->preparar(10, ['ajustes' => ['rodada_anterior' => 'exemplo-2098/presencial', 'rodadas_de_relatorio' => ['exemplo-2098/relatorio-1']]]);
        $this->linha('projeto', self::QUA);
        $selecao = $this->rodar();
        $lidos = [];
        foreach ([$ana, $bia, $caio] as $c) {
            $f = array_column($this->s->selecoes->candidato($selecao, $c, $this->rh)['fatos'], 'valor', 'codigo');
            $lidos[] = [$f['relatorios_designados'], $f['relatorios_no_prazo'], $f['relatorios_em_dia'], $f['ficou_de_fora']];
        }
        $this->assertSame([[1, 1, 1, 0], [1, 0, 0, 1], [1, 0, null, 0]], $lidos);
    }

    /** Ana has two records, and signed up with each. HR joins them. She is one candidate, with what is on both. */
    public function testJoinedRecordsAreOnePerson(): void
    {
        $uma = $this->aprovada('Ana Teste');
        $outra = $this->aprovada('Ana Testes', null, 'juiz');
        $this->preparar();
        $this->linha('projeto', self::QUA, 5);
        $this->assertCount(2, $this->resultados($this->rodar()));
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$this->pessoaDe($uma), $this->pessoaDe($outra)]);
        $selecao = $this->rodar();
        $this->assertCount(1, $this->resultados($selecao));
        $this->assertSame(1, $this->s->selecoes->candidatos($selecao, [], $this->rh)->total);
    }

    /** Who left, whom HR refused and who never sent the form are not candidates. */
    public function testWhoIsNotACandidate(): void
    {
        [$ana, $bia, $caio] = [$this->aprovada('Ana Teste'), $this->aprovada('Bia Teste'), $this->aprovada('Caio Teste')];
        $this->s->inscricoes->desistir($bia, $this->pessoaDe($bia));
        $this->s->candidatos->decidir($caio, EstadoCandidatura::RECUSADO, 'Brigou na última vez', $this->rh);
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $this->assertSame([$ana], array_keys($this->resultados($this->rodar())));
    }

    // ----------------------------------------------------- the stored copies

    /**
     * Bia sits in the national committee, and her rank is Assessor Técnico.
     * The lists show "Comitê". But the line asks for a Juiz, and the
     * committee is not a rank: the place goes to Ana, who is one. HR may still
     * write a rule about the committee, with comite_nacional.
     */
    public function testComiteNeverCountsAsARank(): void
    {
        [$ana, $bia] = [$this->aprovada('Ana Teste', cargo: 'juiz'), $this->aprovada('Bia Teste')];
        $c = $this->s->cadastros;
        $this->s->ficha->darAssento($this->pessoaDe($bia), $c->idDoCodigo('comite', 'ZZEXEMPLO', 'nacional'), $c->idDoCodigo('comite_funcao', null, 'membro'), '2099-01-01', null, null);
        $this->preparar();
        $deJuiz = $this->linha('final', self::QUI, 2, ['cargo_id' => $this->cargo('juiz')]);
        $selecao = $this->rodar();
        $lista = array_column($this->s->selecoes->candidatos($selecao, [], $this->rh)->itens, null, 'candidatura_id');
        $this->assertSame([['codigo' => 'juiz', 'nome' => 'Juiz'], 'Juiz', 'selecionado'], [$lista[$ana]['papel'], $lista[$ana]['cargo'], $lista[$ana]['resultado']]);
        $this->assertSame([['codigo' => 'comite', 'nome' => 'Comitê'], 'Assessor Técnico', 'lista_de_espera'], [$lista[$bia]['papel'], $lista[$bia]['cargo'], $lista[$bia]['resultado']]);
        $this->assertSame(1, array_column($this->s->selecoes->candidato($selecao, $bia, $this->rh)['fatos'], 'valor', 'codigo')['comite_nacional']);

        $this->selecionarEPublicar();
        $this->assertSame(0, $this->s->candidatos->quemCabe($deJuiz, $this->rh)->total);
        $livre = $this->linha('projeto', self::SEX);
        [$cabe] = $this->s->candidatos->quemCabe($livre, $this->rh)->itens;
        $this->assertSame([$bia, 'comite', 'Assessor Técnico'], [$cabe['candidatura_id'], $cabe['papel']['codigo'], $cabe['cargo']]);
        $this->s->candidatos->chamar($bia, [$livre], 'Teste', $this->rh);
        [$la] = $this->s->candidatos->daAtividade($this->local('projeto'), $this->rh)->itens;
        $this->assertSame(['comite', 'Assessor Técnico'], [$la['papel']['codigo'], $la['cargo']]);
        $this->assertArrayNotHasKey('pessoa_id', $la, 'Who leads an activity gets no more than before.');
    }

    /**
     * Ten people for three places, everything else equal: the draw decides.
     * The same seed gives the same three. The run can be done again later,
     * after people changed their answers, because it kept copies.
     */
    public function testTheSameSeedGivesTheSameResult(): void
    {
        $todos = array_map(fn(string $letra) => $this->aprovada("Pessoa $letra"), range('A', 'J'));
        $this->preparar();
        $this->linha('projeto', self::QUA, 3);
        $primeira = $this->rodar('abc');
        $this->assertSame(['lista_de_espera' => 7, 'selecionado' => 3], (static function (array $n) {
            ksort($n);
            return $n;
        })(array_count_values($this->resultados($primeira))));
        $this->assertSame($this->resultados($primeira), $this->resultados($this->rodar('abc')));
        $sorteios = array_map(fn(int $i) => json_encode($this->resultados($this->rodar("outra-$i"))), range(1, 5));
        $this->assertGreaterThan(1, count(array_unique($sorteios)), 'another seed is another draw');

        $this->inscrever($this->pessoaDe($todos[0]), ['quando' => self::quando([self::SAB])]);
        $this->assertTrue($this->s->selecoes->reproduz($primeira, $this->gerente));
        $this->banco->executar('DELETE FROM voluntario_selecao_candidato WHERE selecao_id = ? AND resultado = ? LIMIT 1', [$primeira, 'selecionado']);
        $this->assertFalse($this->s->selecoes->reproduz($primeira, $this->gerente));
    }

    /** Running decides nothing: the states, the places and the queue of e-mails are the same as before. */
    public function testRunningChangesNothingForAnybody(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $antes = [$this->estado($ana), $this->quantas('voluntario_email'), $this->quantas('voluntario_candidatura_mudanca')];
        $this->rodar();
        $this->assertSame($antes, [$this->estado($ana), $this->quantas('voluntario_email'), $this->quantas('voluntario_candidatura_mudanca')]);
        $this->assertSame([], $this->lugares($ana));
    }

    // --------------------------------------------------------- disagreeing

    /** One place. The draw gave it to one of them, HR gives it to the other, and is told whose place that was. Undoing gives it back. */
    public function testGivingThePlaceToSomebodyElse(): void
    {
        [$ana, $bia] = [$this->aprovada('Ana Teste'), $this->aprovada('Bia Teste')];
        $this->preparar(1);
        $this->linha('projeto', self::QUA);
        $selecao = $this->rodar();
        $dentro = array_search('selecionado', $this->resultados($selecao), true);
        $fora = $dentro === $ana ? $bia : $ana;

        $mudaram = $this->s->selecoes->mudar($selecao, [$fora], 'selecionar', 'É quem conhece a pista', $this->rh);

        $this->assertEqualsCanonicalizing([[$fora, 'lista_de_espera', 'selecionado'], [$dentro, 'selecionado', 'lista_de_espera']], array_map(static fn(array $m) => [$m['candidatura_id'], $m['de'], $m['para']], $mudaram));
        $this->assertStringContainsString('É quem conhece a pista', $this->motivo($selecao, $fora));
        [$linha] = $this->s->selecoes->candidatos($selecao, ['alterado' => 'sim'], $this->rh)->itens;
        $this->assertSame([$fora, 'selecionar', 'zzrbac_rh'], [$linha['candidatura_id'], $linha['alteracao']['decisao'], $linha['alteracao']['quem']]);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->selecoes->mudar($selecao, [$dentro], 'selecionar', 'Também', $this->rh), 'two people, one place');
        $this->assertSame('lista_de_espera', $this->resultados($selecao)[$dentro], 'the refused change left nothing behind');

        $this->s->selecoes->desfazer($selecao, $fora, $this->rh);
        $this->assertSame(['selecionado', 'lista_de_espera'], $this->de($selecao, [$dentro, $fora]));
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->selecoes->desfazer($selecao, $fora, $this->rh));
    }

    /** Without a reason, about nobody, or "not eligible" by a rule that people cannot read: refused. */
    public function testDecisionsThatMakeNoSense(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $this->preparar(10, ['elegibilidade' => [['tipo' => 'formula', 'nome' => 'Situação', 'formula' => "\$situacao != 'suspenso'", 'texto_publico' => null]]]);
        $this->linha('projeto', self::QUA);
        $s = $this->s->selecoes;
        $selecao = $this->rodar();
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $s->mudar($selecao, [$ana], 'espera', '  ', $this->rh));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $s->mudar($selecao, [], 'espera', 'x', $this->rh));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $s->mudar($selecao, [$ana], 'recusar', 'x', $this->rh));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $s->mudar($selecao, [$ana], 'nao_elegivel', 'x', $this->rh));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $s->mudar($selecao, [$ana], 'nao_elegivel', 'x', $this->rh, 1), 'the rule has no public text');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $s->mudar($selecao, [$ana], 'nao_elegivel', 'x', $this->rh, 2), 'no such rule');
        $this->recusa(Recusado::NAO_EXISTE, fn() => $s->mudar($selecao, [$ana, 999999999], 'espera', 'x', $this->rh));
        $this->assertSame(0, $this->quantas('voluntario_selecao_alteracao'));
    }

    /**
     * What HR decided comes along to the next run. Except "not eligible" by
     * a rule that is not there any more: then nothing keeps Ana out.
     */
    public function testDecisionsComeAlong(): void
    {
        [$ana, $bia] = [$this->aprovada('Ana Teste'), $this->aprovada('Bia Teste')];
        $regra = ['tipo' => 'formado_ha', 'anos' => 2, 'texto_publico' => 'Quem se formou há menos de 2 anos não participa.'];
        $this->preparar(10, ['elegibilidade' => [$regra]]);
        $this->linha('projeto', self::QUA, 5);
        $selecao = $this->rodar();
        $this->s->selecoes->mudar($selecao, [$ana], 'nao_elegivel', 'O ano está errado, ela confirmou', $this->rh, 1);
        $this->s->selecoes->mudar($selecao, [$bia], 'espera', 'Pediu para ficar de reserva', $this->rh);
        $this->regras(['elegibilidade' => [['anos' => 1] + $regra, $regra]]);
        $this->assertSame(['nao_elegivel', 'lista_de_espera'], $this->de($this->rodar(), [$ana, $bia]), 'the rule is the second one now');
        $this->regras([]);
        $this->assertSame(['selecionado', 'lista_de_espera'], $this->de($this->rodar(), [$ana, $bia]));
    }

    // ------------------------------------------------------------ approving

    /** Approving puts everybody in their state and on their line. A later run, approved, replaces it. */
    public function testApprovingTakesEffect(): void
    {
        [$ana, $bia] = [$this->aprovada('Ana Teste', [self::QUA]), $this->aprovada('Bia Teste', [self::QUI])];
        $this->preparar();
        $quarta = $this->linha('projeto', self::QUA);
        $selecao = $this->rodar();
        $this->assertTrue($this->aprovarSelecao($selecao, $this->rh));
        $this->assertSame(['selecionado', 'lista_de_espera', [$quarta], []], [$this->estado($ana), $this->estado($bia), $this->lugares($ana), $this->lugares($bia)]);
        $this->assertSame('inscrito', $this->s->inscricoes->ler($this->campanha, $this->pessoaDe($ana))['candidaturas'][0]['estado'], 'she reads nothing yet');
        $this->recusa(Recusado::ESTADO, fn() => $this->s->selecoes->mudar($selecao, [$bia], 'selecionar', 'x', $this->rh), 'approved: run another');

        $this->s->demandas->salvar($this->rodada, null, ['atividades' => [$this->local('final')], 'dia' => self::QUI, 'quantidade' => 1], $this->rh);
        $segunda = $this->rodar();
        $this->s->selecoes->mudar($segunda, [$ana], 'espera', 'Machucou o pé', $this->rh);
        $this->assertTrue($this->aprovarSelecao($segunda, $this->rh));
        $this->assertSame(['lista_de_espera', 'selecionado', []], [$this->estado($ana), $this->estado($bia), $this->lugares($ana)]);
        $this->assertCount(1, $this->lugares($bia));
        $this->assertSame(['aprovada', 'substituida'], array_column($this->s->selecoes->daRodada($this->rodada, $this->rh), 'estado'));
    }

    /** The round asks for two people. The same person twice is one. A change in between, and the first approval no longer counts. */
    public function testTwoPeopleApprove(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $this->s->ajustes->mudarAprovacoes($this->rodada, 2, $this->rh);
        $outra = $this->usuarioCom('rh2', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $selecao = $this->rodar();
        $vale = fn() => array_column($this->s->selecoes->ler($selecao, $this->rh)['aprovacoes'], 'vale', 'quem');

        $this->assertFalse($this->aprovarSelecao($selecao, $this->rh));
        $this->recusa(Recusado::EM_USO, fn() => $this->aprovarSelecao($selecao, $this->rh));
        $this->assertSame(['zzrbac_rh' => true], $vale());
        $this->s->selecoes->mudar($selecao, [$ana], 'espera', 'Mudei de ideia', $outra);
        $this->assertSame(['zzrbac_rh' => false], $vale());
        $this->assertFalse($this->aprovarSelecao($selecao, $outra), 'only this one counts');
        $this->assertSame('inscrito', $this->estado($ana));
        $this->assertTrue($this->aprovarSelecao($selecao, $this->rh));
        $this->assertSame('lista_de_espera', $this->estado($ana));
    }

    /**
     * Two people of HR have the same page open. One puts Ana on the waitlist,
     * and a second later the other clicks "Aprovar", still seeing Ana with a
     * place. It is refused: the page sends which result it was showing.
     */
    public function testApprovingWhatAColleagueJustChanged(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $selecao = $this->rodar();
        $naTela = $this->s->selecoes->ler($selecao, $this->rh)['impressao'];
        $this->s->selecoes->mudar($selecao, [$ana], 'espera', 'Machucou o pé', $this->rh);
        foreach ([$naTela, ''] as $velha) {
            $this->recusa(Recusado::DESATUALIZADO, fn() => $this->s->selecoes->aprovar($selecao, $this->rh, $velha));
        }
        $this->assertSame([0, 'inscrito'], [$this->quantas('voluntario_selecao_aprovacao'), $this->estado($ana)]);
        $this->s->selecoes->desfazer($selecao, $ana, $this->rh);
        $this->assertTrue($this->s->selecoes->aprovar($selecao, $this->rh, $naTela), 'taken back: it is the same result again');
    }

    /**
     * THE HOURS OF THE NORMAL DAY CHANGE BETWEEN TWO APPROVALS. The first
     * person approved places from 08:00 to 18:00. With 07:00 it is another
     * selection: the second cannot approve it, and the first approval does
     * not count any more.
     */
    public function testTheHoursChangeBetweenTwoApprovals(): void
    {
        $this->aprovada('Ana Teste');
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $this->s->ajustes->mudarAprovacoes($this->rodada, 2, $this->rh);
        $outra = $this->usuarioCom('rh2', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $selecao = $this->rodar();
        $this->assertFalse($this->aprovarSelecao($selecao, $this->rh));

        $this->s->ajustes->mudarHoras($this->rodada, '07:00', '18:00', $this->gerente);

        $this->assertStringContainsString('As horas do dia normal mudaram.', $this->recusa(Recusado::ESTADO, fn() => $this->aprovarSelecao($selecao, $outra))->getMessage());
        $lida = $this->s->selecoes->ler($selecao, $this->rh);
        $this->assertSame([[false], 'As horas do dia normal mudaram.'], [array_column($lida['aprovacoes'], 'vale'), $lida['desatualizada'][0]]);
        $this->s->ajustes->mudarHoras($this->rodada, '08:00', '18:00', $this->gerente);
        $this->assertTrue($this->aprovarSelecao($selecao, $outra), 'back to what the first person approved');
    }

    /** THE HOURS CHANGE AFTER THE APPROVAL, BEFORE PUBLISHING. The round cannot be published until a new selection is approved. */
    public function testTheHoursChangeBeforePublishing(): void
    {
        $ana = $this->aprovada('Ana Teste', [[self::QUA . ' 08:00', self::QUA . ' 18:00']]);
        $bia = $this->aprovada('Bia Teste');
        $this->preparar(1);
        $this->linha('projeto', self::QUA);
        $selecao = $this->rodar();
        $this->s->selecoes->mudar($selecao, [$ana], 'selecionar', 'Combinado', $this->rh);
        $this->s->selecoes->desfazer($selecao, $ana, $this->rh);
        $this->assertTrue($this->aprovarSelecao($selecao, $this->rh));

        $this->s->ajustes->mudarHoras($this->rodada, '07:00', '18:00', $this->gerente);

        $recusa = $this->recusa(Recusado::ESTADO, fn() => $this->s->publicacao->publicar($this->rodada, $this->rh));
        $this->assertStringContainsString('A aprovação da seleção não vale mais. As horas do dia normal mudaram.', $recusa->getMessage());
        $this->assertSame($recusa->getMessage(), $this->s->publicacao->previa($this->rodada, $this->gerente)['impede']);
        $this->selecionarEPublicar();
        $this->assertSame(['lista_de_espera', 'selecionado'], [$this->estado($ana), $this->estado($bia)], 'Ana cannot come at 07:00');
    }

    /** Everything else the selection read. Each change, one at a time, on a run nobody approved yet. */
    public function testWhatElseUndoesARun(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $this->preparar();
        $linha = $this->linha('projeto', self::QUA);
        $dados = ['atividades' => [$this->local('projeto')], 'dia' => self::QUA, 'quantidade' => 1];
        foreach ([
            'O limite de pessoas mudou.' => fn() => $this->s->ajustes->mudarLimite($this->rodada, 11, $this->rh),
            'A demanda mudou.' => fn() => $this->s->demandas->salvar($this->rodada, $linha, ['quantidade' => 2] + $dados, $this->rh),
            'As regras mudaram.' => fn() => $this->regras(['reserva_novatos' => 50]),
            '1 pessoa(s) se inscreveram depois.' => fn() => $this->aprovada('Bia Teste'),
            'O que sabemos de 1 pessoa(s) mudou.' => fn() => $this->inscrever($this->pessoaDe($ana), ['quando' => self::quando([self::QUA])]),
        ] as $dito => $mudar) {
            $selecao = $this->rodar();
            $this->assertSame([], $this->desatualizada($selecao));
            $mudar();
            $this->assertSame([$dito], $this->desatualizada($selecao));
            $this->recusa(Recusado::ESTADO, fn() => $this->aprovarSelecao($selecao, $this->rh));
        }
        $selecao = $this->rodar();
        $this->s->demandas->salvar($this->rodada, $linha, ['quantidade' => 2, 'nota' => 'só um lembrete'] + $dados, $this->rh);
        $this->banco->executar("UPDATE atividade_catalogo SET nome = 'Projeto mecânico' WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'projeto'");
        $this->assertSame([], $this->desatualizada($selecao), 'a note and a name decide nothing');
        $velha = $selecao;
        $this->rodar();
        $this->recusa(Recusado::ESTADO, fn() => $this->aprovarSelecao($velha, $this->rh), 'another run took its place');
    }

    /** HR tried a draft and discarded it. That run says so, and the next one uses the published rules again. */
    public function testARunWithADiscardedDraft(): void
    {
        $this->aprovada('Ana Teste');
        $this->preparar(10, ['reserva_novatos' => 10]);
        $this->linha('projeto', self::QUA);
        $rascunho = $this->regras(['reserva_novatos' => 50], publicar: false);
        $selecao = $this->rodar();
        $this->assertSame(2, $this->s->selecoes->ler($selecao, $this->rh)['regra_versao']);
        $this->s->regras->descartar($rascunho, $this->gerente);
        $this->assertSame(['As regras mudaram.'], $this->desatualizada($selecao));
        $nova = $this->rodar();
        $this->assertSame([1, true, []], [$this->s->selecoes->ler($nova, $this->rh)['regra_versao'], $this->s->selecoes->ler($nova, $this->rh)['regra_publicada'], $this->desatualizada($nova)]);
        $this->assertTrue($this->aprovarSelecao($nova, $this->rh));
    }

    /** Rules still in draft may be tried, not approved. */
    public function testDraftRules(): void
    {
        $this->aprovada('Ana Teste');
        $this->preparar(10, [], publicar: false);
        $this->linha('projeto', self::QUA);
        $selecao = $this->rodar();
        $this->assertFalse($this->s->selecoes->ler($selecao, $this->rh)['regra_publicada']);
        $this->assertStringContainsString('rascunho', $this->recusa(Recusado::ESTADO, fn() => $this->aprovarSelecao($selecao, $this->rh))->getMessage());
        $this->s->regras->publicar($this->s->regras->maisNova($this->rodada)['versao_id'], $this->rh);
        $this->assertTrue($this->aprovarSelecao($selecao, $this->rh));
    }

    /** Managing is enough to run and look. Deciding and approving is for who has voluntario.approve. Others do not know that the run exists. */
    public function testWhoMayDoWhat(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $this->preparar();
        $this->linha('projeto', self::QUA);
        $selecao = $this->rodar();
        $s = $this->s->selecoes;
        $this->assertSame('zzrbac_gerente', $s->ler($selecao, $this->gerente)['por']);
        $lider = $this->usuarioCom('lider', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        $outro = $this->usuarioCom('outro', 'volunteer_hr', ScopeNode::programa('AERO'));
        $s = $this->s->selecoes;
        foreach ([$this->gerente, $lider, $outro] as $usuario) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $s->mudar($selecao, [$ana], 'espera', 'x', $usuario));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $s->desfazer($selecao, $ana, $usuario));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $s->aprovar($selecao, $usuario, ''));
        }
        foreach ([$lider, $outro] as $usuario) {
            $naoExiste = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $s->ler(999999999, $usuario))->getMessage();
            foreach ([fn() => $s->ler($selecao, $usuario), fn() => $s->candidatos($selecao, [], $usuario), fn() => $s->candidato($selecao, $ana, $usuario), fn() => $s->rodar($this->rodada, $usuario), fn() => $s->reproduz($selecao, $usuario)] as $tentar) {
                $this->assertSame($naoExiste, $this->recusa(Recusado::SEM_PERMISSAO, $tentar)->getMessage());
            }
        }
    }

    // ------------------------------------------------------------- the lists

    /** The filters of the page, on three people: Ana on Tenda 1 on Wednesday, Bia on Final on Thursday, Caio waiting. */
    public function testTheFilters(): void
    {
        [$ana, $bia, $caio] = [$this->aprovada('Ana Teste', [self::QUA]), $this->aprovada('Bia Teste', [self::QUI]), $this->aprovada('Caio Teste', [self::SEX])];
        $this->preparar(10, ['prioridades' => [['nome' => 'Quinta', 'formula' => '$dias_escassos >= 1']], 'ajustes' => ['dias_escassos' => [self::QUI]]]);
        $this->linha('seguranca-1', self::QUA);
        $this->linha('final', self::QUI);
        $selecao = $this->rodar();
        $ver = fn(array $filtros) => array_column($this->s->selecoes->candidatos($selecao, $filtros, $this->gerente)->itens, 'candidatura_id');
        $this->assertSame([$bia, $ana, $caio], $ver([]), 'the selected in order, then the waitlist');
        foreach ([
            [['resultado' => 'lista_de_espera'], [$caio]], [['texto' => 'bia'], [$bia]], [['faixa' => '1'], [$bia]], [['faixa' => 'sem'], [$ana, $caio]], [['dia' => self::QUA], [$ana]],
            [['atividade' => (string) $this->local('seguranca')], [$ana]], [['atividade' => (string) $this->local('projeto')], []], [['alterado' => 'sim'], []], [['reservado' => 'sim'], []], [['texto' => ' '], [$bia, $ana, $caio]],
        ] as [$filtros, $quem]) {
            $this->assertSame($quem, $ver($filtros), json_encode($filtros));
        }
        foreach ([['resultado' => 'x'], ['faixa' => 'um'], ['dia' => '2099-02-30'], ['atividade' => '1 OR 1'], ['nada' => 'x'], ['alterado' => 'nao']] as $errado) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $ver($errado));
        }
        // Bia got the Thursday, Ana the Wednesday before it, and Caio nothing: he is last both ways.
        foreach (['nome' => [$ana, $bia, $caio], '-nome' => [$caio, $bia, $ana], 'resultado' => [$bia, $ana, $caio], '-resultado' => [$caio, $ana, $bia], 'lugar' => [$ana, $bia, $caio], '-lugar' => [$bia, $ana, $caio]] as $ordem => $quem) {
            $this->assertSame($quem, array_column($this->s->selecoes->candidatos($selecao, [], $this->gerente, ordem: $ordem)->itens, 'candidatura_id'), $ordem);
        }
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->selecoes->candidatos($selecao, [], $this->gerente, ordem: 'nome, 1'));
        $item = $this->s->selecoes->candidatos($selecao, ['texto' => 'bia'], $this->gerente)->itens[0];
        $this->assertSame(['Quinta', 'Assessor Técnico', 1], [$item['faixa']['nome'], $item['cargo'], count($item['lugares'])]);
    }

    /**
     * An event of real size: 300 people, and 160 places on each of the four
     * days. It runs, is approved and published in seconds, everybody gets one
     * result and one reason, the lines are full, and the number of queries is
     * never higher than for one person.
     */
    public function testAnEventOfRealSize(): void
    {
        $this->aprovada('Ana Teste');
        $this->preparar(160);
        foreach ([self::QUA, self::QUI, self::SEX, self::SAB] as $dia) {
            foreach (['seguranca' => 60, 'projeto' => 70, 'final' => 30] as $atividade => $quantas) {
                $this->linha($atividade, $dia, $quantas);
            }
        }
        $consultas = function (callable $acao): int {
            $ler = fn() => (int) $this->banco->linha("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
            $antes = $ler();
            $acao();
            return $ler() - $antes;
        };
        $medir = fn() => [
            $consultas(function (): void {
                $this->rodar();
            }),
            $consultas(fn() => $this->s->selecoes->ler((int) $this->banco->valor('SELECT MAX(selecao_id) FROM voluntario_selecao'), $this->gerente)),
            $consultas(fn() => $this->s->candidatos->vagas($this->rodada, $this->gerente)),
        ];
        $this->rodar();
        $uma = $medir();
        $this->multidao(299);
        $comeco = hrtime(true);
        // Never more queries because there are more people. There may be one fewer: with only Ana, places are empty, and the page reads who could fill them.
        foreach ($medir() as $i => $quantas) {
            $this->assertLessThanOrEqual($uma[$i], $quantas);
        }
        $selecao = $this->selecionarEPublicar();
        $this->assertLessThan(20, (hrtime(true) - $comeco) / 1e9);

        $lida = $this->s->selecoes->ler($selecao, $this->rh);
        $this->assertSame([['selecionado' => 160, 'lista_de_espera' => 140, 'nao_elegivel' => 0, 'decidir' => 0], []], [$lida['contagem'], $lida['faltas']]);
        $this->assertSame([640, 160, 0], [$this->quantas('voluntario_alocacao', 'encerrada_em IS NULL'), $this->quantas('voluntario_candidatura', "estado = 'selecionado'"), $this->quantas('voluntario_selecao_candidato', "motivo = ''")]);
        $this->assertSame(0, $this->quantas('(SELECT a.candidatura_id, d.dia FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE a.encerrada_em IS NULL GROUP BY 1, 2 HAVING COUNT(*) > 1) t'), 'one line a day');
        $pagina = $this->s->selecoes->candidatos($selecao, [], $this->rh, 6);
        $this->assertSame([300, 6, 50], [$pagina->total, $pagina->paginas(), count($pagina->itens)]);
        $this->assertSame(300, $this->quantas('voluntario_email', "chave LIKE 'resultado:%'"));
    }

    /** Many approved people who can come every day, written straight into the tables: signing each one up would take minutes. */
    private function multidao(int $quantas): void
    {
        $agora = self::ABERTA;
        $cargo = $this->cargo('assessor');
        $this->banco->transacao(function () use ($quantas, $agora, $cargo): void {
            for ($i = 1; $i <= $quantas; $i++) {
                $p = $this->pessoa("Multidao $i");
                $this->banco->inserir('pessoa_email', ['pessoa_id' => $p, 'email' => "multidao$i@exemplo.invalid", 'principal' => 1, 'criado_em' => $agora]);
                $this->banco->inserir('pessoa_cargo', ['pessoa_id' => $p, 'cargo_id' => $cargo, 'inicio' => '2099-01-01', 'motivo' => 'Teste', 'criado_em' => $agora]);
                $this->banco->inserir('pessoa_formacao', ['pessoa_id' => $p, 'nivel' => 'graduacao', 'ano_conclusao' => 2090, 'concluida' => 1]);
                $this->banco->inserir('voluntario_cadastro', ['pessoa_id' => $p, 'programa_id' => 'ZZEXEMPLO', 'estado' => 'aprovado', 'origem' => 'pessoa', 'enviado_em' => $agora, 'criado_em' => $agora]);
                $inscricao = $this->banco->inserir('voluntario_inscricao', ['campanha_id' => $this->campanha, 'pessoa_id' => $p, 'estado' => 'enviada', 'origem' => 'pessoa', 'enviada_em' => $agora, 'criado_em' => $agora]);
                $c = $this->banco->inserir('voluntario_candidatura', ['inscricao_id' => $inscricao, 'rodada_id' => $this->rodada, 'estado' => 'inscrito', 'criado_em' => $agora]);
                $this->banco->inserir('voluntario_disponibilidade', ['candidatura_id' => $c, 'inicio' => self::QUA . ' 00:00:00', 'fim' => '2099-03-22 00:00:00']);
            }
        });
    }
}
