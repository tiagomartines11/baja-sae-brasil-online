<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Disponibilidade;
use Baja\Voluntario\Formulario\Definicao;
use Baja\Voluntario\Formulario\Respostas;
use Baja\Voluntario\Formulario\RespostasInvalidas;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Forms: what HR may write, and what a volunteer may answer (BAJAAPP-119).
 *
 * BACKGROUND
 *
 * A form is data, written by HR, so it can have mistakes. They must be found
 * when it is saved, with a message that says where, and not when the first
 * volunteer opens it. And answers come from a browser, which can send
 * anything: the server decides again what is valid and what applies.
 *
 * No database here. Each test writes the few questions it needs.
 */
final class FormularioTest extends TestCase
{
    /** A question with only what every question needs, plus $mais. */
    private static function p(string $codigo, string $tipo, array $mais = []): array
    {
        return $mais + ['codigo' => $codigo, 'tipo' => $tipo, 'enunciado' => "$codigo?"];
    }

    private static function opcoes(string ...$codigos): array
    {
        return ['opcoes' => array_map(static fn(string $c) => ['codigo' => $c, 'rotulo' => strtoupper($c)], $codigos)];
    }

    /** The form as it is when it reaches the volunteer: checked, with the round's days (18 to 21 March) filled in. */
    private static function perguntas(array ...$perguntas): array
    {
        $prontas = Definicao::conferir([['titulo' => 'Única', 'perguntas' => $perguntas]])[0]['perguntas'];
        return array_map(static fn(array $p) => $p + ['condicoes' => array_filter([$p['so_se']]), 'primeiro_dia' => '2099-03-18', 'ultimo_dia' => '2099-03-21'], $prontas);
    }

    /** @return array<string, string> question => error; empty when it was accepted */
    private static function erros(array $perguntas, array $entrada, bool $rascunho = false): array
    {
        try {
            if ($rascunho) {
                return Respostas::doRascunho($perguntas, $entrada)[1];
            }
            Respostas::conferir($perguntas, $entrada);
            return [];
        } catch (RespostasInvalidas $e) {
            return $e->erros;
        }
    }

    /**
     * A draft with one wrong answer: the phone is too long, and "do you have a
     * CPF?" got a word instead of yes or no. Both are named. The name is
     * saved, and so is the CPF: it depends on the wrong answer, so nobody
     * knows yet whether it applies, and she typed it.
     */
    public function testADraftKeepsWhatIsRight(): void
    {
        $perguntas = self::perguntas(
            ['codigo' => 'nome', 'tipo' => 'texto_curto', 'enunciado' => 'Nome'],
            ['codigo' => 'telefone', 'tipo' => 'texto_curto', 'enunciado' => 'Telefone', 'limites' => ['max' => 5]],
            ['codigo' => 'tem', 'tipo' => 'sim_nao', 'enunciado' => 'Tem CPF?'],
            ['codigo' => 'qual', 'tipo' => 'texto_curto', 'enunciado' => 'Qual?', 'so_se' => ['pergunta' => 'tem', 'igual' => true]],
            ['codigo' => 'motivo', 'tipo' => 'texto_curto', 'enunciado' => 'Por quê?', 'so_se' => ['pergunta' => 'nome', 'respondida' => false]],
        );
        [$salvas, $erros] = Respostas::doRascunho($perguntas, ['nome' => 'Ana', 'telefone' => '123456', 'tem' => 'talvez', 'qual' => 'um', 'motivo' => 'x']);
        $this->assertSame([['nome' => 'Ana', 'qual' => 'um'], ['telefone', 'tem']], [$salvas, array_keys($erros)]);
    }

    // --- What HR may write ---

    public static function errosDeQuemEscreve(): array
    {
        $anterior = self::p('a', 'sim_nao');
        $sigilosa = self::p('dieta', 'texto_curto', ['sensivel' => true, 'texto' => 'consentimento']);
        return [
            'a word that is not a key' => [[self::p('a', 'data', ['obrigatorio' => true])], 'obrigatorio'],
            'a type that does not exist' => [[self::p('a', 'foto')], 'tipo'],
            'the same code twice' => [[$anterior, $anterior], 'repetir'],
            'an accent in a code' => [[self::p('formação', 'data')], 'código'],
            'a choice with no options' => [[self::p('a', 'escolha')], 'opcoes'],
            'the same option twice' => [[self::p('a', 'escolha', self::opcoes('x', 'x'))], 'opção'],
            'options in a yes/no' => [[self::p('a', 'sim_nao', self::opcoes('x'))], 'não tem opções'],
            'depends on a later question' => [[self::p('b', 'data', ['so_se' => ['pergunta' => 'a', 'igual' => true]]), $anterior], 'anterior'],
            'an option that does not exist' => [[self::p('a', 'escolha', self::opcoes('x')), self::p('b', 'data', ['so_se' => ['pergunta' => 'a', 'igual' => 'y']])], 'so_se'],
            'smallest bigger than biggest' => [[self::p('a', 'numero', ['limites' => ['min' => 5, 'max' => 1]])], 'maior'],
            'days with no round' => [[self::p('a', 'dias')], 'rodada'],
            'an agreement to nothing' => [[self::p('a', 'aceite')], 'texto'],
            'sensitive without a consent text' => [[self::p('a', 'texto_curto', ['sensivel' => true])], 'consentimento'],
            'a sensitive answer that rules could read' => [[self::p('a', 'texto_curto', ['fato' => 'pessoa.empresa', 'limites' => ['max' => 50]] + $sigilosa)], 'sensível'],
            'showing it would tell the sensitive answer' => [[$sigilosa, self::p('b', 'data', ['so_se' => ['pergunta' => 'dieta', 'respondida' => true]])], 'sensível também'],
            'a fact that does not exist' => [[self::p('a', 'data', ['fato' => 'pessoa.signo'])], 'não conheço'],
            'a fact of another type' => [[self::p('a', 'data', ['fato' => 'pessoa.nome'])], 'texto_curto'],
            'the same fact twice' => [[self::p('a', 'texto_curto', ['fato' => 'pessoa.nome']), self::p('b', 'texto_curto', ['fato' => 'pessoa.nome'])], 'já é preenchido'],
            'a graduation year with no level' => [[self::p('a', 'numero', ['fato' => 'formacao.ano', 'limites' => ['min' => 1950, 'max' => 2100]])], 'formacao.nivel'],
            'a relation with teams that is not a free text' => [[self::p('a', 'sim_nao', ['fato' => 'relacao_equipes'])], 'texto_longo'],
            'a free text longer than its fact can hold' => [[self::p('a', 'texto_longo', ['fato' => 'relacao_equipes', 'limites' => ['max' => 3000]])], '"max": 2000'],
            'a longer text than the fact can hold' => [[self::p('a', 'texto_curto', ['fato' => 'pessoa.cpf'])], '"max": 20'],
        ];
    }

    /** One mistake at a time, each found, with a word in the message that helps find it. */
    #[DataProvider('errosDeQuemEscreve')]
    public function testMistakesOfWhoeverWritesTheForm(array $perguntas, string $diz): void
    {
        $this->expectException(Recusado::class);
        $this->expectExceptionMessage($diz);
        Definicao::conferir([['titulo' => 'Única', 'perguntas' => $perguntas]]);
    }

    // --- What a volunteer may answer ---

    public static function respostas(): array
    {
        $varias = self::p('q', 'varias', self::opcoes('x', 'y', 'z') + ['limites' => ['min' => 2, 'max' => 2]]);
        return [
            'text' => [self::p('q', 'texto_curto', ['limites' => ['max' => 5]]), ['Ana', ' Zoé  1 '], ['Ana Maria', 7, ['Ana'], "\xFF"]],
            'one choice' => [self::p('q', 'escolha', self::opcoes('x', 'y')), ['x'], ['w', 'X', ['x'], 1]],
            'several' => [$varias, [['x', 'z']], [['x'], ['x', 'y', 'z'], ['x', 'x'], ['x', 'w'], 'x', ['a' => 'x', 'b' => 'y']]],
            'order' => [self::p('q', 'ordem', self::opcoes('x', 'y')), [['y', 'x'], ['y']], [['y', 'y'], [1]]],
            'yes or no' => [self::p('q', 'sim_nao'), [true, false], ['sim', 1, 0]],
            'whole number' => [self::p('q', 'numero', ['limites' => ['min' => 0, 'max' => 10]]), [0, 10, 3.0], [-1, 11, 2.5, '3', NAN, INF]],
            'number' => [self::p('q', 'numero', ['limites' => ['inteiro' => false]]), [2.5, -1.125], [0.1234, 1e12]],
            'date' => [self::p('q', 'data', ['limites' => ['min' => '2099-01-01']]), ['2099-02-28'], ['2099-02-30', '28/02/2099', '2098-12-31', 5]],
            'days' => [self::p('q', 'dias', ['rodada' => 'r']), [['2099-03-18', '2099-03-21']], [['2099-03-17'], ['2099-03-22'], ['domingo'], '2099-03-18']],
            'periods' => [self::p('q', 'disponibilidade', ['rodada' => 'r']), [['periodos' => [['inicio' => '2099-03-21 12:00', 'fim' => '2099-03-22 00:00']]]], [['periodos' => [['inicio' => '2099-03-21 12:00', 'fim' => '2099-03-22 00:01']]], ['2099-03-18']]],
            'agreement' => [self::p('q', 'aceite', ['texto' => 't', 'obrigatoria' => true]), [true], [false, 'on']],
            'CPF' => [self::p('q', 'texto_curto', ['fato' => 'pessoa.cpf', 'limites' => ['max' => 20]]), ['123.123.123-87', '12312312387'], ['123.123.123-88', '1']],
        ];
    }

    /** For each type of question, answers that are accepted and answers that are not. */
    #[DataProvider('respostas')]
    public function testEveryTypeOfAnswer(array $pergunta, array $boas, array $ruins): void
    {
        $perguntas = self::perguntas($pergunta);
        foreach ($boas as $r) {
            $this->assertSame([], self::erros($perguntas, ['q' => $r]), var_export($r, true));
        }
        foreach ($ruins as $r) {
            $this->assertSame(['q'], array_keys(self::erros($perguntas, ['q' => $r])), var_export($r, true));
        }
    }

    /** What is stored is tidy: spaces gone, and next to a choice the words the person saw. */
    public function testWhatComesOut(): void
    {
        $r = Respostas::conferir(
            self::perguntas(self::p('nome', 'texto_curto'), self::p('cor', 'escolha', self::opcoes('x')), self::p('dias', 'dias', ['rodada' => 'r']), self::p('vazio', 'texto_longo')),
            ['nome' => "  Ana \t Teste ", 'cor' => 'x', 'dias' => ['2099-03-18'], 'vazio' => '  ']
        );
        $this->assertEquals(['nome' => 'Ana Teste', 'cor' => ['codigo' => 'x', 'rotulo' => 'X'], 'dias' => Disponibilidade::dosDias(['2099-03-18'])], $r);
    }

    /**
     * "Which team?" is shown only after "were you in a team?" = yes, and "how
     * many years?" only after "which team?" was answered.
     *
     *   - yes, with no team: the team is asked for.
     *   - no, but a browser still sends the team typed before: it is dropped,
     *     and so is what hangs from it.
     */
    public function testShowOnlyIf(): void
    {
        $perguntas = self::perguntas(
            self::p('foi', 'sim_nao', ['obrigatoria' => true]),
            self::p('equipe', 'texto_curto', ['obrigatoria' => true, 'so_se' => ['pergunta' => 'foi', 'igual' => true]]),
            self::p('anos', 'numero', ['obrigatoria' => true, 'so_se' => ['pergunta' => 'equipe', 'respondida' => true]]),
        );
        $this->assertSame(['equipe'], array_keys(self::erros($perguntas, ['foi' => true])));
        $this->assertSame(['anos'], array_keys(self::erros($perguntas, ['foi' => true, 'equipe' => 'Inventada'])));
        $this->assertSame(['foi' => false], Respostas::conferir($perguntas, ['foi' => false, 'equipe' => 'Inventada', 'anos' => 3]));
    }

    /** Every kind of condition, on the same three answers: number 3, option x of several, and "blank" left blank. */
    public function testConditions(): void
    {
        $casos = [
            [true, ['pergunta' => 'n', 'maior_que' => 2]], [false, ['pergunta' => 'n', 'maior_que' => 3]], [true, ['pergunta' => 'n', 'menor_que' => 4]], [true, ['pergunta' => 'n', 'igual' => 3]],
            [true, ['pergunta' => 'v', 'um_de' => ['x', 'y']]], [false, ['pergunta' => 'v', 'um_de' => ['y']]],
            [true, ['pergunta' => 'branco', 'respondida' => false]], [false, ['pergunta' => 'branco', 'menor_que' => 99]], [false, ['pergunta' => 'branco', 'igual' => 0]],
            [false, ['todas' => [['pergunta' => 'n', 'igual' => 3], ['pergunta' => 'v', 'um_de' => ['y']]]]],
            [true, ['qualquer' => [['pergunta' => 'n', 'igual' => 9], ['todas' => [['pergunta' => 'v', 'um_de' => ['x']]]]]]],
        ];
        foreach ($casos as [$aparece, $condicao]) {
            $perguntas = self::perguntas(self::p('n', 'numero'), self::p('v', 'varias', self::opcoes('x', 'y')), self::p('branco', 'numero'), self::p('fim', 'sim_nao', ['obrigatoria' => true, 'so_se' => $condicao]));
            $this->assertSame($aparece ? ['fim'] : [], array_keys(self::erros($perguntas, ['n' => 3, 'v' => ['x']])), json_encode($condicao));
        }
    }

    /** A draft may have blanks, but not nonsense. */
    public function testADraft(): void
    {
        $perguntas = self::perguntas(self::p('a', 'data', ['obrigatoria' => true]), self::p('b', 'numero'));
        $this->assertSame([], self::erros($perguntas, [], rascunho: true));
        $this->assertSame(['b'], array_keys(self::erros($perguntas, ['b' => 'três'], rascunho: true)));
    }

    /** A sensitive answer is taken only together with the consent. Blank needs none. */
    public function testConsent(): void
    {
        $perguntas = self::perguntas(self::p('dieta', 'texto_curto', ['sensivel' => true, 'texto' => 'consentimento']));
        $this->assertSame([], self::erros($perguntas, ['dieta' => ['valor' => 'Vegana', 'consentimento' => true]]));
        $this->assertSame([], self::erros($perguntas, ['dieta' => ['valor' => '', 'consentimento' => false]]));
        foreach ([['valor' => 'Vegana'], ['valor' => 'Vegana', 'consentimento' => 'true'], 'Vegana'] as $ruim) {
            $this->assertSame(['dieta'], array_keys(self::erros($perguntas, ['dieta' => $ruim])), var_export($ruim, true));
        }
    }

    /** An answer to a question the form does not have is an error, not something quietly lost. */
    public function testAnUnknownQuestion(): void
    {
        $this->assertSame(['outra'], array_keys(self::erros(self::perguntas(self::p('a', 'data')), ['outra' => 'x'])));
    }

    /** We already have this person's CPF, so it may stay blank although it is required. */
    public function testAlreadyKnown(): void
    {
        $perguntas = self::perguntas(self::p('cpf', 'texto_curto', ['obrigatoria' => true, 'fato' => 'pessoa.cpf', 'limites' => ['max' => 20]]));
        $this->assertSame([], Respostas::conferir($perguntas, [], jaSabidas: ['cpf']));
        $this->assertSame(['cpf'], array_keys(self::erros($perguntas, [])));
    }
}
