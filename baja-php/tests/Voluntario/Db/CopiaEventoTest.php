<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\LinhasDemanda;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR makes the event of next year from the one of this year (BAJAAPP-134).
 *
 * THE OLD EVENT is the one of SelecaoDbTestCase: "Nacional 2099", from
 * Wednesday 18 to Saturday 21 March 2099. THE NEW ONE is "Nacional 2100", from
 * Wednesday 17 to Saturday 20 March 2100: 364 days later, so that every day
 * keeps its place in the week. What was on the 19th (the second day) must be
 * on 18 March 2100 (the second day).
 *
 * WHAT WE ARE AFRAID OF, and each test looks at one:
 *
 *   - something about PEOPLE comes along: a leader, or a link of a WhatsApp group;
 *   - the new event SHARES something with the old one, so that changing one
 *     changes the other;
 *   - half an event is left behind when something is refused.
 */
#[Group('voluntarios')]
final class CopiaEventoTest extends SelecaoDbTestCase
{
    /** What the page sends: the old event, 364 days later. $mudar replaces parts of the campaign. */
    private function pedido(array $mudar = [], ?int $campanha = null): array
    {
        $campanha ??= $this->campanha;
        $depois = static fn(string $quando): string => date(strlen($quando) === 10 ? 'Y-m-d' : 'Y-m-d H:i:s', strtotime("$quando +364 days"));
        foreach ($this->s->copiaEvento->previa($campanha, $this->rh)['campanhas'] as $c) {
            if ($c['campanha_id'] === $campanha) {
                $itens = array_merge(...array_column($c['rodadas'], 'itens'));
                return $mudar + [
                    'campanha_id' => $campanha, 'nome' => str_replace('2099', '2100', $c['nome']), 'abre_em' => $depois($c['abre_em']), 'fecha_em' => $depois($c['fecha_em']),
                    'rodadas' => array_map(static fn(array $r) => ['inicio' => $depois($r['inicio']), 'fim' => $depois($r['fim'])], array_column($c['rodadas'], null, 'rodada_id')),
                    'prazos' => array_map(static fn(array $i) => $i['prazo'] === null ? null : $depois($i['prazo']), array_column($itens, null, 'item_id')),
                ];
            }
        }
        $this->fail('The event to copy is not there.');
    }

    /** Copies the old event. @return array{0: int, 1: int, 2: string[]} the new campaign, its competition, and the warnings */
    private function copiar(array $mudar = [], bool $comDemanda = true): array
    {
        ['campanhas' => [$campanha], 'avisos' => $avisos] = $this->s->copiaEvento->criar('Nacional 2100', [$this->pedido($mudar)], $comDemanda, $this->gerente);
        return [$campanha, (int) $this->banco->valor("SELECT rodada_id FROM voluntario_rodada WHERE campanha_id = ? AND codigo = 'presencial'", [$campanha]), $avisos];
    }

    /** The lines of the demand of a round, as somebody would say them: "2100-03-18 projeto 3". @return string[] */
    private function demanda(int $rodada, string $tipo = LinhasDemanda::PEDIDA): array
    {
        return array_values(array_map(
            static fn(array $l) => trim("{$l['dia']} " . implode('+', array_column($l['atividades'], 'codigo')) . " {$l['quantidade']} " . ($l['horas_proprias'] ? substr($l['inicio'], 11, 5) . '-' . substr($l['fim'], 11, 5) : '')),
            (new LinhasDemanda($this->banco))->daRodada($this->s->rodadas->rodada($rodada), soAbertas: true, tipos: [$tipo])
        ));
    }

    /**
     * The whole event comes along, as a draft: its form, who it is for, its
     * activities with their notes and the role each one asks for, its items
     * with the new deadlines, and the settings of the round.
     */
    public function testTheNewEventIsLikeTheOldOne(): void
    {
        $this->preparar(80);
        $this->s->ajustes->mudarAprovacoes($this->rodada, 2, $this->rh);
        $this->s->campanhas->gravarPublico($this->campanha, \Baja\Voluntario\Publico::FORMADOS, null);
        $this->s->modelos->salvar('ZZEXEMPLO', 'convite', 'Só deste', 'Venha! {link} {link_parar}', null, $this->campanha);
        $this->s->orientacoes->salvar($this->local('projeto'), null, 'Venha de sapato fechado.', $this->rh);
        $this->s->rodadas->gravarEvento($this->rodada, '96ZX'); // An access asks for an event to be valid in.
        $servem = array_column($this->s->papeisAlocacao->daRodada($this->rodada, $this->rh), 'papeis', 'atividade_id')[$this->local('final')];
        $this->s->papeisAlocacao->definir($this->local('final'), $servem[0]['codigo'], $this->rh);

        [$campanha, $rodada, $avisos] = $this->copiar();
        $this->assertSame([], $avisos);
        $c = $this->s->campanhas->ler($campanha);
        $this->assertSame(
            ['nacional-2100', 'Nacional 2100', 'Nacional 2100', 'rascunho', '2100-01-07 09:00:00', '2100-01-19 23:59:59', 'formados'],
            [$c['codigo'], $c['nome'], $c['evento_nome'], $c['estado'], $c['abre_em'], $c['fecha_em'], $c['publico']]
        );
        $r = $this->s->rodadas->rodada($rodada);
        $this->assertSame(
            ['2100-03-17', '2100-03-20', '08:00:00', '18:00:00', 80, 2, 'aberta', null, $this->rodada],
            [$r['inicio'], $r['fim'], $r['dia_comeca'], $r['dia_termina'], (int) $r['limite_pessoas'], (int) $r['aprovacoes_necessarias'], $r['estado'], $r['evento_id'], (int) $r['copiada_de_id']]
        );
        $this->assertSame(1, (int) $this->banco->valor("SELECT COUNT(*) FROM voluntario_email_modelo WHERE campanha_id = ? AND codigo = 'convite' AND assunto = 'Só deste'", [$campanha]));

        $atividades = fn(int $qual) => $this->banco->linhas('SELECT k.codigo, a.nome, a.ordem, a.mostrar_ao_voluntario, a.avalia_equipes, a.orientacao, a.papel_id, (SELECT x.codigo FROM voluntario_atividade p JOIN atividade_catalogo x USING (atividade_catalogo_id) WHERE p.atividade_id = a.parent_id) AS acima FROM voluntario_atividade a JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE a.rodada_id = ? ORDER BY k.codigo', [$qual]);
        $this->assertSame($atividades($this->rodada), $atividades($rodada));
        $this->assertContains('Venha de sapato fechado.', array_column($atividades($rodada), 'orientacao'));
        $this->assertCount(1, array_filter(array_column($atividades($rodada), 'papel_id')));

        $itens = $this->banco->linhas('SELECT codigo, nome, tipo, prazo, lembretes, dias_para_chamados FROM voluntario_item WHERE rodada_id = ? ORDER BY ordem', [$rodada]);
        $this->assertSame(['confirmar', 'alimentacao', 'camiseta', 'termo', 'camiseta-entregue', 'atividades'], array_column($itens, 'codigo'));
        $this->assertSame(['2100-02-09 23:59:59', '7,3,1', 3], [$itens[0]['prazo'], $itens[0]['lembretes'], (int) $itens[0]['dias_para_chamados']]);
        $this->assertNull($itens[4]['prazo'], 'The shirt handed over had no deadline.');
        // Nothing is missing: it could open as it is.
        $this->assertSame([], $this->s->campanhas->oQueFalta($campanha));
    }

    /** An invitation saved long ago, with a full stop glued to its link. The event is copied all the same, and the new sign-up says what to correct before it opens. */
    public function testAnOldTextIsCopiedAsItIs(): void
    {
        $this->preparar();
        $this->s->modelos->salvar('ZZEXEMPLO', 'convite', 'Só deste', 'Venha! {link} {link_parar}', null, $this->campanha);
        $this->banco->executar("UPDATE voluntario_email_modelo SET corpo = 'Venha! {link}. {link_parar}' WHERE campanha_id = ?", [$this->campanha]);
        [$campanha] = $this->copiar();
        $this->assertSame('Venha! {link}. {link_parar}', $this->banco->valor('SELECT corpo FROM voluntario_email_modelo WHERE campanha_id = ?', [$campanha]));
        $this->assertStringContainsString('"Convite" (convite)', implode($this->s->campanhas->oQueFalta($campanha)));
    }

    /**
     * Ana leads Projeto, a head judge asked for Bia, Caio was let in by HR, and
     * Projeto has a WhatsApp group. None of the four belongs to the new event:
     * they are about the people of last year.
     */
    public function testNothingAboutPeopleComesAlong(): void
    {
        $this->preparar();
        $ana = $this->aprovada('Ana Teste');
        $this->s->rodadas->definirLideres($this->local('projeto'), [$this->pessoaDe($ana)], null);
        $this->s->campanhas->abrirExcecao($this->campanha, $this->pessoaDe($ana), 'Combinado com o RH.', $this->rh);
        $this->s->pedidosChefe->registrar($this->rodada, $this->pessoaDe($ana), 'Chefe de Projeto', 'Conhece bem.', $this->rh);
        $this->s->orientacoes->salvar($this->local('projeto'), 'https://chat.whatsapp.com/Inventado123', 'Leve caneta.', $this->rh);

        [$campanha, $rodada] = $this->copiar();
        foreach ([
            'the WhatsApp group' => 'SELECT COUNT(*) FROM voluntario_atividade WHERE rodada_id = ? AND grupo_whatsapp IS NOT NULL',
            'a leader' => 'SELECT COUNT(*) FROM voluntario_atividade_lider JOIN voluntario_atividade USING (atividade_id) WHERE rodada_id = ?',
            'a request' => 'SELECT COUNT(*) FROM voluntario_pedido_chefe WHERE rodada_id = ?',
            'a candidacy' => 'SELECT COUNT(*) FROM voluntario_candidatura WHERE rodada_id = ?',
            'a selection' => 'SELECT COUNT(*) FROM voluntario_selecao WHERE rodada_id = ?',
        ] as $oQue => $sql) {
            $this->assertSame(0, (int) $this->banco->valor($sql, [$rodada]), $oQue);
        }
        $this->assertSame([], $this->s->campanhas->excecoes($campanha, $this->rh));
        $this->assertContains('Leve caneta.', array_column($this->s->rodadas->atividades($rodada), 'orientacao'), 'The note is about the work, and comes.');
    }

    /**
     * The demand moves with the days: Thursday's lines go to Thursday. The
     * activity where everybody without work goes (the default one) too. A line
     * HR closed, because nobody was needed there, does not come.
     */
    public function testTheDemandMovesWithTheDays(): void
    {
        $this->preparar();
        $this->linha('projeto', self::QUI, 3);
        $this->linha(['projeto', 'final'], self::SAB, 2, ['inicio' => '14:00', 'fim' => '20:00', 'cargo_id' => $this->cargo('juiz'), 'cargo_exato' => false, 'nota' => 'Com capacete']);
        $this->s->demandas->fechar($this->linha('seguranca', self::QUA, 9), $this->rh);
        $this->s->lugaresPadrao->definir($this->rodada, self::SAB, $this->local('final'), 40, $this->rh);
        $this->assertSame([['dia' => self::QUI, 'linhas' => 1, 'lugares' => 3], ['dia' => self::SAB, 'linhas' => 1, 'lugares' => 2]], $this->s->copiaEvento->previa($this->campanha, $this->rh)['campanhas'][0]['rodadas'][0]['demanda']);

        [, $rodada, $avisos] = $this->copiar();
        $this->assertSame([], $avisos);
        $this->assertSame(['2100-03-18 projeto 3', '2100-03-20 projeto+final 2 14:00-20:00'], $this->demanda($rodada));
        $this->assertSame(['2100-03-20 final 40'], $this->demanda($rodada, LinhasDemanda::PADRAO));
        $linha = $this->banco->linha("SELECT cargo_id, cargo_exato, nota FROM voluntario_demanda WHERE rodada_id = ? AND nota IS NOT NULL", [$rodada]);
        $this->assertSame([$this->cargo('juiz'), 0, 'Com capacete'], [(int) $linha['cargo_id'], (int) $linha['cargo_exato'], $linha['nota']]);
    }

    /** HR took the tick away from "Trazer também a demanda". What is a setting of the round still comes. */
    public function testWithoutTheDemand(): void
    {
        $this->preparar();
        $this->linha('projeto', self::QUI, 3);
        $this->s->lugaresPadrao->definir($this->rodada, self::SAB, $this->local('final'), null, $this->rh);
        [, $rodada] = $this->copiar(comDemanda: false);
        $this->assertSame([], $this->demanda($rodada));
        $this->assertSame(['2100-03-20 final'], $this->demanda($rodada, LinhasDemanda::PADRAO));
    }

    /**
     * Next year the event has three days, and not four. What was on the
     * fourth has nowhere to go. It stays behind, and HR reads how much it was.
     */
    public function testAShorterEventLeavesTheLastDayBehindAndSaysSo(): void
    {
        $this->preparar();
        $this->linha('projeto', self::QUA, 1);
        $this->linha('final', self::SAB, 5);
        $this->s->lugaresPadrao->definir($this->rodada, self::SAB, $this->local('final'), null, $this->rh);
        [, $rodada, $avisos] = $this->copiar(['rodadas' => [$this->rodada => ['inicio' => '2100-03-17', 'fim' => '2100-03-19']]]);
        $this->assertSame(['2100-03-17 projeto 1'], $this->demanda($rodada));
        $this->assertSame([], $this->demanda($rodada, LinhasDemanda::PADRAO));
        $this->assertSame(['Competição: 1 linha(s) da demanda não vieram, porque eram de dias que a rodada nova não tem.'], $avisos);
    }

    /**
     * The rules come as a draft: HR has to read and publish them. "Who was left
     * out last time" pointed at 2098. Now last time is 2099, the round we copy.
     * And the days that are hard to fill move with the event.
     */
    public function testTheRulesComeAsADraftAboutTheNewYears(): void
    {
        $this->preparar(regras: [
            'reserva_novatos' => 20, 'desempates' => [['tipo' => 'ficou_de_fora']],
            'ajustes' => ['rodada_anterior' => 'exemplo-2098/presencial', 'rodadas_de_relatorio' => ['exemplo-2098/relatorio-1'], 'dias_escassos' => [self::QUA], 'dias_minimos' => 2],
        ]);
        [, $rodada, $avisos] = $this->copiar();
        $this->assertSame([], $avisos);
        $regras = $this->s->regras->ler($rodada, $this->rh);
        $this->assertNull($regras['publicada']);
        $this->assertSame([20, [['tipo' => 'ficou_de_fora']]], [$regras['rascunho']['definicao']['reserva_novatos'], $regras['rascunho']['definicao']['desempates']]);
        $a = $regras['rascunho']['definicao']['ajustes'];
        $this->assertSame(['exemplo-2099/presencial', ['exemplo-2098/relatorio-1'], ['2100-03-17'], 2], [$a['rodada_anterior'], $a['rodadas_de_relatorio'], $a['dias_escassos'], $a['dias_minimos']]);
    }

    /**
     * Each event has forms of its own. HR changes the form of 2100 (here, with
     * a file), and the one of 2099, which people are filling in now, stays as
     * it was. The copy of a copy does not get a longer and longer code.
     */
    public function testTheFormsAreCopiesAndNotShared(): void
    {
        [$campanha] = $this->copiar();
        $codigo = fn(int $qual) => (string) $this->banco->valor('SELECT f.codigo FROM voluntario_formulario f JOIN voluntario_campanha c USING (formulario_id) WHERE c.campanha_id = ?', [$qual]);
        $this->assertSame(['inscricao', 'inscricao-nacional-2100'], [$codigo($this->campanha), $codigo($campanha)]);
        $perguntas = fn(int $qual) => array_map(static fn(array $s) => array_map(static fn(array $p) => array_diff_key($p, ['pergunta_id' => 0, 'rodada_id' => 0, 'primeiro_dia' => 0, 'ultimo_dia' => 0]), $s['perguntas']),
            $this->s->formularios->montar($this->s->formularios->versaoAtual((int) $this->s->campanhas->ler($qual)['formulario_id']), $qual)['secoes']);
        $this->assertEquals($perguntas($this->campanha), $perguntas($campanha), 'The very same questions.');

        $antes = $this->s->formularios->versaoAtual((int) $this->s->campanhas->ler($this->campanha)['formulario_id']);
        $definicao = $this->s->formularios->definicao($this->s->formularios->versaoAtual((int) $this->s->campanhas->ler($campanha)['formulario_id']));
        $definicao[0]['titulo'] = 'Outro título';
        $this->s->formularios->publicar($this->s->formularios->salvar('ZZEXEMPLO', $codigo($campanha), 'Inscrição', $definicao, null), null);
        $this->assertSame($antes, $this->s->formularios->versaoAtual((int) $this->s->campanhas->ler($this->campanha)['formulario_id']));

        $terceira = $this->s->copiaEvento->criar('Nacional 2101', [['nome' => 'Nacional 2101'] + $this->pedido([], $campanha)], false, $this->rh)['campanhas'][0];
        $this->assertSame('inscricao-nacional-2101', $codigo($terceira));
    }

    /**
     * Two sign-ups, for graduates and for students, are one event: HR copies
     * both at once, and they stay together under the event's name although
     * neither is linked to an event of the system yet.
     */
    public function testBothSignUpsOfAnEventAreCopiedTogether(): void
    {
        $estudantes = $this->outraCampanha('exemplo-2099-estudantes', 'nao_formados');
        foreach ([$this->campanha, $estudantes] as $c) {
            $this->s->campanhas->gravarNomeDoEvento($c, 'Nacional 2099', null);
        }
        $novas = $this->s->copiaEvento->criar('Nacional 2100', [$this->pedido(['nome' => 'Nacional 2100, graduados']), $this->pedido(['nome' => 'Nacional 2100, não formados'], $estudantes)], true, $this->gerente)['campanhas'];
        $this->assertSame(['nacional-2100-graduados', 'nacional-2100-nao-formados'], array_map(fn(int $c) => $this->s->campanhas->ler($c)['codigo'], $novas));

        $grupos = array_filter($this->s->grupos->todos('ZZEXEMPLO', $this->rh), static fn(array $g) => str_starts_with($g['nome'], 'Nacional 2'));
        $quem = array_map(static fn(array $g) => [$g['nome'], array_map('intval', array_column($g['campanhas'], 'campanha_id'))], array_values($grupos));
        $this->assertContains(['Nacional 2100', $novas], $quem);
        $this->assertContains(['Nacional 2099', [$this->campanha, $estudantes]], $quem);
        // A second one with the same name would be mixed with the first.
        $this->recusa(Recusado::EM_USO, fn() => $this->s->copiaEvento->criar('nacional 2100', [$this->pedido()], true, $this->gerente));
    }

    /** Events from before there was a name: the two that are linked to the same event of the system are one. */
    public function testWithoutANameTheLinkedEventSaysWhatBelongsTogether(): void
    {
        $outra = $this->outraCampanha('exemplo-2099-estudantes', 'nao_formados');
        $quantas = fn() => count($this->s->grupos->de($this->campanha, $this->rh)['campanhas']);
        $this->assertSame(1, $quantas());
        $this->s->rodadas->gravarEvento($this->s->rodadas->idDaRodada('exemplo-2099-estudantes', 'presencial'), '96ZX');
        $grupo = $this->s->grupos->de($outra, $this->rh);
        $this->assertSame([2, 'Teste', '96ZX'], [count($grupo['campanhas']), $grupo['nome'], $grupo['evento_id']]);
    }

    /**
     * The second round has a date that does not exist, and is refused after
     * the campaign was already created. Nothing is left of it: neither the
     * campaign, nor the copy of the form.
     */
    public function testAllOfItOrNothing(): void
    {
        $antes = fn() => array_map(fn(string $t) => (int) $this->banco->valor("SELECT COUNT(*) FROM $t"), ['voluntario_campanha', 'voluntario_rodada', 'voluntario_formulario', 'voluntario_item', 'voluntario_registro']);
        $havia = $antes();
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->copiar(['rodadas' => [$this->rodada => ['inicio' => '2100-02-30', 'fim' => '2100-03-20']]]));
        $this->assertSame($havia, $antes());
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->copiar(['fecha_em' => '2100-01-01 00:00:00']));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->copiar(['nome' => '  ']));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->copiar(['rodadas' => []]));
        $this->assertSame($havia, $antes());
    }

    /** Whoever manages the volunteers of this program may prepare. HR of another one is told the same as when the event does not exist. */
    public function testWhoMayCopy(): void
    {
        $fora = $this->usuarioCom('fora', 'volunteer_hr', ScopeNode::programa('AERO'));
        $pedido = $this->pedido();
        $palavras = [
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->copiaEvento->previa($this->campanha, $fora))->getMessage(),
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->copiaEvento->criar('Nacional 2100', [$pedido], true, $fora))->getMessage(),
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->copiaEvento->previa(999999999, $this->rh))->getMessage(),
        ];
        $this->assertCount(1, array_unique($palavras));
    }

    /**
     * Something of the size of the real event: 2 sign-ups, each with 2 parts
     * (the competition and the reports), 51 activities, 7 items and 8 e-mails,
     * and 204 lines of demand in each competition. All of it arrives, and HR
     * does not wait long.
     */
    public function testAnEventOfTheRealSize(): void
    {
        $catalogo = $linhas = [];
        for ($i = 1; $i <= 51; $i++) {
            // Three levels, as in the real one: every tenth is at the top, and the others hang from it.
            $codigo = sprintf('grande-%02d', $i);
            $i % 10 === 1 ? $catalogo[] = ['codigo' => $codigo, 'nome' => "Área $i", 'ordem' => $i, 'filhos' => []] : $catalogo[count($catalogo) - 1]['filhos'][] = ['codigo' => $codigo, 'nome' => "Atividade $i", 'ordem' => $i];
        }
        $itens = [...self::exemplo('inscricao.json')['campanhas'][0]['rodadas'][0]['itens'], ['codigo' => 'hotel', 'nome' => 'Hotel', 'tipo' => 'equipe', 'ordem' => 7]];
        $emails = array_values(array_filter(self::exemplo('inscricao.json')['emails'], static fn(array $e) => in_array($e['codigo'], ['convite', 'inscricao_recebida', 'lembrete', 'inclusao', 'resultado_selecionado', 'resultado_publicado', 'alocacao'], true)));
        $campanha = static fn(string $codigo, string $publico) => [
            'codigo' => $codigo, 'nome' => "Real $publico 2099", 'evento_nome' => 'Real 2099', 'abre_em' => '2099-01-08 09:00:00', 'fecha_em' => '2099-01-20 23:59:59', 'publico' => $publico, 'formulario' => 'inscricao', 'privacidade' => 'privacidade', 'emails' => $emails,
            'rodadas' => [
                ['codigo' => 'presencial', 'nome' => 'Competição', 'conclusao' => 'presenca', 'inicio' => '2099-03-18', 'fim' => '2099-03-21', 'ordem' => 2, 'estado' => 'aberta', 'limite_pessoas' => 250, 'atividades' => array_map(static fn(int $i) => sprintf('grande-%02d', $i), range(1, 51)), 'itens' => $itens],
                ['codigo' => 'relatorios', 'nome' => 'Relatórios', 'conclusao' => 'entrega', 'inicio' => '2099-02-01', 'fim' => '2099-02-20', 'ordem' => 1, 'estado' => 'aberta', 'atividades' => ['relatorio'], 'itens' => $itens],
            ],
        ];
        $this->carregar(['programa' => 'ZZEXEMPLO', 'atividades' => $catalogo, 'campanhas' => [$campanha('real-graduados', 'formados'), $campanha('real-comissarios', 'nao_formados')]]);
        $velhas = [];
        foreach (['real-graduados', 'real-comissarios'] as $codigo) {
            $velhas[] = $this->s->campanhas->id($codigo);
            $rodada = $this->s->rodadas->idDaRodada($codigo, 'presencial');
            $this->s->ajustes->mudarHoras($rodada, '08:00', '18:00', $this->rh);
            foreach ($this->s->rodadas->atividades($rodada) as $a) {
                foreach ([self::QUA, self::QUI, self::SEX, self::SAB] as $dia) {
                    $this->s->demandas->salvar($rodada, null, ['atividades' => [(int) $a['atividade_id']], 'dia' => $dia, 'quantidade' => 2], $this->rh);
                }
            }
        }

        $comeco = microtime(true);
        ['campanhas' => $novas, 'avisos' => $avisos] = $this->s->copiaEvento->criar('Real 2100', array_map(fn(int $c) => $this->pedido([], $c), $velhas), true, $this->gerente);
        $segundos = microtime(true) - $comeco;

        $this->assertSame([], $avisos);
        $this->assertCount(2, $novas);
        foreach ($novas as $nova) {
            $this->assertSame([], $this->s->campanhas->oQueFalta($nova));
            $this->assertSame(7, (int) $this->banco->valor('SELECT COUNT(*) FROM voluntario_email_modelo WHERE campanha_id = ?', [$nova]));
            foreach (['relatorios' => [1, 0], 'presencial' => [51, 204]] as $codigo => [$atividades, $demanda]) {
                $rodada = (int) $this->banco->valor('SELECT rodada_id FROM voluntario_rodada WHERE campanha_id = ? AND codigo = ?', [$nova, $codigo]);
                $this->assertSame([$atividades, $demanda, 7], [count($this->s->rodadas->atividades($rodada)), count($this->demanda($rodada)), (int) $this->banco->valor('SELECT COUNT(*) FROM voluntario_item WHERE rodada_id = ?', [$rodada])], $codigo);
            }
        }
        $this->assertLessThan(20.0, $segundos, 'The page waits for this.');
        fwrite(STDERR, sprintf("\n[real size copied in %.1f s]\n", $segundos));
    }
}
