<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Perfil;

use Baja\Perfil\Busca;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Finding a course or a school while somebody types it (BAJAAPP-141).
 *
 * BACKGROUND
 *
 * The profile asks for the course and the school. If everybody types freely,
 * the same course ends up written in ten ways, and nobody can count it. So the
 * page suggests names from a list. But people type on a phone, in a hurry:
 * without accents, in short forms, or only the initials. The search has to find
 * "Engenharia Mecânica" from "eng mec".
 *
 * There is no database here: Busca gets what was typed and one name, and
 * answers how far apart they are. 0 is "exactly this one", a bigger number is
 * worse, and null is "not this one".
 */
final class BuscaTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> what somebody types, and what they mean */
    public static function acham(): array
    {
        return [
            'short forms' => ['eng mec', 'Engenharia Mecânica'],
            'with dots' => ['Eng. Mec.', 'Engenharia Mecânica'],
            'with dots and no space' => ['eng.mec', 'Engenharia Mecânica'],
            'no accents, in capitals' => ['MECANICA', 'Engenharia Mecânica'],
            'an accent too many' => ['mecâníca', 'Engenharia Mecânica'],
            'the other way round' => ['mecânica eng', 'Engenharia Mecânica'],
            'without the small words' => ['engenharia producao', 'Engenharia de Produção'],
            'with a small word' => ['eng de prod', 'Engenharia de Produção'],
            'still typing the small word' => ['engenharia d', 'Engenharia de Produção'],
            'the initials' => ['ufsc', 'Universidade Federal de Santa Catarina'],
            'the initials, with dots' => ['U.F.S.C.', 'Universidade Federal de Santa Catarina'],
            'the first of the initials' => ['ufs', 'Universidade Federal de Santa Catarina'],
            'a short form that is not the beginning' => ['univ sta catarina', 'Universidade Federal de Santa Catarina'],
            'one letter that must not take the word of the other' => ['m mec', 'Engenharia Mecânica e de Materiais'],
            'a name with other signs' => ['usp sao carlos', 'ESCOLA DE ENGENHARIA DE SÃO CARLOS - USP'],
        ];
    }

    #[DataProvider('acham')]
    public function testItIsFound(string $digitado, string $nome): void
    {
        $this->assertNotNull((new Busca($digitado))->distancia($nome));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function naoAcham(): array
    {
        return [
            'another course' => ['eng civil', 'Engenharia Mecânica'],
            'the middle of a word' => ['genharia', 'Engenharia Mecânica'],
            'one word twice, and the name has it once' => ['mec mec', 'Engenharia Mecânica'],
            'nothing' => ['', 'Engenharia Mecânica'],
            'only signs' => ['...', 'Engenharia Mecânica'],
        ];
    }

    #[DataProvider('naoAcham')]
    public function testItIsNotFound(string $digitado, string $nome): void
    {
        $this->assertNull((new Busca($digitado))->distancia($nome));
    }

    /**
     * Four names answer "eng mec" or part of it. The one that is exactly what was
     * typed comes first, then the one that begins with it, then the one whose
     * first word was typed, and last the one that only has it somewhere.
     */
    public function testTheBestComesFirst(): void
    {
        $this->assertSame([0, 1, 2, 3], [
            (new Busca('mecanica'))->distancia('Mecânica'),
            (new Busca('mecanica'))->distancia('Mecânica de Precisão'),
            (new Busca('eng mec'))->distancia('Engenharia Mecânica'),
            (new Busca('mecanica'))->distancia('Engenharia Mecânica'),
        ]);
    }

    /** One search goes through the whole list, with the text prepared once. Each name gets the answer it would get alone, whatever came before it. */
    public function testOneSearchAndManyNames(): void
    {
        $busca = new Busca('eng mec');
        $nomes = ['Engenharia Civil', 'Engenharia Mecânica', 'Mecânica', 'Engenharia Mecânica', 'Engenharia de Produção Mecânica'];
        $this->assertSame([null, 2, null, 2, 2], array_map(static fn(string $nome) => $busca->distancia($nome), $nomes));
    }

    /** A name may have short names that nobody could guess from it. Typing one is the same as typing the name. */
    public function testAShortNameOfTheList(): void
    {
        $this->assertNull((new Busca('unifei'))->distancia('Universidade Federal de Itajubá'));
        $this->assertSame(0, (new Busca('UNIFEI'))->distancia('Universidade Federal de Itajubá', ['Unifei']));
        $this->assertNotNull((new Busca('unifei itajuba'))->distancia('Universidade Federal de Itajubá', ['Unifei', '']));
    }

    /** The code is the same for every way of writing a name, so that it can stay on record next to it. It always fits its column. */
    public function testTheCodeOfAName(): void
    {
        $this->assertSame('escola-de-engenharia-de-sao-carlos-usp', Busca::codigo('ESCOLA DE ENGENHARIA DE SÃO CARLOS - USP'));
        $this->assertSame(Busca::codigo('Escola de Engenharia de Sao Carlos (USP)'), Busca::codigo('ESCOLA DE ENGENHARIA DE SÃO CARLOS - USP'));
        $this->assertSame(120, strlen(Busca::codigo(str_repeat('Universidade ', 40))));
    }
}
