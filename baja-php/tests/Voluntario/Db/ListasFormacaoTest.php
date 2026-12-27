<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use PHPUnit\Framework\Attributes\Group;

/**
 * Suggestions for the course and the school, and what is kept of them
 * (BAJAAPP-141). How a name is found is in BuscaTest; here is where the lists
 * come from, and what saving the profile does with them.
 *
 * WHERE THE LISTS COME FROM. The courses are in the JSON file of the program
 * (here, the example's). There is no list of schools anywhere, but every team
 * of every event has its school written down, so those are suggested. The
 * tests' event, 96ZX, is of 2099, the newest there is, and gets a few
 * invented teams.
 */
#[Group('voluntarios')]
final class ListasFormacaoTest extends InscricaoDbTestCase
{
    private function equipe(int $numero, string $escola, string $curto = '', string $evento = '96ZX'): void
    {
        $this->banco->inserir('equipe', ['evento_id' => $evento, 'equipe_id' => $numero, 'escola' => $escola, 'escola_curto' => $curto, 'cidade' => 'Teste', 'equipe' => "Equipe $numero", 'equipe_curto' => "E$numero"]);
    }

    /** @return string[] */
    private function cursos(string $digitado): array
    {
        return array_column($this->s->formacao->cursos('ZZEXEMPLO', $digitado), 'nome');
    }

    /** @return string[] */
    private function escolas(string $digitado): array
    {
        return array_column($this->s->formacao->escolas($digitado), 'nome');
    }

    /** One row of the education card. $mudar replaces fields. */
    private static function linha(array $mudar = []): array
    {
        return $mudar + ['nivel' => 'graduacao', 'curso' => 'Engenharia Mecânica', 'escola' => 'Universidade Exemplo', 'concluida' => true, 'ano' => 2090];
    }

    /** What is in the table about the only course of this person. */
    private function guardada(int $pessoa): array
    {
        return $this->banco->linha('SELECT nivel, curso, curso_codigo, escola, escola_codigo FROM pessoa_formacao WHERE pessoa_id = ?', [$pessoa]);
    }

    /** From one letter there would be too much to show. From two there is a list. "ADS" is a short name that the file gives. */
    public function testTheCoursesOfTheFile(): void
    {
        $this->assertSame([], $this->cursos('e'));
        $this->assertSame([], $this->cursos(' . '));
        $this->assertSame('Engenharia Mecânica', $this->cursos('eng mec')[0]);
        $this->assertSame(['Análise e Desenvolvimento de Sistemas'], $this->cursos('ADS'));
        $this->assertSame([], $this->cursos('astrologia'));
        $this->assertLessThanOrEqual(10, count($this->cursos('en')));
        $this->assertSame([['codigo' => 'eng-mecanica', 'nome' => 'Engenharia Mecânica']], $this->s->formacao->cursos('ZZEXEMPLO', 'engenharia mecanica'));
        $this->assertSame([], $this->s->formacao->cursos('AERO', 'eng mec'), 'Another program has its own list.');
    }

    /** A course taken out of use in the file is not suggested any more. Whoever has it keeps it. A mistake in the short names is pointed at. */
    public function testChangingTheFile(): void
    {
        $curso = static fn(array $c): array => ['programa' => 'ZZEXEMPLO', 'cursos' => [$c + ['codigo' => 'eng-mecanica', 'nome' => 'Engenharia Mecânica']]];
        $this->carregar($curso(['ativo' => false, 'siglas' => ['EM', 'Mec']]));
        $this->novaRequisicao();
        $this->assertNotContains('Engenharia Mecânica', $this->cursos('eng mec'));
        $this->assertSame('EM,Mec', $this->banco->valor("SELECT siglas FROM curso WHERE codigo = 'eng-mecanica' AND programa_id = 'ZZEXEMPLO'"));
        $this->carregar($curso(['ativo' => true]));
        $this->assertNull($this->banco->valor("SELECT siglas FROM curso WHERE codigo = 'eng-mecanica' AND programa_id = 'ZZEXEMPLO'"), 'Taken out of the file, taken out of the list.');
        foreach (['EM', ['E,M'], [1]] as $siglas) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->carregar($curso(['siglas' => $siglas])));
        }
    }

    /**
     * Three teams wrote the same school in three ways. It is suggested once,
     * and not in capitals when somebody wrote it better. The short name that the
     * event's staff typed finds it too. "-" is not a school.
     */
    public function testTheSchoolsOfTheTeams(): void
    {
        $this->equipe(1, 'UNIVERSIDADE  INVENTADA DE XIQUEXIQUE', 'UNIXIQ');
        $this->equipe(2, 'Universidade Inventada de Xiquexique');
        $this->equipe(3, 'Universidade Inventada de Xiquexíque.', 'Xique');
        $this->equipe(4, 'Faculdade Xiquexique de Teste');
        $this->equipe(5, '-', 'unixiq');
        foreach (['inventada xiquexique', 'unixiq', 'univ inv xiq'] as $digitado) {
            $achadas = $this->escolas($digitado);
            $this->assertCount(1, $achadas, $digitado);
            $this->assertNotSame(mb_strtoupper($achadas[0]), $achadas[0]);
        }
        $this->assertSame('Faculdade Xiquexique de Teste', $this->escolas('xiquexique')[1], 'The one with more teams comes first.');
        $this->assertSame('universidade-inventada-de-xiquexique', $this->s->formacao->escolas('unixiq')[0]['codigo']);
    }

    /**
     * Ana chooses from the list, or types the same name in her own way: the
     * list's way of writing it is kept, with its code. Bia's course and
     * school are in no list: what she wrote is kept, and there is no code.
     */
    public function testWhatIsKept(): void
    {
        $this->equipe(1, 'Universidade Inventada de Xiquexique');
        $ana = $this->pronta('Ana Teste', ['formacao' => ['formacoes' => [self::linha(['curso' => 'engenharia MECANICA', 'escola' => 'universidade inventada de xiquexique'])]]]);
        $this->assertSame(
            ['nivel' => 'graduacao', 'curso' => 'Engenharia Mecânica', 'curso_codigo' => 'eng-mecanica', 'escola' => 'Universidade Inventada de Xiquexique', 'escola_codigo' => 'universidade-inventada-de-xiquexique'],
            $this->guardada($ana)
        );
        $bia = $this->pronta('Bia Teste', ['formacao' => ['formacoes' => [self::linha(['curso' => 'Astrologia aplicada', 'escola' => 'Escola da Vida'])]]]);
        $this->assertSame(['nivel' => 'graduacao', 'curso' => 'Astrologia aplicada', 'curso_codigo' => null, 'escola' => 'Escola da Vida', 'escola_codigo' => null], $this->guardada($bia));

        // "ADS" finds a course, but it is what she typed: nobody changes it for her.
        $this->salvarCartao($bia, 'formacao', ['formacoes' => [self::linha(['curso' => 'ADS'])]]);
        $this->assertSame(['ADS', null], [$this->guardada($bia)['curso'], $this->guardada($bia)['curso_codigo']]);
    }

    /** The school is required, the course is not. Somebody an import brought without a school is asked for it, and cannot say "Continua igual" until it is there. */
    public function testTheSchoolIsRequired(): void
    {
        $ana = $this->pronta('Ana Teste');
        $this->salvarCartao($ana, 'formacao', ['formacoes' => [self::linha(['curso' => null])]]);
        foreach ([null, '  '] as $vazia) {
            $this->assertSame(['formacoes.0.escola'], array_keys($this->errosDe(fn() => $this->salvarCartao($ana, 'formacao', ['formacoes' => [self::linha(['escola' => $vazia])]]))));
        }
        $this->banco->executar('UPDATE pessoa_formacao SET escola = NULL WHERE pessoa_id = ?', [$ana]);
        $this->assertSame([['formacoes.0.escola', 'falta']], array_map(static fn(array $f) => [$f['campo'], $f['motivo']], $this->s->voluntariado->situacao($ana, 'ZZEXEMPLO')['faltas']));
    }

    /**
     * "Ensino médio" is not a level to choose any more. Caio has it from
     * before: nothing is asked of him, he can say "Continua igual", correct
     * the year, and add his new course. Once he takes it out, it is gone.
     */
    public function testEnsinoMedioIsOnlyForWhoHasIt(): void
    {
        $ana = $this->pronta('Ana Teste');
        $medio = self::linha(['nivel' => 'medio', 'curso' => null, 'escola' => null]);
        $this->assertSame(['formacoes.0.nivel', 'formacoes.0.escola'], array_keys($this->errosDe(fn() => $this->salvarCartao($ana, 'formacao', ['formacoes' => [$medio]]))));

        $caio = $this->pronta('Caio Teste');
        $this->banco->executar("UPDATE pessoa_formacao SET nivel = 'medio', curso = NULL, escola = NULL WHERE pessoa_id = ?", [$caio]);
        $cartao = $this->s->perfil->cartao($caio, 'ZZEXEMPLO', 'formacao');
        $this->assertSame([], $cartao['corrigir']);
        $this->assertNotContains('medio', array_column($cartao['dados']['niveis'], 'codigo'));
        $this->assertSame([['codigo' => 'medio', 'rotulo' => 'Ensino médio']], $cartao['dados']['niveis_antigos']);
        $this->salvarCartao($caio, 'formacao', ['formacoes' => $cartao['dados']['formacoes']]);
        $this->salvarCartao($caio, 'formacao', ['formacoes' => [['ano' => 2089] + $medio, self::linha()]]);
        $this->assertSame(['medio', 'graduacao'], array_column($this->s->perfil->cartao($caio, 'ZZEXEMPLO', 'formacao')['dados']['formacoes'], 'nivel'));
        $this->salvarCartao($caio, 'formacao', ['formacoes' => [self::linha()]]);
        $this->assertSame(['formacoes.0.nivel', 'formacoes.0.escola'], array_keys($this->errosDe(fn() => $this->salvarCartao($caio, 'formacao', ['formacoes' => [$medio]]))));
    }
}
