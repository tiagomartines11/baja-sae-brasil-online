<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Retencao;
use PHPUnit\Framework\Attributes\Group;

/**
 * Saying already at the sign-up what one cannot eat (BAJAAPP-141).
 *
 * WHY IT MATTERS
 *
 * What somebody cannot eat is health data. Most people who sign up get no
 * place, and nobody at the event will ever cook for them. So their answer
 * must be read by nobody, and must not stay.
 *
 * For those who do get a place, the danger is the opposite: an answer that is
 * lost on the way, or that nobody sees because it was not confirmed, is
 * somebody served what makes them ill.
 *
 * THE EVENT. Sign-up is open from 8 to 20 January 2099. The competition goes
 * from 18 to 21 March, and asks everybody with a place what they eat. The
 * sign-up form asks the same, and there it may be left blank.
 */
#[Group('voluntarios')]
final class AlimentacaoNaInscricaoTest extends InscricaoDbTestCase
{
    private const DEPOIS_DO_ULTIMO_DIA = '2099-03-22 03:00:00';

    private User $cozinha;
    private User $rh;

    protected function setUp(): void
    {
        parent::setUp();
        $dados = self::exemplo('inscricao.json');
        $formularios = array_column($dados['formularios'], null, 'codigo');
        $formularios['inscricao']['secoes'][] = $formularios['alimentacao']['secoes'][0]; // The same questions, with the same codes.
        $dados['formularios'] = array_values($formularios);
        $dados['campanhas'][0]['rodadas'][] = ['codigo' => 'relatorios', 'nome' => 'Relatórios', 'conclusao' => 'entrega', 'inicio' => '2099-02-01', 'fim' => '2099-02-10', 'estado' => 'aberta'];
        $this->carregar($dados);
        $programa = ScopeNode::programa('ZZEXEMPLO');
        $this->cozinha = $this->usuarioCom('cozinha', 'volunteer_sensitive_reader', $programa);
        $this->rh = $this->usuarioCom('rh', 'volunteer_hr', $programa);
    }

    private static function come(string ...$opcoes): array
    {
        return ['restricao' => ['valor' => $opcoes, 'consentimento' => true]];
    }

    /** Signs up to the competition, having said what they eat. @return int the candidacy to it */
    private function inscrita(string $nome, array $alimentacao, array $rodadas = ['presencial']): int
    {
        $this->inscrever($pessoa = $this->novata($nome), $alimentacao + ['rodadas' => $rodadas]);
        return $this->em('presencial', $pessoa);
    }

    private function em(string $rodada, int $pessoa): int
    {
        return (int) array_column($this->s->inscricoes->ler($this->campanha, $pessoa)['candidaturas'], 'candidatura_id', 'codigo')[$rodada];
    }

    private function pessoaDe(int $candidatura): int
    {
        return (int) $this->banco->valor('SELECT i.pessoa_id FROM voluntario_candidatura JOIN voluntario_inscricao i USING (inscricao_id) WHERE candidatura_id = ?', [$candidatura]);
    }

    private function passar(int $candidatura, EstadoCandidatura ...$estados): void
    {
        foreach ($estados as $estado) {
            $this->s->candidaturas->mudar($candidatura, $estado, 'selecao');
        }
    }

    private function selecionar(int $candidatura): void
    {
        $this->passar($candidatura, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::SELECIONADO);
    }

    private function esperar(int $candidatura): void
    {
        $this->passar($candidatura, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::LISTA_DE_ESPERA);
    }

    /** How many answers about food this person has in the database. A form always has two questions. */
    private function guardadas(int $candidatura): int
    {
        return (int) $this->banco->valor('SELECT COUNT(*) FROM voluntario_resposta_sigilosa JOIN voluntario_envio USING (envio_id) JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id = ?', [$this->pessoaDe($candidatura)]);
    }

    /** What the kitchen reads about this person, and whether it is confirmed; null: refused, by both ways of asking. HR's page says beforehand whether there is something to read. */
    private function lida(int $candidatura): ?array
    {
        $pessoa = $this->pessoaDe($candidatura);
        [$inscricao] = $this->s->analiseInscricoes->daPessoa($pessoa, 'ZZEXEMPLO', $this->rh);
        try {
            $lidas = array_column($this->s->envios->lerSigilosasDaInscricao($inscricao['inscricao_id'], $this->cozinha, 'pedido do almoço'), null, 'codigo')['restricao'];
        } catch (Recusado $e) {
            $this->assertSame([Recusado::SEM_PERMISSAO, false], [$e->motivo, $inscricao['tem_sigilosas']]);
            foreach ($this->banco->coluna('SELECT DISTINCT envio_id FROM voluntario_resposta_sigilosa JOIN voluntario_envio USING (envio_id) WHERE inscricao_id = ?', [$inscricao['inscricao_id']]) as $envio) {
                $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->envios->lerSigilosas((int) $envio, $this->cozinha, 'pedido do almoço'));
            }
            return null;
        }
        $this->assertTrue($inscricao['tem_sigilosas']);
        return [...array_column($lidas['valor'], 'codigo'), $lidas['confirmada'] ? 'confirmada' : 'não confirmada'];
    }

    private function responder(int $candidatura, array $alimentacao): void
    {
        $item = $this->item('alimentacao');
        $this->s->itens->responder($item, $candidatura, $this->s->itens->formulario($item, $candidatura)['versao_id'], $alimentacao);
    }

    private function tela(int $candidatura): array
    {
        $tela = $this->s->itens->preenchimento($this->item('alimentacao'), $candidatura);
        return [$tela['sigilosas'], $tela['sigilosas_de']];
    }

    private function rhSemSigilosas(): User
    {
        return $this->usuarioCom('gerente', 'volunteer_manager', ScopeNode::programa('ZZEXEMPLO'));
    }

    private function feito(int $candidatura): bool
    {
        return array_column($this->s->itens->da($candidatura), 'feito', 'codigo')['alimentacao'];
    }

    /**
     * Ana gets a place. Until the result is published nobody reads what she
     * said. After it the kitchen can, and her own page has it filled in. It is
     * still to be done, so she is reminded, and once she confirms there is one
     * answer and not two. She may change it later.
     */
    public function testSomebodyWithAPlaceOnlyConfirms(): void
    {
        $ana = $this->inscrita('Ana Teste', self::come('gluten', 'outra') + ['restricao-outra' => ['valor' => 'Alergia inventada', 'consentimento' => true]]);
        $this->assertStringNotContainsString('Alergia inventada', json_encode($this->banco->linhas('SELECT * FROM voluntario_resposta_sigilosa'), JSON_INVALID_UTF8_SUBSTITUTE));
        $this->selecionar($ana);
        $this->assertNull($this->lida($ana), 'She has a place, but it is not announced.');

        $this->publicar();
        $this->assertSame(['gluten', 'outra', 'não confirmada'], $this->lida($ana));
        $this->assertSame([['restricao' => ['gluten', 'outra'], 'restricao-outra' => 'Alergia inventada'], 'inscricao'], $this->tela($ana));
        $this->assertFalse($this->feito($ana));

        $this->responder($ana, self::come('gluten'));
        $this->assertSame([[['restricao' => ['gluten']], 'este_evento'], true], [$this->tela($ana), $this->feito($ana)]);
        $this->assertSame([2, ['gluten', 'confirmada']], [$this->guardadas($ana), $this->lida($ana)], 'Only what she confirmed is left.');
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->envios->lerSigilosasDaInscricao($this->s->inscricoes->ler($this->campanha, $this->pessoaDe($ana))['inscricao_id'], $this->rhSemSigilosas(), 'curiosidade'));
        $this->responder($ana, self::come('vegana'));
        $this->assertSame(['restricao' => ['vegana']], $this->tela($ana)[0]);
    }

    /** Consent has to be given again to confirm: what is on the page already filled in is not a yes. */
    public function testConfirmingNeedsTheConsentAgain(): void
    {
        $ana = $this->inscrita('Ana Teste', self::come('gluten'));
        $this->selecionar($ana);
        $this->publicar();

        $this->assertSame(['restricao'], array_keys($this->errosDe(fn() => $this->responder($ana, ['restricao' => ['valor' => ['gluten'], 'consentimento' => false]]))));
        $this->assertSame('inscricao', $this->tela($ana)[1]);
    }

    /**
     * Bia waits. She can still be called, so her answer stays, and nobody
     * reads it. On the last day of the event it is still there; the day after
     * it is deleted. SAE set no period for anything, and it does not matter.
     * Caio, with a place, keeps his. Davi began a form and never sent it.
     */
    public function testWhoeverWaitsUntilTheEnd(): void
    {
        [$bia, $caio] = [$this->inscrita('Bia Teste', self::come('gluten')), $this->inscrita('Caio Teste', self::come('vegana'))];
        $this->s->inscricoes->salvarRascunho($this->campanha, $this->pronta('Davi Teste'), self::come('lactose'), null);
        $this->esperar($bia);
        $this->selecionar($caio);
        $this->publicar();
        $this->assertSame([null, ['vegana', 'não confirmada']], [$this->lida($bia), $this->lida($caio)]);

        $apagar = function (string $quando, bool $gravar = true): array {
            $this->clock->moveTo($quando);
            $r = $this->s->retencao->aplicar($gravar);
            return [$r[Retencao::SEM_LUGAR]['linhas'], array_sum(array_column($r, 'linhas'))];
        };
        $this->assertSame([0, 0], $apagar('2099-03-21 23:59:59'));
        $this->assertSame([2, 0], [$this->guardadas($bia), $this->quantas('voluntario_envio', 'sensiveis_apagadas_em IS NOT NULL')]);
        $this->assertSame([3, 3], $apagar(self::DEPOIS_DO_ULTIMO_DIA, gravar: false));
        $this->assertSame(2, $this->guardadas($bia), 'Only trying it out.');
        $this->assertSame([3, 3], $apagar(self::DEPOIS_DO_ULTIMO_DIA), "Two of Bia's form, and one of Davi's.");
        $this->assertSame([0, 2, 2], [$this->guardadas($bia), $this->guardadas($caio), $this->quantas('voluntario_resposta_sigilosa')]);
        $this->assertSame(2, $this->quantas('voluntario_envio', 'sensiveis_apagadas_em IS NOT NULL'), 'Written down in both forms: the copy of their data says that we deleted it, and when.');
        $this->assertSame([0, 0], $apagar('2099-03-23 03:00:00'));
        $this->assertSame(['vegana', 'não confirmada'], $this->lida($caio), 'How long his stays is the period of "sigilosas".');
    }

    /** Whoever can no longer be called loses it at once: leaving before the result, and declining a place they already had. Ana had also begun to correct her answers, and never sent that: it goes too. */
    public function testLeaving(): void
    {
        [$ana, $bia, $caio] = [$this->inscrita('Ana Teste', self::come('gluten')), $this->inscrita('Bia Teste', self::come('gluten')), $this->inscrita('Caio Teste', self::come('vegana'))];
        $pessoa = $this->pessoaDe($ana);
        $this->s->inscricoes->salvarRascunho($this->campanha, $pessoa, self::come('lactose'), $this->s->inscricoes->formulario($this->campanha, $pessoa)['salvo']['envio_id']);
        $this->assertGreaterThan(2, $this->guardadas($ana), 'What she sent, and the correction.');
        $this->s->inscricoes->cancelar($this->campanha, $pessoa);
        $this->selecionar($bia);
        $this->selecionar($caio);
        $this->publicar();
        $this->responder($bia, self::come('gluten'));

        $this->s->inscricoes->desistir($bia, $this->pessoaDe($bia));

        $this->assertSame([0, 0, 2], [$this->guardadas($ana), $this->guardadas($bia), $this->guardadas($caio)]);
        $this->assertNull($this->lida($bia));
    }

    /**
     * HR refuses Ana before the result. She must not find out by seeing her
     * answer disappear, so it stays until everybody may know. Bia is refused
     * after that, and hers goes in the same moment.
     */
    public function testBeingRefused(): void
    {
        [$ana, $bia, $caio] = [$this->inscrita('Ana Teste', self::come('gluten')), $this->inscrita('Bia Teste', self::come('lactose')), $this->inscrita('Caio Teste', self::come('vegana'))];
        $recusar = fn(int $c) => $this->s->candidaturas->mudar($c, EstadoCandidatura::RECUSADO, 'rh', 'Motivo de teste', $this->rh->getUserId());
        $this->esperar($bia);
        $this->selecionar($caio);

        $recusar($ana);
        $this->assertSame([2, null], [$this->guardadas($ana), $this->lida($ana)]);
        $this->assertSame(['restricao'], $this->s->inscricoes->formulario($this->campanha, $this->pessoaDe($ana))['guardadas'], 'Her page looks like anybody else\'s.');
        $this->publicar();
        $this->assertSame([0, 2, 2], [$this->guardadas($ana), $this->guardadas($bia), $this->guardadas($caio)]);
        $recusar($bia);
        $this->assertSame([0, 2], [$this->guardadas($bia), $this->guardadas($caio)]);
    }

    /**
     * Ana had confirmed what she eats, and declined. HR then has a place for
     * her after all. Her answer is gone, so the page must ask again: "done"
     * with nothing behind it would be the worst mistake here.
     */
    public function testWhoComesBackIsAskedAgain(): void
    {
        $ana = $this->inscrita('Ana Teste', self::come('gluten'));
        $this->selecionar($ana);
        $this->publicar();
        $this->responder($ana, self::come('gluten'));
        $this->s->inscricoes->desistir($ana, $this->pessoaDe($ana));

        $this->s->candidaturas->voltar($ana);
        $this->selecionar($ana);

        $this->assertSame([[[], null], false], [$this->tela($ana), $this->feito($ana)]);
        $this->assertSame([0, 1, 0], array_slice(array_values($this->s->itens->totais($this->item('alimentacao'))), 0, 3));
    }

    /**
     * Reports are written at home, and nobody eats there. Ana has a place in
     * that round and waits for the competition. HR has no reason to read what
     * she eats, and once she leaves the competition it goes away, although she
     * is still in the other round.
     */
    public function testAPlaceWhereNobodyEatsDoesNotCount(): void
    {
        $ana = $this->inscrita('Ana Teste', self::come('gluten'), ['presencial', 'relatorios']);
        $pessoa = $this->pessoaDe($ana);
        $relatorios = $this->s->rodadas->idDaRodada('exemplo-2099', 'relatorios');
        $this->s->rodadas->gravarEvento($relatorios, '96ZX');
        $this->s->itens->salvar($relatorios, 'confirmar', ['nome' => 'Confirmar', 'tipo' => 'confirmacao', 'prazo' => '2099-02-10 23:59:59'], null);
        $this->selecionar($this->em('relatorios', $pessoa));
        $this->s->publicacao->publicar($relatorios, $this->rh);
        $this->assertSame([2, null], [$this->guardadas($ana), $this->lida($ana)]);

        $this->s->inscricoes->desistir($ana, $pessoa);
        $this->assertSame(0, $this->guardadas($ana));
    }

    /** Ana had chosen the reports, and changes to the competition. At no moment does it look as if she had left, so what she just answered stays. */
    public function testChangingRounds(): void
    {
        $this->inscrever($pessoa = $this->novata('Ana Teste'), ['rodadas' => ['relatorios'], 'quando' => null, 'preferencia' => null]);
        $ana = $this->trocarPara($pessoa, self::come('gluten'));
        $this->assertSame(['desistiu', 'inscrito', 2], [$this->estado($this->em('relatorios', $pessoa)), $this->estado($ana), $this->guardadas($ana)]);
    }

    private function trocarPara(int $pessoa, array $alimentacao): int
    {
        $this->inscreverPelaPagina($pessoa, null, null, $alimentacao);
        return $this->em('presencial', $pessoa);
    }

    /**
     * What the kitchen orders. Six people have a place: three confirmed, two
     * only answered at the sign-up, and one said nothing at all. All five
     * count, or the kitchen would cook for three. How many are not confirmed
     * is said for the whole question, and not next to "Vegetariana": with one
     * item still open, that would tell who it is.
     *
     * Gil is on the waitlist, and is in none of the numbers.
     */
    public function testTheKitchenCountsWhoDidNotConfirm(): void
    {
        $gente = [];
        foreach (['Ana', 'Bia', 'Caio', 'Davi', 'Edu'] as $nome) {
            $gente[$nome] = $this->inscrita("$nome Teste", self::come('vegetariana'));
        }
        $gente['Fabi'] = $this->inscrita('Fabi Teste', []);
        $this->esperar($this->inscrita('Gil Teste', self::come('vegetariana')));
        array_map($this->selecionar(...), $gente);
        $this->publicar();
        foreach (['Ana', 'Bia', 'Caio'] as $nome) {
            $this->responder($gente[$nome], self::come('vegetariana'));
        }

        $t = $this->s->itens->totais($this->item('alimentacao'));

        $this->assertSame([3, 1, 2], [$t['responderam'], $t['sem_resposta'], $t['nao_confirmadas']]);
        $this->assertSame(['enunciado' => 'Você tem alguma restrição alimentar?', 'respostas' => ['Vegetariana' => 5], 'nao_confirmadas' => 2], $t['perguntas']['restricao']);

        // Edu's records are joined with another one of his. He is still one person, and his answer still his.
        $outra = $this->pessoa('Eduardo Teste');
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$outra, $this->pessoaDe($gente['Edu'])]);
        $this->novaRequisicao();
        $this->assertSame($t, $this->s->itens->totais($this->item('alimentacao')));
        $this->assertSame([['restricao' => ['vegetariana']], 'inscricao'], $this->tela($gente['Edu']));
    }

    /**
     * Ana wrote "amendoim" when she signed up, and Bia ticked "Sem glúten".
     * Neither confirmed yet, and both are on the caterer's list. HR gives
     * Ana's text a name. When she confirms the same words, the answer moves to
     * the item, and the name goes with it.
     *
     * Ana also writes reports. Nobody eats there, so the list of that round
     * does not have her answer.
     */
    public function testTheKitchensNamesOfWhatWasSaidAtTheSignUp(): void
    {
        $come = ['restricao' => ['valor' => ['outra'], 'consentimento' => true], 'restricao-outra' => ['valor' => 'amendoim', 'consentimento' => true]];
        $ana = $this->inscrita('Ana Teste', $come, ['presencial', 'relatorios']);
        $bia = $this->inscrita('Bia Teste', self::come('gluten'));
        $relatorios = $this->em('relatorios', $this->pessoaDe($ana));
        $outra = $this->s->rodadas->idDaRodada('exemplo-2099', 'relatorios');
        $this->s->rodadas->gravarEvento($outra, '96ZX');
        array_map($this->selecionar(...), [$ana, $bia, $relatorios]);
        $this->publicar();
        $this->banco->executar('UPDATE voluntario_rodada SET resultado_publicado_em = ? WHERE rodada_id = ?', [self::ABERTA, $outra]);
        $contas = fn(): array => array_map(static fn(array $c) => $c['pessoas'], array_column($this->s->cozinha->totais($this->rodada, $this->cozinha)['linhas'], 'conta', 'nome'));

        [$pessoa] = $this->s->cozinha->lista($this->rodada, $this->cozinha, 'Teste', true)['pessoas'];
        $this->assertSame([$ana, false, 'amendoim'], [$pessoa['candidatura_id'], $pessoa['confirmada'], $pessoa['textos'][0]['texto']]);
        $this->s->cozinha->nomear($this->rodada, $pessoa['textos'][0]['envio_id'], $pessoa['textos'][0]['pergunta_id'], ['Alergia a amendoim'], $this->cozinha);
        $this->assertSame([['Alergia a amendoim' => 1, 'Sem glúten' => 1], 2], [$contas(), $this->s->cozinha->totais($this->rodada, $this->cozinha)['nao_confirmadas']]);
        $reports = $this->s->cozinha->totais($outra, $this->cozinha);
        $this->assertSame([[], 1, 1], [$reports['linhas'], $reports['total']['pessoas'], $reports['sem_resposta']['pessoas']]);

        $this->responder($ana, $come);
        $this->assertSame([['Alergia a amendoim' => 1, 'Sem glúten' => 1], 1], [$contas(), $this->s->cozinha->totais($this->rodada, $this->cozinha)['nao_confirmadas']]);
        $this->assertSame(1, $this->quantas('voluntario_cozinha_nome'));
    }

    /** Only one person answered, and has not confirmed. This list is for anybody who manages the volunteers, so it must not say what: everybody would know who it is. The caterer's list is another one (CozinhaTest). */
    public function testARareAnswerIsStillOnlyOthers(): void
    {
        $ana = $this->inscrita('Ana Teste', self::come('gluten'));
        $this->selecionar($ana);
        $this->publicar();

        $t = $this->s->itens->totais($this->item('alimentacao'));

        $this->assertSame([['outros' => 1], 1], [$t['perguntas']['restricao']['respostas'], $t['perguntas']['restricao']['nao_confirmadas']]);
        $this->assertStringNotContainsString('glúten', json_encode($t, JSON_UNESCAPED_UNICODE));
    }
}
