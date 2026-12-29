<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Publico;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Who a campaign is for (BAJAAPP-135).
 *
 * WHY IT MATTERS
 *
 * One competition may have two sign-ups: one for people without a finished
 * degree, and one for people with one, with other dates and texts. Each person
 * must see and be invited to the right one. When we don't know somebody's
 * education, we ask, and never guess.
 */
#[Group('voluntarios')]
final class PublicoTest extends InscricaoDbTestCase
{
    /** @return array<string, array{0: ?string, 1: list<array{0: string, 1: ?bool, 2: ?int}>}> the audience, and the education on file: level, finished, year */
    public static function formacoes(): array
    {
        return [
            'nothing on file' => [null, []],
            'at university' => ['nao_formados', [['graduacao', false, 2101]]],
            'graduated' => ['formados', [['graduacao', true, 2090]]],
            'graduated, and studying for a second degree' => ['formados', [['graduacao', true, 2090], ['graduacao', false, 2101]]],
            'never went to a university' => ['nao_formados', [['medio', true, 2090]]],
            'a technical course, which is not a degree' => ['nao_formados', [['tecnico', true, 2090]]],
            'left the university without finishing' => ['nao_formados', [['graduacao', false, 2090]]],
            'a technical course, and now at university' => ['nao_formados', [['tecnico', true, 2090], ['graduacao', false, 2101]]],
            'studying for a master, so already graduated' => ['formados', [['mestrado', false, 2101]]],
            'an import that says a year in the past' => ['formados', [['graduacao', null, 2098]]],
            'an import that says a year to come' => ['nao_formados', [['graduacao', null, 2101]]],
            'an import that says only "graduação"' => [null, [['graduacao', null, null]]],
            'the same, and a technical course' => [null, [['tecnico', true, 2090], ['graduacao', null, null]]],
        ];
    }

    #[DataProvider('formacoes')]
    public function testTheAudienceComesFromTheEducation(?string $publico, array $formacoes): void
    {
        $pessoa = $this->novata('Ana Teste');
        foreach ($formacoes as [$nivel, $concluida, $ano]) {
            $this->s->ficha->registrarFormacao($pessoa, $nivel, null, null, $ano, $concluida);
        }
        $naoFormados = $this->outraCampanha('exemplo-n', 'nao_formados');
        $formados = $this->outraCampanha('exemplo-f', 'formados');

        $tela = $this->s->campanhas->paraPessoa('ZZEXEMPLO', $pessoa);

        $esperado = [$this->campanha, ...array_filter([$publico === 'nao_formados' ? $naoFormados : null, $publico === 'formados' ? $formados : null])];
        $this->assertSame($esperado, array_column($tela['campanhas'], 'campanha_id'), 'The one for everybody, and theirs.');
        $this->assertSame($publico === null, $tela['falta_formacao']);
    }

    /** Ana graduated. The page of the sign-up for people without a degree says who it is for, and does not take her. */
    public function testACampaignThatIsForOthers(): void
    {
        $naoFormados = $this->outraCampanha('exemplo-n', 'nao_formados');
        $ana = $this->pronta('Ana Teste');
        $bruno = $this->pronta('Bruno Teste', self::naGraduacao());

        $mensagem = $this->recusa(Recusado::ESTADO, fn() => $this->s->inscricoes->formulario($naoFormados, $ana))->getMessage();
        $this->assertStringContainsString('para quem ainda não é formado.', $mensagem);
        $tela = $this->s->inscricoes->formulario($naoFormados, $bruno);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->inscricoes->inscrever($naoFormados, $ana, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], self::respostas(), null, (int) $tela['regras']['texto_id']));
        $this->inscreverPelaPagina($bruno, $naoFormados);
    }

    /** We don't know Ana's education. She may open the page, which asks for it. */
    public function testAnUnknownEducationIsAsked(): void
    {
        $naoFormados = $this->outraCampanha('exemplo-n', 'nao_formados');
        $ana = $this->novata('Ana Teste');

        $faltas = $this->s->inscricoes->formulario($naoFormados, $ana)['faltas'];
        $this->assertContains('formacao', array_column($faltas, 'cartao'));
    }

    /** Bruno signed up while he was a student, and graduated in the meantime. His place stays his: he can still see it and change his answers. */
    public function testASignUpAlreadySentStays(): void
    {
        $naoFormados = $this->outraCampanha('exemplo-n', 'nao_formados');
        $bruno = $this->pronta('Bruno Teste', self::naGraduacao());
        $this->inscreverPelaPagina($bruno, $naoFormados);

        $this->salvarCartao($bruno, 'formacao', self::cartoes()['formacao']);

        $this->assertContains($naoFormados, array_column($this->s->campanhas->paraPessoa('ZZEXEMPLO', $bruno)['campanhas'], 'campanha_id'));
        $this->inscreverPelaPagina($bruno, $naoFormados);
        $this->s->inscricoes->cancelar($naoFormados, $bruno);
        $this->recusa(Recusado::ESTADO, fn() => $this->inscreverPelaPagina($bruno, $naoFormados)); // He gave it up himself.
    }

    /** An import put Ana in the campaign, because she evaluated reports. She never filled in the form, so the audience still counts for her. */
    public function testAnImportedRoundIsNotASignUp(): void
    {
        $naoFormados = $this->outraCampanha('exemplo-n', 'nao_formados');
        $ana = $this->pronta('Ana Teste');
        $relatorio = $this->s->rodadas->salvarRodada($naoFormados, 'relatorio', ['nome' => 'Relatórios', 'conclusao' => 'entrega', 'inicio' => '2099-01-01', 'fim' => '2099-02-01'], null);
        $this->s->candidaturas->importar($ana, $relatorio, EstadoCandidatura::ENTREGUE, null);

        $this->assertNotContains($naoFormados, array_column($this->s->campanhas->paraPessoa('ZZEXEMPLO', $ana)['campanhas'], 'campanha_id'));
        $this->recusa(Recusado::ESTADO, fn() => $this->inscreverPelaPagina($ana, $naoFormados));
    }

    /** HR lets one person in, says why, and may take it back. Only HR of that program. */
    public function testAnException(): void
    {
        $naoFormados = $this->outraCampanha('exemplo-n', 'nao_formados');
        $ana = $this->pronta('Ana Teste');
        $deOutro = $this->usuarioCom('de-outro', 'volunteer_hr', ScopeNode::programa('AERO'));
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));

        foreach ([
            fn() => $this->s->campanhas->abrirExcecao($naoFormados, $ana, 'Combinado.', $deOutro),
            fn() => $this->s->campanhas->tirarExcecao($naoFormados, $ana, $deOutro),
            fn() => $this->s->campanhas->excecoes($naoFormados, $deOutro),
            fn() => $this->s->campanhas->definirPublico($naoFormados, Publico::TODOS, $deOutro),
        ] as $acao) {
            $this->recusa(Recusado::SEM_PERMISSAO, $acao);
        }
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->campanhas->abrirExcecao($naoFormados, $ana, ' ', $rh));
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->campanhas->abrirExcecao($naoFormados, 999999999, 'Combinado.', $rh));

        $this->s->campanhas->abrirExcecao($naoFormados, $ana, 'Combinado.', $rh);
        $this->s->campanhas->abrirExcecao($naoFormados, $ana, 'Combinado com o comitê.', $rh);
        $this->assertSame([['pessoa_id' => $ana, 'nome' => 'Ana Teste', 'motivo' => 'Combinado com o comitê.', 'criado_em' => self::ABERTA]], $this->s->campanhas->excecoes($naoFormados, $rh));
        $this->assertCount(2, $this->s->campanhas->paraPessoa('ZZEXEMPLO', $ana)['campanhas']);

        $this->s->campanhas->tirarExcecao($naoFormados, $ana, $rh);
        $this->assertCount(1, $this->s->campanhas->paraPessoa('ZZEXEMPLO', $ana)['campanhas']);
        $this->s->campanhas->definirPublico($naoFormados, Publico::FORMADOS, $rh);
        $this->assertCount(2, $this->s->campanhas->paraPessoa('ZZEXEMPLO', $ana)['campanhas']);
    }

    /** Invitations go to the right audience. HR sees how many people have no education on file, and may include them. */
    public function testInvitationsGoToTheRightPeople(): void
    {
        $naoFormados = $this->outraCampanha('exemplo-n', 'nao_formados');
        $pessoas = ['ana' => $this->pronta('Ana Teste'), 'bruno' => $this->pronta('Bruno Teste', self::naGraduacao()), 'carla' => $this->novata('Carla Teste')];
        $atividade = $this->s->cadastros->idDoCodigo('atividade_catalogo', 'ZZEXEMPLO', 'projeto');
        foreach ($pessoas as $id) {
            $this->s->historico->registrar($id, ['atividade_catalogo_id' => $atividade, 'certeza' => 'alocado', 'evento_texto' => 'Nacional', 'ano' => 2098], null);
        }
        $convidar = fn(bool $gravar, bool $desconhecida) => array_filter($this->s->convites->convidar($naoFormados, $gravar, $desconhecida));

        $this->assertSame(['convidar' => 1, 'fora_do_publico' => 1, 'formacao_desconhecida' => 1], $convidar(false, false));
        $this->assertSame(['convidar' => 2, 'fora_do_publico' => 1], $convidar(true, true));

        // Before the e-mail goes, Bruno graduates: it would invite him to something that is no longer for him.
        $this->salvarCartao($pessoas['bruno'], 'formacao', self::cartoes()['formacao']);
        $this->assertSame(['enviado' => 1, 'cancelado' => 1], $this->enviarFila());
        $this->assertSame(['carla@exemplo.invalid'], array_column($this->carteiro->enviados, 'para'));
        $this->assertSame('fora_do_publico', $this->banco->valor("SELECT erro FROM voluntario_email WHERE estado = 'cancelado'"));
    }

    /** A campaign may have its own words. What it does not have comes from the program. */
    public function testACampaignHasItsOwnTexts(): void
    {
        $outra = $this->outraCampanha('exemplo-b', 'todos', ['emails' => [['codigo' => 'inscricao_recebida', 'assunto' => 'Só desta: {campanha}', 'corpo' => ['Oi, {nome}.', '{link}']]]], '2099-05-01', '2099-05-03');
        $ana = $this->pronta('Ana Teste');
        $this->inscreverPelaPagina($ana);
        $this->inscreverPelaPagina($ana, $outra, null, ['quando' => ['periodos' => [['inicio' => '2099-05-01 12:00', 'fim' => '2099-05-01 18:00']]]]);

        $this->enviarFila();

        $this->assertSame(['Recebemos sua inscrição: Nacional 2099', 'Só desta: Evento exemplo-b'], array_column($this->carteiro->enviados, 'assunto'));
        $this->assertStringContainsString('Nacional 2099', $this->s->modelos->previa('ZZEXEMPLO', 'convite', $outra)['assunto']);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->modelos->salvar('ZZEXEMPLO', 'conta_ligada', 'Oi', 'Oi', null, $outra));
    }

    /**
     * The program's settings only need a privacy notice. Without one, nobody's
     * profile could be saved, so its campaigns do not open. A file from before
     * the profile, with a registration form, is refused and says so.
     */
    public function testWhatAProgramNeeds(): void
    {
        $this->assertSame([], $this->s->campanhas->oQueFalta($this->campanha));
        $this->banco->executar("DELETE FROM voluntario_programa WHERE programa_id = 'ZZEXEMPLO'");
        $this->assertStringContainsString('cadastro de voluntários', implode($this->s->campanhas->oQueFalta($this->campanha)));
        $antigo = ['programa' => 'ZZEXEMPLO', 'cadastro' => ['formulario' => 'inscricao', 'privacidade' => 'privacidade']];
        $this->assertStringContainsString('formulario', $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->carregar($antigo))->getMessage());
    }

    /** A campaign for people we have no word for: refused, with the words there are. */
    public function testAnAudienceThatDoesNotExist(): void
    {
        $e = $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->outraCampanha('exemplo-b', 'alunos'));
        $this->assertStringContainsString('nao_formados', $e->getMessage());
    }
}
