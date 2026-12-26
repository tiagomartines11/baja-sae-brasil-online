<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\ContaForum;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Voluntario\CarteiroDeTeste;
use Baja\Voluntario\CadastroBase;
use Baja\Voluntario\EstadoCandidatura;

/**
 * Base of the sign-up tests (BAJAAPP-119).
 *
 * THE MADE-UP CAMPAIGN is the one in scripts/voluntarios-exemplos/, the files
 * HR starts from, so these tests also prove that the example works. Read
 * inscricao.json next to them. Its dates are moved to 2099:
 *
 *     8 to 20 January 2099    sign-up is open
 *     10 February             deadline to confirm the place
 *     20 February             deadline of the food and shirt questions
 *     1 March                 deadline of the signed document
 *     18 to 21 March          the competition ("presencial")
 *
 * The round is linked to a made-up event, 96ZX. The clock starts on
 * 10 January 2099, 10:00, with sign-up open. $this->clock->moveTo() moves it.
 *
 * E-mails go to CarteiroDeTeste, which only keeps them.
 *
 * NOT ON A DATABASE WITH SIGN-UPS IN IT: sending the queue and applying the
 * retention look at everybody's rows, and would treat a developer's own data
 * as if today were 2099. Then these tests are skipped.
 */
abstract class InscricaoDbTestCase extends VoluntarioDbTestCase
{
    protected const ABERTA = '2099-01-10 10:00:00';

    protected int $campanha;
    protected int $rodada;
    protected CarteiroDeTeste $carteiro;
    /** @var array<string, string|false> */
    private array $ambiente = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['voluntario_inscricao', 'voluntario_email', 'voluntario_retencao', 'pessoa_link'] as $tabela) {
            if ($this->quantas($tabela) > 0) {
                $this->markTestSkipped("This database has rows of its own in $tabela, and these tests would change them.");
            }
        }
        $this->ambiente('VOLUNTARIO_EMAIL_PERMITIDOS', '@exemplo.invalid');
        $this->clock->moveTo(self::ABERTA);
        $this->carteiro = new CarteiroDeTeste();
        $this->con->exec("INSERT INTO evento (evento_id, titulo, nome, ano, ativo, programa_id, data) VALUES ('96ZX', 'Teste', 'Evento de teste', 2099, 0, 'ZZEXEMPLO', 'a definir')");
        $this->carregar(self::exemplo('cadastro-base.json'));
        $this->carregar(self::exemplo('inscricao.json'));
        $this->campanha = $this->s->campanhas->id('exemplo-2099');
        $this->rodada = $this->s->rodadas->idDaRodada('exemplo-2099', 'presencial');
        $this->s->rodadas->vincularEvento($this->rodada, '96ZX');
    }

    protected function tearDown(): void
    {
        foreach ($this->ambiente as $nome => $valor) {
            putenv($valor === false ? $nome : "$nome=$valor");
        }
        parent::tearDown();
    }

    /** A setting of the server, until the end of the test. */
    protected function ambiente(string $nome, ?string $valor): void
    {
        $this->ambiente += [$nome => getenv($nome)];
        unset($_ENV[$nome]);
        putenv($valor === null ? $nome : "$nome=$valor");
    }

    /** An example file, for the tests' program and year. */
    protected static function exemplo(string $arquivo): array
    {
        $texto = (string) file_get_contents(dirname(__DIR__, 3) . "/scripts/voluntarios-exemplos/$arquivo");
        return json_decode(strtr($texto, ['"EXEMPLO"' => '"ZZEXEMPLO"', '2027' => '2099', '2026' => '2098', '2025' => '2097']), true, 32, JSON_THROW_ON_ERROR);
    }

    protected function carregar(array $dados): void
    {
        (new CadastroBase($this->s))->carregar($dados, null);
    }

    /** A forum account, which the forum made confirm its address unless said otherwise. */
    protected static function conta(int $id, string $usuario, bool $confirmada = true, ?string $email = null, string $criadaEm = '2099-01-02'): ContaForum
    {
        return new ContaForum($id, $usuario, $email ?? "$usuario@exemplo.invalid", $confirmada, $criadaEm);
    }

    /** A person who signed in for the first time. Their forum account is number 900000 + something. */
    protected function novata(string $nome): int
    {
        static $numero = 900000;
        $numero++;
        return $this->s->contas->criar(self::conta($numero, strtok(mb_strtolower($nome), ' ')), $nome, 'ZZEXEMPLO');
    }

    /**
     * The registration form, answered as Ana would. $mudar replaces answers;
     * null leaves one blank. She says that she has no CPF, so that only the
     * tests about CPFs have one.
     */
    protected static function doCadastro(array $mudar = []): array
    {
        return array_filter($mudar + [
            'nome' => 'Ana Teste', 'telefone' => '11 91111-1111', 'tem-cpf' => false, 'nivel' => 'graduacao', 'formado' => true, 'ano-formatura' => 2090, 'vinculo-equipe' => 'Não',
        ], static fn(mixed $v) => $v !== null);
    }

    /** Sends the person's registration. @return array what enviar() answers */
    protected function cadastrar(int $pessoaId, array $mudar = []): array
    {
        $tela = $this->s->cadastroVoluntario->formulario('ZZEXEMPLO', $pessoaId);
        $entrada = self::doCadastro($mudar + ['nome' => $this->s->pessoas->nome($pessoaId)]);
        return $this->s->cadastroVoluntario->enviar('ZZEXEMPLO', $pessoaId, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], $entrada);
    }

    /** Saves one card of the profile, as a page that has just read it would. @return array what salvar() answers */
    protected function salvarCartao(int $pessoaId, string $cartao, array $dados): array
    {
        $tela = $this->s->perfil->cartao($pessoaId, 'ZZEXEMPLO', $cartao);
        return $this->s->perfil->salvar($pessoaId, 'ZZEXEMPLO', $cartao, $tela['versao'], $this->aviso($pessoaId), $dados);
    }

    /** The version of the privacy notice the page shows now. */
    protected function aviso(int $pessoaId): int
    {
        return $this->s->perfil->privacidade($pessoaId, 'ZZEXEMPLO')['texto_id'];
    }

    /** The cards somebody fills to become a volunteer. $mudar replaces a whole card; null leaves it out. */
    protected static function cartoes(array $mudar = []): array
    {
        return array_filter($mudar + [
            'contato' => ['telefone' => '11 91111-1111'], 'identificacao' => ['sem_cpf' => true], 'equipes' => ['texto' => 'Não'],
            'formacao' => ['formacoes' => [['nivel' => 'graduacao', 'curso' => 'Engenharia', 'escola' => null, 'concluida' => true, 'ano' => 2090]]],
        ], static fn(?array $c) => $c !== null);
    }

    /** Asks to be a volunteer, from the profile. @return array what pedir() answers */
    protected function pedirParaSer(int $pessoaId, array $mudar = [], ?string $motivacao = null): array
    {
        $versoes = array_column($this->s->voluntariado->situacao($pessoaId, 'ZZEXEMPLO')['cartoes'], 'versao', 'codigo');
        $cartoes = [];
        foreach (self::cartoes($mudar) as $codigo => $dados) {
            $cartoes[$codigo] = ['versao' => $versoes[$codigo], 'dados' => $dados];
        }
        return $this->s->voluntariado->pedir($pessoaId, 'ZZEXEMPLO', $this->aviso($pessoaId), $cartoes, $motivacao);
    }

    /** Signs up from the one page of the profile. $equipes null: "Continua igual". @return int the candidacy */
    protected function inscreverPelaPagina(int $pessoaId, ?int $campanhaId = null, ?string $equipes = null, array $mudar = []): int
    {
        $campanhaId ??= $this->campanha;
        $tela = $this->s->inscricoes->formulario($campanhaId, $pessoaId);
        $this->s->inscricoes->inscrever($campanhaId, $pessoaId, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], self::respostas($mudar), $equipes);
        return (int) $this->s->inscricoes->ler($campanhaId, $pessoaId)['candidaturas'][0]['candidatura_id'];
    }

    /** Somebody who asked to be a volunteer and said "Nunca participei": nothing is missing to sign up. $mudar as in cartoes(). */
    protected function pronta(string $nome, array $mudar = []): int
    {
        $pessoaId = $this->novata($nome);
        $this->pedirParaSer($pessoaId, $mudar);
        $this->s->historicoProprio->nuncaParticipei($pessoaId, 'ZZEXEMPLO', true);
        return $pessoaId;
    }

    /** The education card of somebody who is still studying. */
    protected static function naGraduacao(): array
    {
        return ['formacao' => ['formacoes' => [['nivel' => 'graduacao', 'curso' => 'Engenharia', 'escola' => null, 'concluida' => false, 'ano' => 2101]]]];
    }

    /** Another open campaign, like the first one: same form, same activities. @return int its id */
    protected function outraCampanha(string $codigo, string $publico, array $mudar = [], string $inicio = '2099-03-18', string $fim = '2099-03-21'): int
    {
        $this->carregar(['programa' => 'ZZEXEMPLO', 'campanhas' => [$mudar + [
            'codigo' => $codigo, 'nome' => 'Evento ' . $codigo, 'abre_em' => '2099-01-08 09:00:00', 'fecha_em' => '2099-01-20 23:59:59', 'publico' => $publico, 'formulario' => 'inscricao', 'privacidade' => 'privacidade', 'estado' => 'aberta',
            'rodadas' => [['codigo' => 'presencial', 'nome' => 'Competição', 'conclusao' => 'presenca', 'inicio' => $inicio, 'fim' => $fim, 'estado' => 'aberta', 'clonar_de' => 'exemplo-2099/presencial']],
        ]]]);
        return $this->s->campanhas->id($codigo);
    }

    /** Runs $acao, which must be refused because of these answers. @return array<string, string> field => message */
    protected function errosDe(callable $acao): array
    {
        try {
            $acao();
        } catch (\Baja\Voluntario\Formulario\RespostasInvalidas $e) {
            return $e->erros;
        }
        $this->fail('These answers should have been refused, and were saved.');
    }

    /** The sign-up form, answered as Ana would. $mudar replaces answers; null leaves one blank. */
    protected static function respostas(array $mudar = []): array
    {
        return array_filter($mudar + [
            'rodadas' => ['presencial'], 'quando' => ['periodos' => [['inicio' => '2099-03-20 12:00', 'fim' => '2099-03-21 00:00']]],
            'preferencia' => ['projeto', 'final'], 'compromisso' => true,
        ], static fn(mixed $v) => $v !== null);
    }

    /**
     * Signs the person up. The registration goes first, if it was not sent
     * yet or if $mudar has answers to it: they may be mixed.
     *
     * @return int the candidacy to the competition
     */
    protected function inscrever(int $pessoaId, array $mudar = []): int
    {
        $deCadastro = array_column(array_merge(...array_column($this->s->cadastroVoluntario->formulario('ZZEXEMPLO', $pessoaId)['formulario']['secoes'], 'perguntas')), null, 'codigo');
        $deCadastro = array_intersect_key($mudar, $deCadastro);
        if ($deCadastro !== [] || ($this->s->cadastroVoluntario->ler('ZZEXEMPLO', $pessoaId)['enviado_em'] ?? null) === null) {
            $this->cadastrar($pessoaId, $deCadastro);
        }
        $mudar = array_diff_key($mudar, $deCadastro);
        $tela = $this->s->inscricoes->formulario($this->campanha, $pessoaId);
        $this->s->inscricoes->enviar($this->campanha, $pessoaId, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], self::respostas($mudar));
        return $this->candidatura($pessoaId);
    }

    protected function candidatura(int $pessoaId): int
    {
        return (int) $this->s->inscricoes->ler($this->campanha, $pessoaId)['candidaturas'][0]['candidatura_id'];
    }

    protected function estado(int $candidaturaId): string
    {
        return (string) $this->banco->valor('SELECT estado FROM voluntario_candidatura WHERE candidatura_id = ?', [$candidaturaId]);
    }

    /** HR publishes the result of the competition, unless it was already. Somebody must be selected. */
    protected function publicar(): void
    {
        if ($this->s->publicacao->quando($this->rodada) === null) {
            $this->s->publicacao->publicar($this->rodada, $this->usuarioCom('publicadora', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO')));
        }
    }

    /** Somebody signed up and selected, who knows it: the result is published. @return int the candidacy */
    protected function selecionada(string $nome): int
    {
        $candidatura = $this->inscrever($this->novata($nome), ['nome' => $nome]);
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::ELEGIVEL, 'selecao');
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::SELECIONADO, 'selecao');
        $this->publicar();
        return $candidatura;
    }

    /** The item with this code in the competition. */
    protected function item(string $codigo): int
    {
        return (int) $this->banco->valor('SELECT item_id FROM voluntario_item WHERE rodada_id = ? AND codigo = ?', [$this->rodada, $codigo]);
    }

    /** Runs the sending command's work. @return array<string, int> what happened, without the zeros */
    protected function enviarFila(int $maximo = 100): array
    {
        return array_filter($this->s->fila->enviar($this->carteiro, $maximo, 60, static fn() => null));
    }

    /** Sends what is waiting and forgets it, so that a test looks only at what comes next. */
    protected function esvaziarFila(): void
    {
        $this->enviarFila();
        $this->carteiro->enviados = [];
    }

    /** @return string[] who got something, without the domain */
    protected function para(): array
    {
        return array_map(static fn(array $e) => strtok($e['para'], '@'), $this->carteiro->enviados);
    }
}
